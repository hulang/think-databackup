<?php

declare(strict_types=1);

namespace think\databackup\facade;

use think\Facade;

/**
 * 数据库备份/还原 Facade
 *
 * @package think\databackup\facade
 * @mixin \think\databackup\Databackup
 *
 * @method static \think\databackup\Databackup connection(string $connection) 指定数据库连接名
 * @method static \think\databackup\Databackup database(string $database) 指定目标库名
 * @method static array backup(array $tables = [], bool $structure = true, bool $data = true, bool $gzip = false, ?string $setName = null) 备份当前库（一次性跑完）
 * @method static array startBackup(array $tables = [], bool $structure = true, bool $data = true, bool $gzip = false, ?string $setName = null) 初始化分批备份
 * @method static array backupStep(array $state) 推进一批备份
 * @method static array finalizeBackup(array $state) 备份完成后生成 manifest
 * @method static array loadBackupState(string $setName) 读取备份游标（断点续跑）
 * @method static array restore(string $name, bool $structure = true, bool $data = true) 还原备份集（一次性跑完）
 * @method static array startRestore(string $name, bool $structure = true, bool $data = true) 初始化分批还原
 * @method static array restoreStep(array $state, int $batch = 200) 推进一批还原
 * @method static array loadRestoreState(string $name) 读取还原游标（断点续跑）
 * @method static array listSets() 备份集清单
 * @method static array getSet(string $name) 备份集详情
 * @method static void deleteSet(string $name) 删除备份集
 * @method static array optimize(array $tables) 优化表
 * @method static array repair(array $tables) 修复表
 */
class Databackup extends Facade
{
    protected static function getFacadeClass(): string
    {
        return \think\databackup\Databackup::class;
    }
}
