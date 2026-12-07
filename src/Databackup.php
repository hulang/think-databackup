<?php

declare(strict_types=1);

namespace think\databackup;

use PDO;
use RuntimeException;
use think\facade\Config;

/**
 * 数据库备份/还原门面类
 *
 * 负责解析 TP8 数据库连接配置、建立 PDO、确定备份目录，
 * 对外提供备份引擎与还原引擎的入口。
 *
 * 典型用法：
 * ```php
 * use think\databackup\facade\Databackup;
 *
 * // 备份当前库全部表（结构 + 数据）
 * $manifest = Databackup::backup();
 *
 * // 还原指定备份集到当前库
 * $result = Databackup::restore($manifest['name']);
 * ```
 *
 * @package think\databackup
 */
class Databackup
{
    /** @var array 扩展配置，来自 config('databackup') */
    protected array $cfg = [];

    /** @var string|null 指定数据库连接名，空则走默认连接 */
    protected ?string $connection = null;

    /** @var string|null 目标库名，空则取连接配置里的 database */
    protected ?string $database = null;

    public function __construct()
    {
        $this->cfg = (array) Config::get('databackup', []);
    }

    /**
     * 指定数据库连接名（对应 database.connections 下的键）
     *
     * @return $this
     */
    public function connection(string $connection): self
    {
        $this->connection = $connection;
        return $this;
    }

    /**
     * 指定目标库名（跨库备份/还原时使用）
     *
     * @return $this
     */
    public function database(string $database): self
    {
        $this->database = $database;
        return $this;
    }

    /**
     * 备份当前库
     *
     * @param array<int, string> $tables    表名清单，空数组表示全部表
     * @param bool               $structure 是否备份结构
     * @param bool               $data      是否备份数据
     * @param bool               $gzip      是否压缩
     * @param string|null        $setName   备份集名
     * @return array<string, mixed> manifest
     */
    public function backup(array $tables = [], bool $structure = true, bool $data = true, bool $gzip = false, ?string $setName = null): array
    {
        [$pdo, $dbName] = $this->connect();

        if ($tables === []) {
            $tables = array_column((new Backup($pdo, $dbName, $this->baseDir(), $this->volumeBytes(), $this->batchRows(), $gzip))->listTables(), 'name');
        }

        $backup = new Backup($pdo, $dbName, $this->baseDir(), $this->volumeBytes(), $this->batchRows(), $gzip);

        try {
            return $backup->createBackup($tables, $structure, $data, $gzip, $setName);
        } finally {
            $backup->close();
        }
    }

    /**
     * 初始化分批备份（游标落盘，配合 backupStep 轮询）
     *
     * @param array<int, string> $tables    表名清单，空数组表示全部表
     * @param bool               $structure 是否备份结构
     * @param bool               $data      是否备份数据
     * @param bool               $gzip      是否压缩
     * @param string|null        $setName   备份集名
     * @return array<string, mixed> 初始游标 + 进度
     */
    public function startBackup(array $tables = [], bool $structure = true, bool $data = true, bool $gzip = false, ?string $setName = null): array
    {
        [$pdo, $dbName] = $this->connect();

        if ($tables === []) {
            $tables = array_column((new Backup($pdo, $dbName, $this->baseDir(), $this->volumeBytes(), $this->batchRows(), $gzip))->listTables(), 'name');
        }

        $backup = new Backup($pdo, $dbName, $this->baseDir(), $this->volumeBytes(), $this->batchRows(), $gzip);

        try {
            $state = $backup->startBackup($tables, $structure, $data, $gzip, $setName);
            $backup->closeVolumeAll();
            return $state;
        } finally {
            $backup->close();
        }
    }

    /**
     * 推进一批备份（凭上一次游标续跑；done=true 后调用 finalizeBackup 取 manifest）
     *
     * @param array<string, mixed> $state 游标
     * @return array<string, mixed> 更新后的游标 + 进度
     */
    public function backupStep(array $state): array
    {
        [$pdo, $dbName] = $this->connect();
        $backup = new Backup($pdo, $dbName, $this->baseDir(), $this->volumeBytes(), $this->batchRows());

        try {
            $state = $backup->stepBackup($state);
            $backup->closeVolumeAll();
            return $state;
        } finally {
            $backup->close();
        }
    }

    /**
     * 备份完成后生成 manifest
     *
     * @param array<string, mixed> $state 完成态游标
     * @return array<string, mixed> manifest
     */
    public function finalizeBackup(array $state): array
    {
        [$pdo, $dbName] = $this->connect();
        $backup = new Backup($pdo, $dbName, $this->baseDir(), $this->volumeBytes(), $this->batchRows());

        try {
            return $backup->finalizeManifest($state);
        } finally {
            $backup->close();
        }
    }

    /**
     * 读取备份游标（断点续跑）
     *
     * @param string $setName 备份集名
     * @return array<string, mixed>
     */
    public function loadBackupState(string $setName): array
    {
        [$pdo, $dbName] = $this->connect();
        $backup = new Backup($pdo, $dbName, $this->baseDir(), $this->volumeBytes(), $this->batchRows());

        try {
            return $backup->loadState($setName);
        } finally {
            $backup->close();
        }
    }

    /**
     * 还原备份集（一次性跑完）
     *
     * @param string $name      备份集名
     * @param bool   $structure 是否还原结构
     * @param bool   $data      是否还原数据
     * @return array<string, mixed> 执行统计
     */
    public function restore(string $name, bool $structure = true, bool $data = true): array
    {
        [$pdo, $dbName] = $this->connect();

        $restore = new Restore($pdo, $dbName, $this->baseDir());

        try {
            return $restore->restore($name, $structure, $data);
        } finally {
            $restore->close();
        }
    }

