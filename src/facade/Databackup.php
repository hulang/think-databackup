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
 * @method static array backup(array $tables = [], bool $structure = true, bool $data = true, bool $gzip = false, ?string $setName = null) 备份当前库
 * @method static array restore(string $name, bool $structure = true, bool $data = true) 还原备份集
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
