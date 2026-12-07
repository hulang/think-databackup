<?php

declare(strict_types=1);

namespace think\databackup;

use PDO;
use PDOException;
use RuntimeException;

/**
 * MySQL 备份引擎
 *
 * 按表导出结构与数据，按分卷阈值滚动切文件，可选 gzip 压缩，
 * 备份集清单写入 manifest.json，供还原与清单展示使用。
 *
 * 移植自 hulang/php-databackup 的 mysql/Backup.php，
 * 连接改由 TP8 数据库配置解析，语句拆分/转义沿用更稳妥的实现。
 *
 * @package think\databackup
 */
class Backup
{
    /** 备份集目录名白名单：字母数字开头，仅含字母数字、下划线、短横线 */
    private const SET_NAME_RE = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/';

    /** 卷文件名白名单：001.sql / 001.sql.gz */
    private const FILE_RE = '/^[0-9]{3,6}\.sql(\.gz)?$/';

    private PDO $pdo;

    private string $database;

    private string $baseDir;

    /** 分卷阈值（字节，未压缩口径） */
    private int $volumeBytes;

    /** 每批 INSERT 行数 */
    private int $batchRows;

    /** gzip 压缩开关（创建备份集时确定） */
    private bool $gzip = false;

    /**
     * 当前卷句柄（文件指针或 gzopen 资源）
     *
     * @var resource|null
     */
    private $volHandle = null;

    private int $volIndex = 0;

    /** 当前卷已写入的未压缩字节数 */
    private int $volBytes = 0;

    /** 当前卷是否已写入过业务语句（卷头不算，避免只含卷头的空卷） */
    private bool $volHasStmt = false;

    /**
     * manifest 中的卷清单
     *
     * @var array<int, array{file:string, bytes:int, disk_bytes:int}>
     */
    private array $volumes = [];

    private string $currentSetDir = '';