    /**
     * 初始化分批还原（游标落盘，配合 restoreStep 轮询）
     *
     * @param string $name      备份集名
     * @param bool   $structure 是否还原结构
     * @param bool   $data      是否还原数据
     * @return array<string, mixed> 初始游标 + 进度
     */
    public function startRestore(string $name, bool $structure = true, bool $data = true): array
    {
        [$pdo, $dbName] = $this->connect();
        $restore = new Restore($pdo, $dbName, $this->baseDir());

        try {
            return $restore->startRestore($name, $structure, $data);
        } finally {
            $restore->close();
        }
    }

    /**
     * 推进一批还原（凭上一次游标续跑）
     *
     * @param array<string, mixed> $state 游标
     * @param int                  $batch 每批执行语句数
     * @return array<string, mixed> 更新后的游标 + 进度
     */
    public function restoreStep(array $state, int $batch = 200): array
    {
        [$pdo, $dbName] = $this->connect();
        $restore = new Restore($pdo, $dbName, $this->baseDir());

        try {
            return $restore->stepRestore($state, $batch);
        } finally {
            $restore->close();
        }
    }

    /**
     * 读取还原游标（断点续跑）
     *
     * @param string $name 备份集名
     * @return array<string, mixed>
     */
    public function loadRestoreState(string $name): array
    {
        [$pdo, $dbName] = $this->connect();
        $restore = new Restore($pdo, $dbName, $this->baseDir());

        try {
            return $restore->loadRestoreState($name);
        } finally {
            $restore->close();
        }
    }

    /**
     * 备份集清单
     *
     * @return array<int, array<string, mixed>>
     */
    public function listSets(): array
    {
        [$pdo, $dbName] = $this->connect();
        $restore = new Restore($pdo, $dbName, $this->baseDir());

        try {
            return $restore->listSets();
        } finally {
            $restore->close();
        }
    }

    /**
     * 单个备份集详情
     *
     * @return array<string, mixed>
     */
    public function getSet(string $name): array
    {
        [$pdo, $dbName] = $this->connect();
        $restore = new Restore($pdo, $dbName, $this->baseDir());

        try {
            return $restore->getSet($name);
        } finally {
            $restore->close();
        }
    }

    /**
     * 删除备份集
     */
    public function deleteSet(string $name): void
    {
        [$pdo, $dbName] = $this->connect();
        $restore = new Restore($pdo, $dbName, $this->baseDir());

        try {
            $restore->deleteSet($name);
        } finally {
            $restore->close();
        }
    }

    /**
     * 优化表
     *
     * @param array<int, string> $tables
     * @return array<int, array<string, mixed>>
     */
    public function optimize(array $tables): array
    {
        [$pdo, $dbName] = $this->connect();
        $restore = new Restore($pdo, $dbName, $this->baseDir());

        try {
            return $restore->optimize($tables);
        } finally {
            $restore->close();
        }
    }

    /**
     * 修复表
     *
     * @param array<int, string> $tables
     * @return array<int, array<string, mixed>>
     */
    public function repair(array $tables): array
    {
        [$pdo, $dbName] = $this->connect();
        $restore = new Restore($pdo, $dbName, $this->baseDir());

        try {
            return $restore->repair($tables);
        } finally {
            $restore->close();
        }
    }

    /**
     * 解析数据库连接配置并建立 PDO
     *
     * @return array{0: PDO, 1: string} [PDO, 库名]
     */
    protected function connect(): array
    {
        $connection = $this->connection ?? (string) ($this->cfg['connection'] ?? '');
        $default    = (string) Config::get('database.default', 'mysql');
        $key        = $connection !== '' ? $connection : $default;

        $conn = (array) Config::get('database.connections.' . $key, []);

        if ($conn === []) {
            throw new RuntimeException('未找到数据库连接配置: ' . $key);
        }

        $dbName = $this->database ?? (string) ($conn['database'] ?? '');

        if ($dbName === '') {
            throw new RuntimeException('未指定目标数据库名');
        }

        $charset = (string) ($conn['charset'] ?? 'utf8mb4');
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            (string) ($conn['hostname'] ?? '127.0.0.1'),
            (string) ($conn['hostport'] ?? '3306'),
            $dbName,
            $charset
        );

        try {
            $pdo = new PDO($dsn, (string) ($conn['username'] ?? 'root'), (string) ($conn['password'] ?? ''), [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        } catch (\PDOException $e) {
            throw new RuntimeException('数据库连接失败: ' . $e->getMessage(), (int) $e->getCode());
        }

        return [$pdo, $dbName];
    }

    /**
     * 备份根目录：配置优先，否则落到 runtime/databackup
     */
    protected function baseDir(): string
    {
        $dir = (string) ($this->cfg['path'] ?? '');

        if ($dir === '') {
            $root = function_exists('runtime_path') ? runtime_path() : (getcwd() . DIRECTORY_SEPARATOR . 'runtime');
            $dir  = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'databackup';
        }

        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        return rtrim($dir, DIRECTORY_SEPARATOR);
    }

    protected function volumeBytes(): int
    {
        return max(65536, (int) ($this->cfg['volume_bytes'] ?? 2 * 1024 * 1024));
    }

    protected function batchRows(): int
    {
        return max(1, (int) ($this->cfg['batch_rows'] ?? 200));
    }
}
