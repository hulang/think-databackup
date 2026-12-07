<?php

declare(strict_types=1);

// +----------------------------------------------------------------------
// | think-databackup 配置
// +----------------------------------------------------------------------

return [
    // 使用的数据库连接名，对应 config/database.php 里 connections 下的键；
    // 留空则走框架默认连接（database.default）
    'connection' => '',

    // 备份文件存放根目录；留空时使用 runtime/databackup
    'path' => '',

    // 分卷阈值（字节），单卷未压缩内容超过该值即滚动到下一卷，默认 2MB
    'volume_bytes' => 2 * 1024 * 1024,

    // 每批 INSERT 拼接的行数，越大语句越长、往返越少
    'batch_rows' => 200,

    // 默认是否 gzip 压缩备份卷（.sql.gz）
    'gzip' => false,

    // 备份集名是否允许带时间戳后缀；createBackup 未显式传名时按 Ymd_His 生成
    'set_name_format' => 'Ymd_His',
];