    /**
     * @param PDO    $pdo        已连接到目标库的 PDO
     * @param string $database   目标数据库名
     * @param string $baseDir    备份根目录（绝对路径）
     * @param int    $volumeBytes 分卷大小（字节）
     * @param int    $batchRows  每批 INSERT 行数
     */
    public function __construct(PDO $pdo, string $database, string $baseDir, int $volumeBytes, int $batchRows)
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $database)) {
            throw new RuntimeException('数据库名不合法: ' . $database);
        }

        $this->pdo        = $pdo;
        $this->database   = $database;
        $this->baseDir    = rtrim($baseDir, DIRECTORY_SEPARATOR);
        $this->volumeBytes = max(65536, $volumeBytes);
        $this->batchRows  = max(1, $batchRows);
    }

    /**
     * 服务器与库概况
     *
     * @return array<string, mixed>
     */
    public function info(): array
    {
        $version = (string) $this->pdo->query('SELECT VERSION()')->fetchColumn();

        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS tables_cnt, COALESCE(SUM(DATA_LENGTH + INDEX_LENGTH), 0) AS bytes
             FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?'
        );
        $stmt->execute([$this->database]);
        $row = $stmt->fetch() ?: [];

        return [
            'database'   => $this->database,
            'server'     => $version,
            'tables_cnt' => (int) ($row['tables_cnt'] ?? 0),
            'bytes'      => (int) ($row['bytes'] ?? 0),
        ];
    }

    /**
     * 表清单（名称/行数/大小/引擎/字符集）
     *
     * @return array<int, array<string, mixed>>
     */
    public function listTables(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT TABLE_NAME AS name,
                    TABLE_ROWS AS row_cnt,
                    DATA_LENGTH + INDEX_LENGTH AS bytes,
                    ENGINE AS engine_name,
                    TABLE_COLLATION AS collation
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = ?
             ORDER BY TABLE_NAME'
        );
        $stmt->execute([$this->database]);

        $tables = [];
        foreach ($stmt->fetchAll() as $row) {
            $tables[] = [
                'name'      => (string) $row['name'],
                'rows'      => (int) ($row['row_cnt'] ?? 0),
                'bytes'     => (int) ($row['bytes'] ?? 0),
                'engine'    => (string) ($row['engine_name'] ?? ''),
                'collation' => (string) ($row['collation'] ?? ''),
            ];
        }

        return $tables;
    }

    /**
     * 执行备份
     *
     * @param array<int, string> $tables    表名清单（会与服务端实际表取交集）
     * @param bool               $structure 是否备份表结构
     * @param bool               $data      是否备份数据
     * @param bool               $gzip      是否 gzip 压缩
     * @param string|null        $setName   备份集名（默认时间戳）
     * @return array<string, mixed> manifest 摘要
     */
    public function createBackup(array $tables, bool $structure, bool $data, bool $gzip, ?string $setName = null): array
    {
        if ($tables === []) {
            throw new RuntimeException('未选择任何表');
        }

        if (!$structure && !$data) {
            throw new RuntimeException('表结构与数据至少选择一项');
        }

        // 只保留真实存在的表（防注入，也给出清晰报错）
        $existing = array_column($this->listTables(), 'name');
        $tables   = array_values(array_intersect($tables, $existing));

        if ($tables === []) {
            throw new RuntimeException('所选表在库 ' . $this->database . ' 中不存在');
        }

        @set_time_limit(0);
        @ini_set('memory_limit', '1024M');

        $setName = $setName ?? date('Ymd_His');

        if (!preg_match(self::SET_NAME_RE, $setName)) {
            throw new RuntimeException('备份集名不合法: ' . $setName);
        }

        $dir = $this->baseDir . DIRECTORY_SEPARATOR . $setName;

        if (is_dir($dir)) {
            throw new RuntimeException('备份集已存在: ' . $setName);
        }

        if (!mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('无法创建备份目录: ' . $dir);
        }

        $this->gzip         = $gzip;
        $this->volHandle    = null;
        $this->volIndex     = 0;
        $this->volBytes     = 0;
        $this->volumes      = [];
        $this->currentSetDir = $dir;

        $startedAt = date('Y-m-d H:i:s');

        try {
            foreach ($tables as $table) {
                if ($structure) {
                    $this->dumpStructure($table);
                }

                if ($data) {
                    $this->dumpData($table);
                }
            }
        } finally {
            $this->closeVolume(true);
        }

        $manifest = [
            'tool'                => 'think-databackup 1.0.0',
            'name'                => $setName,
            'database'            => $this->database,
            'created_at'          => $startedAt,
            'options'             => [
                'structure' => $structure,
                'data'      => $data,
                'gzip'      => $gzip,
            ],
            'tables'              => $tables,
            'volumes'             => $this->volumes,
            'total_bytes'         => array_sum(array_column($this->volumes, 'disk_bytes')),
            'uncompressed_bytes' => array_sum(array_column($this->volumes, 'bytes')),
        ];

        file_put_contents(
            $dir . DIRECTORY_SEPARATOR . 'manifest.json',
            json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
        );

        return $manifest;
    }

    /**
     * 导出单表结构：DROP TABLE IF EXISTS + SHOW CREATE TABLE
     */
    private function dumpStructure(string $table): void
    {
        $stmt = $this->pdo->query('SHOW CREATE TABLE `' . $table . '`');
        $row  = $stmt->fetch();

        if (!is_array($row)) {
            throw new RuntimeException('无法读取表结构: ' . $table);
        }

        $create = (string) ($row['Create Table'] ?? ($row[array_key_last($row)] ?? ''));

        if ($create === '') {
            throw new RuntimeException('SHOW CREATE TABLE 返回为空: ' . $table);
        }

        $this->writeStatement('DROP TABLE IF EXISTS `' . $table . '`');
        $this->writeStatement($create);
    }

    /**
     * 导出单表数据：流式读取，按 batchRows 拼多行 INSERT
     */
    private function dumpData(string $table): void
    {
        $stmt    = $this->pdo->query('SELECT * FROM `' . $table . '`');
        $head    = null;
        $batch   = [];
        $batchCnt = 0;

        while (($row = $stmt->fetch()) !== false) {
            if ($head === null) {
                $keys    = array_map(static fn ($k) => '`' . $k . '`', array_keys($row));
                $columns = implode(', ', $keys);
                $head    = 'INSERT INTO `' . $table . '` (' . $columns . ') VALUES ';
            }

            $batch[] = '(' . $this->formatRow($row) . ')';
            $batchCnt++;

            if ($batchCnt >= $this->batchRows) {
                $this->writeStatement($head . implode(',', $batch));
                $batch    = [];
                $batchCnt = 0;
            }
        }

        if ($batch !== []) {
            $this->writeStatement($head . implode(',', $batch));
        }
    }

    /**
     * 行值转 SQL 字面量：NULL 原样，其余用 PDO::quote 转义
     *
     * @param array<string, mixed> $row
     */
    private function formatRow(array $row): string
    {
        $vals = [];

        foreach ($row as $value) {
            if ($value === null) {
                $vals[] = 'NULL';
                continue;
            }

            // PDO mysql 默认把数值列也取成字符串，统一走 quote 由目标列类型隐式转换，
            // 避免把 BIGINT UNSIGNED / 精确小数当 float 处理造成精度丢失
            $quoted = $this->pdo->quote((string) $value);
            $vals[] = $quoted === false ? 'NULL' : $quoted;
        }

        return implode(',', $vals);
    }

    /**
     * 写入一条完整语句（含分号换行），超阈值先滚动分卷
     *
     * 语句永远整条落盘，不会跨卷切断
     */
    private function writeStatement(string $sql): void
    {
        $sql .= ";\n";

        if ($this->volHandle === null) {
            $this->openVolume();
        } elseif ($this->volHasStmt && $this->volBytes + strlen($sql) > $this->volumeBytes) {
            $this->closeVolume();
            $this->openVolume();
        }

        if ($this->gzip) {
            gzwrite($this->volHandle, $sql);
        } else {
            fwrite($this->volHandle, $sql);
        }

        $this->volBytes   += strlen($sql);
        $this->volHasStmt = true;
    }

    /**
     * 开新卷并写入卷头
     */
    private function openVolume(): void
    {
        $this->volIndex++;
        $file  = sprintf('%03d', $this->volIndex) . ($this->gzip ? '.sql.gz' : '.sql');
        $path  = $this->currentSetDir . DIRECTORY_SEPARATOR . $file;

        $handle = $this->gzip ? gzopen($path, 'wb6') : fopen($path, 'wb');

        if ($handle === false) {
            throw new RuntimeException('无法打开备份卷文件: ' . $file);
        }

        $this->volHandle  = $handle;
        $this->volBytes    = 0;
        $this->volHasStmt  = false;

        $header = sprintf(
            "-- think-databackup 1.0.0 卷 %d\n-- 数据库: %s  时间: %s\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n",
            $this->volIndex,
            $this->database,
            date('Y-m-d H:i:s')
        );

        if ($this->gzip) {
            gzwrite($this->volHandle, $header);
        } else {
            fwrite($this->volHandle, $header);
        }

        $this->volBytes += strlen($header);
    }

    /**
     * 关闭当前卷（$withFooter=true 时补外键校验还原语句）
     */
    private function closeVolume(bool $withFooter = false): void
    {
        if ($this->volHandle === null) {
            return;
        }

        if ($withFooter) {
            $footer = "\nSET FOREIGN_KEY_CHECKS=1;\n";

            if ($this->gzip) {
                gzwrite($this->volHandle, $footer);
            } else {
                fwrite($this->volHandle, $footer);
            }

            $this->volBytes += strlen($footer);
        }

        $file = sprintf('%03d', $this->volIndex) . ($this->gzip ? '.sql.gz' : '.sql');
        $path = $this->currentSetDir . DIRECTORY_SEPARATOR . $file;

        if ($this->gzip) {
            gzclose($this->volHandle);
        } else {
            fclose($this->volHandle);
        }

        $this->volHandle  = null;
        $this->volHasStmt = false;

        $this->volumes[] = [
            'file'       => $file,
            'bytes'      => $this->volBytes,
            'disk_bytes' => is_file($path) ? (int) filesize($path) : 0,
        ];

        $this->volBytes = 0;
    }

    /**
     * 目标库名（对外展示用）
     */
    public function getDatabase(): string
    {
        return $this->database;
    }

    /**
     * 连接释放（脚本结束自动回收，显式提供便于测试）
     */
    public function close(): void
    {
        unset($this->pdo);
    }
}
