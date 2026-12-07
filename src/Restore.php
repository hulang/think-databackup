<?php

declare(strict_types=1);

namespace think\databackup;

use PDO;
use PDOException;
use RuntimeException;

/**
 * MySQL 还原引擎
 *
 * 读取备份集 manifest.json，逐卷解压（如需要）并安全拆分语句执行，
 * 可按结构（DDL）/数据（INSERT）分别开关。
 *
 * 移植自 hulang/php-databackup 的 mysql/Recovery.php。
 *
 * @package think\databackup
 */
class Restore
{
    /** 备份集目录名白名单 */
    private const SET_NAME_RE = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/';

    /** 卷文件名白名单 */
    private const FILE_RE = '/^[0-9]{3,6}\.sql(\.gz)?$/';

    private PDO $pdo;

    private string $database;

    private string $baseDir;

    public function __construct(PDO $pdo, string $database, string $baseDir)
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $database)) {
            throw new RuntimeException('数据库名不合法: ' . $database);
        }

        $this->pdo      = $pdo;
        $this->database = $database;
        $this->baseDir  = rtrim($baseDir, DIRECTORY_SEPARATOR);
    }

    /**
     * 备份集清单（按时间倒序）
     *
     * @return array<int, array<string, mixed>>
     */
    public function listSets(): array
    {
        $sets = [];

        foreach ((array) glob($this->baseDir . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . 'manifest.json') as $file) {
            $manifest = json_decode((string) file_get_contents($file), true);

            if (!is_array($manifest) || !isset($manifest['name'])) {
                continue;
            }

            $dir  = dirname($file);
            $disk = 0;
            $cnt  = 0;

            foreach ((array) ($manifest['volumes'] ?? []) as $vol) {
                $path = $dir . DIRECTORY_SEPARATOR . basename((string) ($vol['file'] ?? ''));

                if (is_file($path)) {
                    $disk += (int) filesize($path);
                    $cnt++;
                }
            }

            $sets[] = [
                'name'        => (string) $manifest['name'],
                'database'    => (string) ($manifest['database'] ?? ''),
                'created_at'  => (string) ($manifest['created_at'] ?? ''),
                'tables_cnt'  => count((array) ($manifest['tables'] ?? [])),
                'volumes_cnt' => $cnt,
                'total_bytes' => $disk,
                'gzip'        => (bool) ($manifest['options']['gzip'] ?? false),
                'options'     => (array) ($manifest['options'] ?? []),
            ];
        }

        usort($sets, static fn ($a, $b) => strcmp($b['name'], $a['name']));

        return $sets;
    }

    /**
     * 单个备份集详情（含卷文件清单）
     *
     * @return array<string, mixed>
     */
    public function getSet(string $name): array
    {
        $dir  = $this->setDir($name);
        $raw  = @file_get_contents($dir . DIRECTORY_SEPARATOR . 'manifest.json');
        $manifest = $raw === false ? null : json_decode($raw, true);

        if (!is_array($manifest)) {
            throw new RuntimeException('备份集不存在或清单损坏: ' . $name);
        }

        $files = [];

        foreach ((array) ($manifest['volumes'] ?? []) as $vol) {
            $file = basename((string) ($vol['file'] ?? ''));

            if ($file === '' || !preg_match(self::FILE_RE, $file)) {
                continue;
            }

            $path = $dir . DIRECTORY_SEPARATOR . $file;

            if (!is_file($path)) {
                continue;
            }

            $files[] = [
                'file'       => $file,
                'bytes'      => (int) ($vol['bytes'] ?? 0),
                'disk_bytes' => (int) filesize($path),
            ];
        }

        $manifest['files'] = $files;

        return $manifest;
    }

    /**
     * 删除备份集（只删清单内的白名单文件）
     */
    public function deleteSet(string $name): void
    {
        $dir = $this->setDir($name);

        foreach ((array) glob($dir . DIRECTORY_SEPARATOR . '*') as $file) {
            $base = basename($file);

            if ($base === 'manifest.json' || preg_match(self::FILE_RE, $base)) {
                @unlink($file);
            }
        }

        @rmdir($dir);
    }

    /**
     * 还原备份集（一次性跑完）
     *
     * @param string $name      备份集名
     * @param bool   $structure 是否还原结构（DROP/CREATE/ALTER）
     * @param bool   $data      是否还原数据（INSERT）
     * @return array<string, mixed> 执行统计
     */
    public function restore(string $name, bool $structure, bool $data): array
    {
        $state = $this->startRestore($name, $structure, $data);

        while (!$state['done']) {
            $state = $this->stepRestore($state);
        }

        return [
            'set'        => $name,
            'database'   => $this->database,
            'files'      => count($state['files']),
            'statements' => (int) $state['statements'],
            'inserts'    => (int) $state['inserts'],
            'ms'         => (int) round((microtime(true) - (float) $state['started_at']) * 1000),
        ];
    }

    // ======================================================================
    // 分批可续跑还原
    // ======================================================================

    /**
     * 初始化分批还原，游标落盘 state.json
     *
     * @param string $name      备份集名
     * @param bool   $structure 是否还原结构
     * @param bool   $data      是否还原数据
     * @return array<string, mixed> 初始游标状态
     */
    public function startRestore(string $name, bool $structure, bool $data): array
    {
        if (!$structure && !$data) {
            throw new RuntimeException('结构与数据至少选择一项');
        }

        $set = $this->getSet($name);
        $dir = $this->setDir($name);

        @set_time_limit(0);

        $files = array_map(static fn ($v) => is_array($v) ? ($v['file'] ?? '') : (string) $v, $set['files']);
        $files = array_values(array_filter($files, static fn ($f) => $f !== ''));

        $state = [
            'name'        => $name,
            'database'    => $this->database,
            'structure'   => $structure,
            'data'        => $data,
            'files'       => $files,
            'file_idx'   => 0,
            'stmt_offset' => 0,
            'statements' => 0,
            'inserts'    => 0,
            'started_at' => microtime(true),
            'done'       => false,
        ];

        $this->persistRestoreState($dir, $state);

        return $state;
    }

    /**
     * 推进一批还原（可重复调用，凭上一次返回的 state 续跑）
     *
     * 每批默认执行 batch 条语句，避免单次请求耗时过长。
     *
     * @param array<string, mixed> $state  startRestore 或上一次 stepRestore 返回的游标
     * @param int                 $batch   每批执行语句数
     * @return array<string, mixed> 更新后的游标 + 进度信息
     */
    public function stepRestore(array $state, int $batch = 200): array
    {
        if ($state['done']) {
            return $this->attachRestoreProgress($state);
        }

        $dir    = $this->setDir($state['name']);
        $files  = array_values((array) $state['files']);
        $idx    = min((int) $state['file_idx'], count($files) - 1);
        $execed = 0;

        while ($idx < count($files) && $execed < $batch) {
            $file = $files[$idx];
            $raw  = $this->readVolume($dir, $file);

            $statements = self::splitStatements($raw);
            $offset     = (int) $state['stmt_offset'];

            for (; $offset < count($statements) && $execed < $batch; $offset++) {
                $statement = $statements[$offset];
                $kind      = self::classify($statement);

                $skip = ($kind === 'ddl' && !$state['structure'])
                    || ($kind === 'insert' && !$state['data']);

                if (!$skip) {
                    try {
                        $this->pdo->exec($statement);
                    } catch (PDOException $e) {
                        throw new RuntimeException(sprintf(
                            '还原失败 [文件 %s]：%s；语句开头：%s',
                            $file,
                            $e->getMessage(),
                            mb_substr(preg_replace('/\s+/', ' ', $statement) ?? '', 0, 200)
                        ));
                    }

                    $state['statements']++;
                    if ($kind === 'insert') {
                        $state['inserts']++;
                    }
                    $execed++;
                }

                // 游标紧跟当前语句，跳过被跳过的语句也不回退，避免重复执行 DDL/INSERT
                $state['stmt_offset'] = $offset + 1;
            }

            if ($offset >= count($statements)) {
                // 当前卷处理完，切下一卷
                $idx++;
                $state['file_idx']    = $idx;
                $state['stmt_offset'] = 0;
            }
        }

        if ($idx >= count($files)) {
            $state['done'] = true;
            @unlink($dir . DIRECTORY_SEPARATOR . 'restore_state.json');
        } else {
            $this->persistRestoreState($dir, $state);
        }

        return $this->attachRestoreProgress($state);
    }

    /**
     * 读取已落盘的还原游标
     *
     * @param string $name 备份集名
     * @return array<string, mixed>
     */
    public function loadRestoreState(string $name): array
    {
        $file = $this->baseDir . DIRECTORY_SEPARATOR . $name . DIRECTORY_SEPARATOR . 'restore_state.json';

        if (!is_file($file)) {
            throw new RuntimeException('还原游标不存在: ' . $name);
        }

        $state = json_decode((string) file_get_contents($file), true);

        if (!is_array($state)) {
            throw new RuntimeException('还原游标损坏: ' . $name);
        }

        return $state;
    }

    /**
     * 读取并按需解压备份卷
     */
    private function readVolume(string $dir, string $file): string
    {
        $path = $dir . DIRECTORY_SEPARATOR . $file;
        $raw  = @file_get_contents($path);

        if ($raw === false) {
            throw new RuntimeException('无法读取备份卷: ' . $file);
        }

        if (str_ends_with($file, '.gz')) {
            $decoded = @gzdecode($raw);

            if ($decoded === false) {
                throw new RuntimeException('备份卷解压失败: ' . $file);
            }

            $raw = $decoded;
        }

        return $raw;
    }

    /**
     * 持久化还原游标
     *
     * @param array<string, mixed> $state
     */
    private function persistRestoreState(string $dir, array $state): void
    {
        file_put_contents(
            $dir . DIRECTORY_SEPARATOR . 'restore_state.json',
            json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
        );
    }

    /**
     * 附加还原进度信息
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private function attachRestoreProgress(array $state): array
    {
        $files = array_values((array) $state['files']);
        $total = count($files);
        $idx   = min((int) $state['file_idx'], $total - 1);

        $state['progress'] = [
            'now_file'     => $idx >= 0 ? $files[$idx] : '',
            'file_idx'     => $idx,
            'files_total'  => $total,
            'statements'   => (int) $state['statements'],
            'inserts'      => (int) $state['inserts'],
            'file_percent' => $total > 0 ? min(100, (int) round($idx / $total * 100)) : 100,
            'total_percent' => $state['done'] ? 100 : ($total > 0 ? min(99, (int) round($idx / $total * 100)) : 0),
        ];

        return $state;
    }

    /**
     * 优化表（OPTIMIZE TABLE）
     *
     * @param array<int, string> $tables
     * @return array<int, array<string, mixed>>
     */
    public function optimize(array $tables): array
    {
        return $this->maintain('OPTIMIZE TABLE', $tables);
    }

    /**
     * 修复表（REPAIR TABLE）
     *
     * @param array<int, string> $tables
     * @return array<int, array<string, mixed>>
     */
    public function repair(array $tables): array
    {
        return $this->maintain('REPAIR TABLE', $tables);
    }

    /**
     * 校验并返回备份集目录
     */
    private function setDir(string $name): string
    {
        if (!preg_match(self::SET_NAME_RE, $name)) {
            throw new RuntimeException('备份集名不合法: ' . $name);
        }

        $dir = $this->baseDir . DIRECTORY_SEPARATOR . $name;

        if (!is_dir($dir)) {
            throw new RuntimeException('备份集不存在: ' . $name);
        }

        return $dir;
    }

    /**
     * OPTIMIZE / REPAIR 执行
     *
     * @param array<int, string> $tables
     * @return array<int, array<string, mixed>>
     */
    private function maintain(string $verb, array $tables): array
    {
        // 复用连接查真实表，避免对不存在的表执行维护语句
        $stmt = $this->pdo->prepare(
            'SELECT TABLE_NAME AS name FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME'
        );
        $stmt->execute([$this->database]);
        $existing = array_column($stmt->fetchAll(), 'name');

        $tables = array_values(array_intersect($tables, $existing));

        if ($tables === []) {
            throw new RuntimeException('未选择任何有效表');
        }

        $quoted = implode(', ', array_map(static fn ($t) => '`' . $t . '`', $tables));

        $result = [];
        foreach ($this->pdo->query($verb . ' ' . $quoted)->fetchAll() as $row) {
            $result[] = [
                'table'   => (string) ($row['Table'] ?? ''),
                'op'      => (string) ($row['Op'] ?? ''),
                'type'    => (string) ($row['Msg_type'] ?? ''),
                'message' => (string) ($row['Msg_text'] ?? ''),
            ];
        }

        return $result;
    }

    /**
     * 语句分类：insert（数据）/ ddl（结构）/ other（SET 等始终执行）
     */
    private static function classify(string $statement): string
    {
        $head = strtoupper(ltrim($statement));

        if (preg_match('/^INSERT\s/i', $head)) {
            return 'insert';
        }

        if (preg_match('/^(CREATE|DROP|ALTER|TRUNCATE|RENAME)\s/i', $head)) {
            return 'ddl';
        }

        return 'other';
    }

    /**
     * 把 SQL 文本安全拆成语句数组
     *
     * 识别单/双/反引号字符串、反斜杠转义、成对引号、-- 与 # 行注释、/* *\/ 块注释，
     * 分号只在字符串与注释之外生效
     *
     * @return array<int, string>
     */
    public static function splitStatements(string $sql): array
    {
        $statements = [];
        $buf        = '';
        $len        = strlen($sql);
        $in         = null;

        for ($i = 0; $i < $len; $i++) {
            $c = $sql[$i];

            // ---------- 字符串 / 反引号内 ----------
            if ($in !== null) {
                $buf .= $c;

                if ($c === '\\' && $in !== '`' && $i + 1 < $len) {
                    $buf .= $sql[++$i];
                    continue;
                }

                if ($c === $in) {
                    // 成对引号（'' 或 ``）视为转义，继续留在字符串里
                    if ($i + 1 < $len && $sql[$i + 1] === $in) {
                        $buf .= $sql[++$i];
                        continue;
                    }

                    $in = null;
                }

                continue;
            }

            // ---------- 普通文本 ----------
            if ($c === "'" || $c === '"' || $c === '`') {
                $in   = $c;
                $buf .= $c;
                continue;
            }

            // -- 注释（MySQL 要求 -- 后跟空白）
            if ($c === '-' && $i + 1 < $len && $sql[$i + 1] === '-') {
                if ($i + 2 >= $len || strpos(" \t\r\n", $sql[$i + 2]) !== false) {
                    while ($i < $len && $sql[$i] !== "\n") {
                        $i++;
                    }
                    $buf .= "\n";
                    continue;
                }
            }

            // # 注释
            if ($c === '#') {
                while ($i < $len && $sql[$i] !== "\n") {
                    $i++;
                }
                $buf .= "\n";
                continue;
            }

            // /* */ 块注释
            if ($c === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i   = $end === false ? $len : $end + 1;
                continue;
            }

            if ($c === ';') {
                $trimmed = trim($buf);

                if ($trimmed !== '') {
                    $statements[] = $trimmed;
                }

                $buf = '';
                continue;
            }

            $buf .= $c;
        }

        $trimmed = trim($buf);

        if ($trimmed !== '') {
            $statements[] = $trimmed;
        }

        return $statements;
    }

    /**
     * 连接释放
     */
    public function close(): void
    {
        unset($this->pdo);
    }
}
