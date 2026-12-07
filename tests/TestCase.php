<?php

declare(strict_types=1);

namespace think\databackup\Tests;

use PDO;
use think\Config;
use think\Container;

/**
 * 测试基类：在不启动完整 ThinkPHP 应用的前提下，
 * 给容器绑定一个 Config 实例，供 Databackup 门面与门面类读取配置。
 *
 * 数据库连接信息可用环境变量覆盖，默认对齐本地开发库：
 *   DB_HOST / DB_PORT / DB_NAME / DB_USER / DB_PASS / DB_CHARSET
 */
abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    private static ?PDO $adminPdo = null;

    protected string $sourceDb;

    protected string $targetDb;

    protected string $backupDir = '';

    protected function setUp(): void
    {
        parent::setUp();

        $config = new Config();
        $config->set([
            'databackup' => [
                'connection'    => '',
                'path'          => $this->backupDir(),
                'volume_bytes'  => 2 * 1024 * 1024,
                'batch_rows'    => 200,
                'gzip'          => false,
            ],
            'database'      => [
                'default'     => 'mysql',
                'connections' => [
                    'mysql' => [
                        'hostname' => getenv('DB_HOST') ?: '127.0.0.1',
                        'hostport' => getenv('DB_PORT') ?: '3306',
                        'database' => getenv('DB_NAME') ?: '',
                        'username' => getenv('DB_USER') ?: 'root',
                        'password' => getenv('DB_PASS') ?: '',
                        'charset'  => getenv('DB_CHARSET') ?: 'utf8mb4',
                    ],
                ],
            ],
        ]);

        Container::getInstance()->instance('config', $config);

        $this->backupDir = sys_get_temp_dir() . '/think-databackup-tests/' . uniqid('set_', true);
        mkdir($this->backupDir, 0755, true);

        // 清掉上一次测试残留的备份集目录，避免「备份集已存在」
        foreach (glob(sys_get_temp_dir() . '/think-databackup-tests/*') ?: [] as $old) {
            $this->removeDir($old);
        }

        $this->sourceDb = getenv('DB_NAME') ?: 'web_blog';
        $this->targetDb = $this->sourceDb . '_test';

        $this->adminPdo()->exec("DROP DATABASE IF EXISTS `{$this->targetDb}`");
        $this->adminPdo()->exec("CREATE DATABASE `{$this->targetDb}` DEFAULT CHARSET utf8mb4 COLLATE utf8mb4_general_ci");
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->adminPdo()->exec("DROP DATABASE IF EXISTS `{$this->targetDb}`");

        if (is_dir($this->backupDir)) {
            $this->removeDir($this->backupDir);
        }
    }

    /**
     * 不挂目标库的管理连接，用于建/删测试库
     */
    protected function adminPdo(): PDO
    {
        if (self::$adminPdo === null) {
            self::$adminPdo = new PDO(
                sprintf(
                    'mysql:host=%s;port=%s;charset=%s',
                    getenv('DB_HOST') ?: '127.0.0.1',
                    getenv('DB_PORT') ?: '3306',
                    getenv('DB_CHARSET') ?: 'utf8mb4'
                ),
                getenv('DB_USER') ?: 'root',
                getenv('DB_PASS') ?: '',
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        }

        return self::$adminPdo;
    }

    protected function backupDir(): string
    {
        return $this->backupDir !== '' ? $this->backupDir : (sys_get_temp_dir() . '/think-databackup-tests');
    }

    private function removeDir(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $file) {
            is_dir($file) ? $this->removeDir($file) : @unlink($file);
        }

        @rmdir($dir);
    }
}
