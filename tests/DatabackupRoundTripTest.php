<?php

declare(strict_types=1);

namespace think\databackup\Tests;

use think\databackup\facade\Databackup;

/**
 * 备份 → 分批还原 集成测试：需要本地 MySQL。
 *
 * 运行前确保源库存在（默认 web_blog），可通过环境变量 DB_NAME 指定。
 * 测试会把源库全量分批备份，再分批还原到 <源库>_test 并逐表 COUNT(*) 比对。
 */
final class DatabackupRoundTripTest extends TestCase
{
    public function testBulkBackupThenBatchRestoreRowCountsMatch(): void
    {
        $source = $this->sourceDb;
        $target = $this->targetDb;

        $tables = $this->tableNames($source);
        self::assertNotEmpty($tables, "源库 {$source} 没有可备份的表");

        // 1. 分批备份全量
        $state = Databackup::connection('mysql')->database($source)->startBackup([], true, true, false, 'rt_bulk');
        $rounds = 0;

        while (!$state['done']) {
            $state = Databackup::connection('mysql')->database($source)->backupStep($state);
            $rounds++;

            self::assertLessThan(10000, $rounds, '备份轮次超限');
        }

        $manifest = Databackup::connection('mysql')->database($source)->finalizeBackup($state);

        self::assertSame('rt_bulk', $manifest['name']);
        self::assertSame($tables, $manifest['tables']);
        self::assertNotEmpty($manifest['volumes']);

        // 2. 分批还原到测试库
        $rstate = Databackup::connection('mysql')->database($target)->startRestore('rt_bulk', true, true);
        $rrounds = 0;

        while (!$rstate['done']) {
            $rstate = Databackup::connection('mysql')->database($target)->restoreStep($rstate, 50);
            $rrounds++;

            self::assertLessThan(10000, $rrounds, '还原轮次超限');
        }

        // 3. 逐表 COUNT(*) 比对
        foreach ($tables as $table) {
            $srcCount = (int) $this->adminPdo()->query(
                "SELECT COUNT(*) FROM `{$source}`.`{$table}`"
            )->fetchColumn();
            $dstCount = (int) $this->adminPdo()->query(
                "SELECT COUNT(*) FROM `{$target}`.`{$table}`"
            )->fetchColumn();

            self::assertSame($srcCount, $dstCount, "表 {$table} 行数不一致：src={$srcCount} dst={$dstCount}");
        }
    }

    public function testSelectTableBackupRoundTrip(): void
    {
        $source = $this->sourceDb;
        $target = $this->sourceDb . '_test_select';

        $tables = $this->tableNames($source);
        self::assertGreaterThanOrEqual(2, $tables, '源库表数不足，无法做选表测试');

        // 选表：固定取两张有数据的表，避免不同库表序差异；独立目标库，避免与全量还原互相干扰
        $preferred = ['hl_bank', 'hl_link'];
        $selected = array_values(array_intersect($preferred, $tables));
        if (count($selected) < 2) {
            $selected = array_slice($tables, -2, 2);
        }
        $this->adminPdo()->exec("DROP DATABASE IF EXISTS `{$target}`");
        $this->adminPdo()->exec("CREATE DATABASE `{$target}` DEFAULT CHARSET utf8mb4 COLLATE utf8mb4_general_ci");

        // 选表（gzip 压缩），跑第一批后从磁盘游标恢复续跑（游标断点续跑验证）
        $state = Databackup::connection('mysql')->database($source)
            ->startBackup($selected, true, true, true, 'rt_select');
        $state = Databackup::connection('mysql')->database($source)->backupStep($state);

        $state = Databackup::loadBackupState('rt_select');

        while (!$state['done']) {
            $state = Databackup::connection('mysql')->database($source)->backupStep($state);
        }

        $manifest = Databackup::connection('mysql')->database($source)->finalizeBackup($state);

        self::assertSame($selected, $manifest['tables']);

        // 分批还原 gzip 卷并比对选中表
        $rstate = Databackup::connection('mysql')->database($target)->startRestore('rt_select', true, true);
        while (!$rstate['done']) {
            $rstate = Databackup::connection('mysql')->database($target)->restoreStep($rstate, 50);
        }
        self::assertGreaterThan(0, $rstate['inserts'], 'gzip 卷还原后 INSERT 计数应为正数');

        $restored = $this->tableNames($target);
        foreach ($selected as $table) {
            self::assertContains($table, $restored, "选中表 {$table} 未还原出来");
            $srcCount = (int) $this->adminPdo()->query(
                "SELECT COUNT(*) FROM `{$source}`.`{$table}`"
            )->fetchColumn();
            $dstCount = (int) $this->adminPdo()->query(
                "SELECT COUNT(*) FROM `{$target}`.`{$table}`"
            )->fetchColumn();

            self::assertSame($srcCount, $dstCount, "选表 {$table} 行数不一致");
        }
    }

    /**
     * @return array<int, string>
     */
    private function tableNames(string $db): array
    {
        $rows = $this->adminPdo()->query(
            "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = " . $this->adminPdo()->quote($db) . " ORDER BY TABLE_NAME"
        )->fetchAll(\PDO::FETCH_COLUMN);

        return array_values(array_map('strval', $rows));
    }
}
