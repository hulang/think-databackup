<?php

declare(strict_types=1);

namespace think\databackup;

use think\Service as ThinkService;

/**
 * 数据库备份/还原服务注册
 *
 * 注册后可通过 app('databackup') 或 Facade \think\databackup\facade\Databackup 获取实例。
 *
 * @package think\databackup
 */
class Service extends ThinkService
{
    /**
     * 注册服务到容器
     */
    public function register(): void
    {
        $this->app->bind('databackup', Databackup::class);
    }
}
