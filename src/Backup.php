<?php

declare(strict_types=1);

namespace think\databackup;

use PDO;
use RuntimeException;

/**
 * MySQL 备份引擎
 *
 * 支持两种执行方式：
 * - 一次性：createBackup() 跑完整个备份集，返回 manifest
 * - 分批可续跑：startBackup() 初始化游标落盘 state.json，stepBackup() 每次推进一批，
 *   前端轮询拿进度，中断后凭 state 续跑；大表按主键游标分页，避免深分页
 *
 * 落盘策略（跨实例安全）：不持有跨批次长句柄，每条语句以追加模式打开卷文件、
 * 写入后立即关闭；卷头/脚注只在卷创建/收尾时写一次。这样每个 AJAX 批次实例
 * 结束后文件已落盘，不依赖句柄缓冲回收，断点续跑从磁盘真实状态恢复。
 *
 * gzip 落盘策略：分批阶段先写未压缩临时卷（.sql.tmp），全程不做解压/重压缩；
 * 全部表写完后在 finalizeManifest 一次性逐卷 gzip 成 .sql.gz，避免大卷每批
 * 整卷解压再压缩重写带来的额外 IO。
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
     * manifest 中的卷清单
     *
     * @var array<int, array{file:string, bytes:int, disk_bytes:int}>
     */
    private array $volumes = [];

    /** @var string 当前备份集目录（startBackup 时落定） */
    private string $currentSetDir = '';

    /**
     * @param PDO    $pdo         已连接到目标库的 PDO
     * @param string $database    目标数据库名
     * @param string $baseDir     备份根目录（绝对路径）
     * @param int    $volumeBytes 分卷大小（字节）
     * @param int    $batchRows   每批 INSERT 行数
     * @param bool   $gzip        是否 gzip 压缩（仅创建新卷时生效，续跑从 state 恢复）
     */
    public function __construct(PDO $pdo, string $database, string $baseDir, int $volumeBytes, int $batchRows, bool $gzip = false)
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $database)) {
            throw new RuntimeException('数据库名不合法: ' . $database);
        }

        $this->pdo         = $pdo;
        $this->database    = $database;
        $this->baseDir     = rtrim($baseDir, DIRECTORY_SEPARATOR);
        $this->volumeBytes = max(65536, $volumeBytes);
        $this->batchRows   = max(1, $batchRows);
        $this->gzip        = $gzip;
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

    // ======================================================================
    // 一次性备份
    // ======================================================================

    /**
     * 执行备份（一次性跑完）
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
        $state = $this->startBackup($tables, $structure, $data, $gzip, $setName);

        while (!$state['done']) {
            $state = $this->stepBackup($state);
        }

        return $this->finalizeManifest($state);
    }

    // ======================================================================
    // 分批可续跑备份
    // ======================================================================

    /**
     * 初始化分批备份，游标落盘 state.json
     *
     * @param array<int, string> $tables    表名清单（空数组表示全部表）
     * @param bool               $structure 是否备份结构
     * @param bool               $data      是否备份数据
     * @param bool               $gzip      是否 gzip 压缩
     * @param string|null        $setName   备份集名
     * @return array<string, mixed> 初始游标状态
     */
    public function startBackup(array $tables, bool $structure, bool $data, bool $gzip, ?string $setName = null): array
    {
        if (!$structure && !$data) {
            throw new RuntimeException('表结构与数据至少选择一项');
        }

        // 只保留真实存在的表（防注入，也给出清晰报错）
        $existing = array_column($this->listTables(), 'name');
        $tables   = $tables === [] ? $existing : array_values(array_intersect($tables, $existing));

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

        if (is_dir($dir) && !is_file($dir . DIRECTORY_SEPARATOR . 'state.json')) {
            throw new RuntimeException('备份集已存在: ' . $setName);
        }

        if (!is_dir($dir)) {
            $ok = @mkdir($dir, 0755, true);
            if (!$ok && !is_dir($dir)) {
                throw new RuntimeException('无法创建备份目录: ' . $dir);
            }
        }

        $this->gzip          = $gzip;
        $this->currentSetDir = $dir;
        $this->volumes       = [];

        // 全新集：清掉上次中断残留的旧卷
        foreach ((array) glob($dir . DIRECTORY_SEPARATOR . '*.sql*') as $old) {
            if (is_file($old)) {
                @unlink($old);
            }
        }

        // 预取每张表的主键列（无主键则退回 LIMIT 分页）与总行数
        $tableMeta = [];
        $totalRows = 0;
        foreach ($tables as $table) {
            $pk        = $this->primaryKey($table);
            $rowCount  = $this->countRows($table);
            $tableMeta[$table] = ['pk' => $pk, 'rows' => $rowCount];
            $totalRows += $rowCount;
        }

        $state = [
            'name'        => $setName,
            'database'    => $this->database,
            'structure'   => $structure,
            'data'        => $data,
            'gzip'        => $gzip,
            'tables'      => $tables,
            'table_meta'  => $tableMeta,
            'total_rows'  => $totalRows,
            'table_idx'   => 0,
            'stage'       => $structure ? 'structure' : 'data',
            'last_pk'     => null,
            'done_rows'   => 0,
            'vol_index'   => 0,
            'volumes'     => [],
            'started_at'  => date('Y-m-d H:i:s'),
            'done'        => false,
        ];

        $this->persistState($state);

        return $state;
    }

    /**
     * 推进一批备份（可重复调用，凭上一次返回的 state 续跑）
     *
     * @param array<string, mixed> $state startBackup 或上一次 stepBackup 返回的游标
     * @return array<string, mixed> 更新后的游标 + 进度信息
     */
    public function stepBackup(array $state): array
    {
        if ($state['done']) {
            return $this->attachProgress($state);
        }

        // 跨实例恢复：只恢复卷清单/目录，不持有句柄；写盘时按卷追加打开
        $this->gzip          = (bool) $state['gzip'];
        $this->volumes       = (array) $state['volumes'];
        $this->currentSetDir = $this->baseDir . DIRECTORY_SEPARATOR . $state['name'];

        $tables = (array) $state['tables'];
        $idx    = (int) $state['table_idx'];

        while ($idx < count($tables)) {
            $table = $tables[$idx];

            // 1) 写表结构
            if ($state['stage'] === 'structure') {
                $this->dumpStructure($table);
                $state['stage'] = 'data';
                $this->persistState($state);
            }

            // 2) 分批写数据（无数据或只备结构时直接跳到完成）
            $meta = $state['table_meta'][$table] ?? ['pk' => null, 'rows' => 0];

            if ($state['data'] && (int) $meta['rows'] > 0) {
                $batch = $this->fetchDataBatch($table, $meta['pk'], $state['last_pk']);

                if ($batch['rows'] === []) {
                    // 该表数据已导完
                    $state['last_pk']   = null;
                    $state['stage']     = 'structure';
                    $idx++;
                    $state['table_idx'] = $idx;
                    continue;
                }

                $this->writeInsertBatch($table, $batch['rows']);

                $state['last_pk']   = $batch['last_pk'];
                $state['done_rows'] += count($batch['rows']);

                // 本批未取满，说明该表已到末尾，下一批切表
                if (count($batch['rows']) < $this->batchRows) {
                    $state['last_pk']   = null;
                    $state['stage']     = 'structure';
                    $idx++;
                    $state['table_idx'] = $idx;
                }

                $this->persistState($state);

                return $this->attachProgress($state);
            }

            // 无数据 / 只备结构：直接切下一张表
            $state['stage']     = 'structure';
            $state['last_pk']   = null;
            $idx++;
            $state['table_idx'] = $idx;
            $this->persistState($state);
        }

        // 全部表处理完：写外键校验收尾语句到当前卷
        $this->appendStatement("\nSET FOREIGN_KEY_CHECKS=1;\n");

        // 收尾：以磁盘上真实存在的卷文件为准重建清单
        $this->rebuildVolumesFromDisk();

        $state['volumes']  = $this->volumes;
        $state['vol_index'] = $this->currentVolIndex();
        $state['done']     = true;

        file_put_contents(
            $this->currentSetDir . DIRECTORY_SEPARATOR . 'state.json',
            json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
        );

        return $this->attachProgress($state);
    }

    /**
     * 读取已落盘的备份游标
     *
     * @param string $setName 备份集名
     * @return array<string, mixed>
     */
    public function loadState(string $setName): array
    {
        $file = $this->baseDir . DIRECTORY_SEPARATOR . $setName . DIRECTORY_SEPARATOR . 'state.json';

        if (!is_file($file)) {
            throw new RuntimeException('备份游标不存在: ' . $setName);
        }

        $state = json_decode((string) file_get_contents($file), true);

        if (!is_array($state)) {
            throw new RuntimeException('备份游标损坏: ' . $setName);
        }

        return $state;
    }

    /**
     * 写出 manifest（分批全部完成后调用）
     *
     * @param array<string, mixed> $state 完成态游标
     * @return array<string, mixed> manifest
     */
    public function finalizeManifest(array $state): array
    {
        // finalize 可能是新实例调用，目录从 state 恢复，清单以磁盘真实卷为准
        $this->currentSetDir = $this->baseDir . DIRECTORY_SEPARATOR . $state['name'];
        $this->gzip          = (bool) $state['gzip'];

        // gzip 收尾：把分批阶段的未压缩临时卷一次性压缩成 .sql.gz，删除临时文件
        if ($this->gzip) {
            $this->compressTempVolumes();
        }

        $this->rebuildVolumesFromDisk();

        // 压缩后清单按磁盘大小回填；未压缩明文长度在压缩阶段已保留在 bytes
        $this->volumes = array_map(function (array $vol): array {
            $path = $this->currentSetDir . DIRECTORY_SEPARATOR . $vol['file'];
            $vol['disk_bytes'] = is_file($path) ? (int) filesize($path) : 0;
            return $vol;
        }, $this->volumes);

        $state['volumes'] = $this->volumes;

        $manifest = [
            'tool'                => 'think-databackup 1.2.0',
            'name'                => $state['name'],
            'database'            => $state['database'],
            'created_at'          => $state['started_at'],
            'finished_at'         => date('Y-m-d H:i:s'),
            'options'             => [
                'structure' => (bool) $state['structure'],
                'data'      => (bool) $state['data'],
                'gzip'      => (bool) $state['gzip'],
            ],
            'tables'              => $state['tables'],
            'volumes'             => $state['volumes'],
            'total_bytes'         => array_sum(array_column($state['volumes'], 'disk_bytes')),
            'uncompressed_bytes' => array_sum(array_column($state['volumes'], 'bytes')),
        ];

        file_put_contents(
            $this->currentSetDir . DIRECTORY_SEPARATOR . 'manifest.json',
            json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
        );

        // 游标任务已收尾，删除 state.json（保留 manifest 即可）
        @unlink($this->currentSetDir . DIRECTORY_SEPARATOR . 'state.json');

        return $manifest;
    }

    // ======================================================================
    // 内部实现
    // ======================================================================

    /**
     * 取表主键列（联合主键取首列；无主键返回 null）
     */
    private function primaryKey(string $table): ?string
    {
        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND CONSTRAINT_NAME = \'PRIMARY\'
             ORDER BY ORDINAL_POSITION LIMIT 1'
        );
        $stmt->execute([$this->database, $table]);
        $pk = $stmt->fetchColumn();

        return $pk === false ? null : (string) $pk;
    }

    private function countRows(string $table): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
    }

    /**
     * 取一批数据：有主键用游标分页（WHERE pk > last ORDER BY pk LIMIT n），
     * 无主键退回 OFFSET 分页
     *
     * @return array{rows: array<int, array<string, mixed>>, last_pk: mixed}
     */
    private function fetchDataBatch(string $table, ?string $pk, mixed $lastPk): array
    {
        $rows = [];

        if ($pk !== null) {
            if ($lastPk === null) {
                $sql = 'SELECT * FROM `' . $table . '` ORDER BY `' . $pk . '` LIMIT ' . $this->batchRows;
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute();
            } else {
                $sql = 'SELECT * FROM `' . $table . '` WHERE `' . $pk . '` > ? ORDER BY `' . $pk . '` LIMIT ' . $this->batchRows;
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute([$lastPk]);
            }

            $rows    = $stmt->fetchAll();
            $lastVal = null;
            if ($rows !== []) {
                $lastVal = $rows[count($rows) - 1][$pk] ?? null;
            }

            return ['rows' => $rows, 'last_pk' => $lastVal];
        }

        // 无主键：OFFSET 分页（大表性能弱于游标，属兜底）
        $offset = (int) ($lastPk ?? 0);
        $stmt   = $this->pdo->prepare('SELECT * FROM `' . $table . '` LIMIT ' . $this->batchRows . ' OFFSET ' . $offset);
        $stmt->execute();
        $rows = $stmt->fetchAll();

        return ['rows' => $rows, 'last_pk' => $offset + count($rows)];
    }

    /**
     * 把一批行拼成一条多行 INSERT 落盘
     *
     * @param array<int, array<string, mixed>> $rows
     */
    private function writeInsertBatch(string $table, array $rows): void
    {
        $keys    = array_map(static fn ($k) => '`' . $k . '`', array_keys($rows[0]));
        $head    = 'INSERT INTO `' . $table . '` (' . implode(', ', $keys) . ') VALUES ';
        $values  = [];

        foreach ($rows as $row) {
            $values[] = '(' . $this->formatRow($row) . ')';
        }

        $this->appendStatement($head . implode(',', $values) . ";\n");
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

        // 部分驱动（命令行 PDO）同时返回关联与数字键；优先取 `Create Table`，回退到最后一个非空字符串值
        $create = (string) ($row['Create Table'] ?? '');
        if ($create === '') {
            foreach (array_reverse($row) as $v) {
                if (is_string($v) && $v !== '') {
                    $create = $v;
                    break;
                }
            }
        }

        if ($create === '') {
            throw new RuntimeException('SHOW CREATE TABLE 返回为空: ' . $table);
        }

        $this->appendStatement('DROP TABLE IF EXISTS `' . $table . "`;\n");
        $this->appendStatement($create . ";\n");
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
     * 当前卷编号（清单最后一卷；全新集为 0）
     */
    private function currentVolIndex(): int
    {
        return count($this->volumes);
    }

    /**
     * 追加一条语句到当前卷；超阈值则先滚动到下一卷。
     * 每条语句独立打开/关闭卷文件，跨实例落盘确定。
     *
     * gzip 卷在分批阶段先落未压缩临时文件（.sql.tmp），避免每批整卷解压重写；
     * 全部表写完后在 finalizeManifest 里一次性压缩成 .sql.gz。
     */
    private function appendStatement(string $sql): void
    {
        $bytes = strlen($sql);

        // 续跑：优先从磁盘恢复已有卷清单（state 可能在上一实例落盘后未同步大小）
        if ($this->volumes === [] && $this->currentSetDir !== '') {
            $this->rebuildVolumesFromDisk();
        }

        // 当前卷已写满 → 滚动到下一卷
        if ($this->currentVolIndex() > 0 && $this->currentVolumeBytes() + $bytes > $this->volumeBytes) {
            $this->rollNewVolume();
        }

        // 还没有卷 → 建第一卷并写卷头
        if ($this->currentVolIndex() === 0) {
            $this->createVolume(1);
        }

        $file = sprintf('%03d', $this->currentVolIndex()) . $this->volumeSuffix();
        $path = $this->currentSetDir . DIRECTORY_SEPARATOR . $file;

        $fp = fopen($path, 'ab');
        if ($fp === false) {
            throw new RuntimeException('无法打开备份卷文件: ' . $file);
        }
        fwrite($fp, $sql);
        fflush($fp);
        fclose($fp);

        $this->touchVolumeSize();
    }

    /**
     * 当前卷文件名后缀：分批阶段 gzip 卷用未压缩临时后缀，收尾再压缩成 .sql.gz
     */
    private function volumeSuffix(): string
    {
        return $this->gzip ? '.sql.tmp' : '.sql';
    }

    /**
     * 创建指定编号卷并写入卷头（截断方式，全新卷）
     */
    private function createVolume(int $index): void
    {
        $file = sprintf('%03d', $index) . $this->volumeSuffix();
        $path = $this->currentSetDir . DIRECTORY_SEPARATOR . $file;

        $header = sprintf(
            "-- think-databackup 1.2.0 卷 %d\n-- 数据库: %s  时间: %s\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n",
            $index,
            $this->database,
            date('Y-m-d H:i:s')
        );

        $fp = fopen($path, 'wb');
        if ($fp === false) {
            throw new RuntimeException('无法创建备份卷文件: ' . $file);
        }
        fwrite($fp, $header);
        fflush($fp);
        fclose($fp);

        $this->volumes[] = ['file' => $file, 'bytes' => strlen($header), 'disk_bytes' => (int) filesize($path)];
    }

    /**
     * 滚动到下一编号卷
     */
    private function rollNewVolume(): void
    {
        $this->createVolume($this->currentVolIndex() + 1);
    }

    /**
     * gzip 收尾：把分批阶段的未压缩临时卷逐卷压缩为单个 gzip 成员，完成后删除临时文件。
     * 未压缩口径字节数取临时文件大小，压缩后字节数取 .sql.gz 文件大小。
     */
    private function compressTempVolumes(): void
    {
        foreach ((array) glob($this->currentSetDir . DIRECTORY_SEPARATOR . '*.sql.tmp') as $tmpPath) {
            $base = basename($tmpPath);
            $gzPath = $this->currentSetDir . DIRECTORY_SEPARATOR . preg_replace('/\.sql\.tmp$/', '.sql.gz', $base);

            $plain = (string) file_get_contents($tmpPath);
            $plainLen = strlen($plain);

            $gz = gzopen($gzPath, 'wb6');
            if ($gz === false) {
                throw new RuntimeException('无法创建压缩备份卷文件: ' . basename($gzPath));
            }
            gzwrite($gz, $plain);
            gzclose($gz);

            @unlink($tmpPath);

            // 回填清单：file 换成 .sql.gz，bytes 保留未压缩明文长度，disk_bytes 为压缩后大小
            foreach ($this->volumes as $idx => $vol) {
                if ($vol['file'] === $base) {
                    $this->volumes[$idx]['file']       = basename($gzPath);
                    $this->volumes[$idx]['bytes']      = $plainLen;
                    $this->volumes[$idx]['disk_bytes'] = (int) filesize($gzPath);
                }
            }
        }
    }

    /**
     * 当前卷未压缩字节数（取清单末项）
     */
    private function currentVolumeBytes(): int
    {
        if ($this->volumes === []) {
            return 0;
        }
        $last = $this->volumes[count($this->volumes) - 1];
        return (int) ($last['bytes'] ?? 0);
    }

    /**
     * 回写当前卷清单里的真实磁盘大小与累计字节
     */
    private function touchVolumeSize(): void
    {
        if ($this->volumes === []) {
            return;
        }

        $lastIdx = count($this->volumes) - 1;
        $file    = $this->volumes[$lastIdx]['file'];
        $path    = $this->currentSetDir . DIRECTORY_SEPARATOR . $file;

        clearstatcache(true, $path);
        $diskBytes = is_file($path) ? (int) filesize($path) : 0;

        $this->volumes[$lastIdx]['disk_bytes'] = $diskBytes;
        // 未压缩临时卷磁盘大小即明文大小；最终压缩卷在 finalizeManifest 重建清单时回填
        $this->volumes[$lastIdx]['bytes']     = $diskBytes;
    }

    /**
     * 以磁盘真实卷文件重建清单（收尾防漂移）
     */
    private function rebuildVolumesFromDisk(): void
    {
        $onDisk = [];
        foreach ((array) glob($this->currentSetDir . DIRECTORY_SEPARATOR . '*.sql*') as $volFile) {
            $base = basename($volFile);
            // 已压缩卷与分批阶段的未压缩临时卷都纳入清单
            if (preg_match(self::FILE_RE, $base) || preg_match('/^[0-9]{3,6}\.sql\.tmp$/', $base)) {
                $onDisk[$base] = (int) filesize($volFile);
            }
        }
        ksort($onDisk);

        // 压缩阶段保留的明文长度（.sql.gz 映射回原 .sql.tmp 编号）
        $plainByIndex = [];
        foreach ($this->volumes as $vol) {
            if (preg_match('/^(\d{3,6})\.sql(\.tmp|\.gz)$/', $vol['file'], $m)) {
                $plainByIndex[$m[1]] = (int) ($vol['bytes'] ?? 0);
            }
        }

        $this->volumes = [];
        foreach ($onDisk as $base => $diskBytes) {
            $index = preg_match('/^(\d{3,6})\.sql/', $base, $m) ? $m[1] : null;
            $plainBytes = $plainByIndex[$index] ?? $diskBytes;
            $this->volumes[] = ['file' => $base, 'bytes' => $plainBytes, 'disk_bytes' => $diskBytes];
        }
    }

    /**
     * 持久化游标到 state.json
     *
     * @param array<string, mixed> $state
     */
    private function persistState(array $state): void
    {
        $state['volumes']   = $this->volumes;
        $state['vol_index'] = $this->currentVolIndex();

        file_put_contents(
            $this->currentSetDir . DIRECTORY_SEPARATOR . 'state.json',
            json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
        );
    }

    /**
     * 附加进度信息（单表百分比 + 总百分比）
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private function attachProgress(array $state): array
    {
        $tables    = (array) $state['tables'];
        $tableCnt  = count($tables);
        $idx       = min((int) $state['table_idx'], $tableCnt - 1);
        $current   = $tables[$idx] ?? '';
        $meta      = $state['table_meta'][$current] ?? ['rows' => 0];
        $tableRows = (int) ($meta['rows'] ?? 0);

        // 当前表已导行数 = 全局已导行数 - 前面已完成表的行数
        $priorRows = 0;
        for ($i = 0; $i < (int) $state['table_idx']; $i++) {
            $priorRows += (int) ($state['table_meta'][$tables[$i]]['rows'] ?? 0);
        }
        $currentDone = max(0, (int) $state['done_rows'] - $priorRows);

        $tablePercent = $tableRows > 0
            ? min(100, (int) round($currentDone / $tableRows * 100))
            : 100;

        $totalRows = (int) $state['total_rows'];
        $totalPercent = $state['done']
            ? 100
            : ($totalRows > 0 ? min(99, (int) round((int) $state['done_rows'] / $totalRows * 100)) : 0);

        $state['progress'] = [
            'now_table'      => $current,
            'table_idx'      => (int) $state['table_idx'],
            'tables_total'   => $tableCnt,
            'done_rows'      => (int) $state['done_rows'],
            'current_done'   => $currentDone,
            'total_rows'     => $totalRows,
            'table_percent'  => $state['done'] ? 100 : $tablePercent,
            'total_percent' => $totalPercent,
            'volume'         => $this->currentVolIndex(),
        ];

        return $state;
    }

    /**
     * 批次实例结束前释放（无长句柄需要关闭，保留兼容方法）
     */
    public function closeVolumeAll(): void
    {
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
