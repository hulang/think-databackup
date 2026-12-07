# think-databackup

ThinkPHP 8.0+ 的 MySQL 数据库备份与还原扩展。按表导出结构与数据，按分卷阈值滚动切文件，可选 gzip 压缩，备份集以 `manifest.json` 记录清单，还原时逐卷安全拆分语句执行。

> 移植自 [hulang/php-databackup](https://github.com/hulang/php-databackup)，连接改由 ThinkPHP 数据库配置解析，不绑定任何后台界面。

## 特性

- 按表备份：可只备份结构、只备份数据，或结构 + 数据
- 分卷切文件：单卷超过阈值自动滚动下一卷，语句不跨卷切断
- gzip 压缩：备份卷可存为 `.sql.gz`，还原时自动解压
- 备份集清单：`manifest.json` 记录库名、表清单、卷大小与备份选项
- 安全还原：识别字符串/注释后再按分号拆语句，DDL 与 INSERT 可分别开关
- 表维护：内置 `OPTIMIZE TABLE` / `REPAIR TABLE`

## 安装

```sh
composer require hulang/think-databackup
```

## 配置

安装后可把配置发布到应用 `config/databackup.php`：

```php
return [
    // 使用的数据库连接名，留空走默认连接（database.default）
    'connection'    => '',

    // 备份文件存放根目录，留空使用 runtime/databackup
    'path'          => '',

    // 分卷阈值（字节），默认 2MB
    'volume_bytes'  => 2 * 1024 * 1024,

    // 每批 INSERT 拼接的行数
    'batch_rows'    => 200,

    // 默认是否 gzip 压缩备份卷
    'gzip'          => false,

    // 备份集名时间戳格式
    'set_name_format' => 'Ymd_His',
];
```

## 使用

### Facade 方式

```php
use think\databackup\facade\Databackup;

// 备份当前库全部表（结构 + 数据，不压缩）
$manifest = Databackup::backup();

// 指定部分表，只备份结构
Databackup::backup(['hl_user', 'hl_post'], true, false);

// 备份并开启 gzip 压缩，自定义备份集名
Databackup::backup([], true, true, true, 'manual_20261207');

// 备份集清单（按时间倒序）
$sets = Databackup::listSets();

// 备份集详情
$detail = Databackup::getSet($manifest['name']);

// 还原备份集（结构 + 数据）
$result = Databackup::restore($manifest['name']);

// 只还原数据，不重建表结构
Databackup::restore($manifest['name'], false, true);

// 删除备份集
Databackup::deleteSet($manifest['name']);

// 优化 / 修复表
Databackup::optimize(['hl_user']);
Databackup::repair(['hl_user']);
```

### 依赖注入方式

```php
use think\databackup\Databackup;

class BackupController
{
    public function __construct(protected Databackup $databackup)
    {
    }

    public function backup()
    {
        return $this->databackup->backup();
    }
}
```

### 跨库备份 / 还原

```php
// 用指定连接、指定库名
Databackup::connection('mysql')->database('your_database')->backup();
```

## 备份集目录结构

```
runtime/databackup/
└── 20261207_120000/
    ├── manifest.json
    ├── 001.sql
    ├── 002.sql
    └── 003.sql.gz   # 开启 gzip 时
```

## 环境要求

- PHP >= 8.0.2
- topthink/framework >= 8.0
- PDO MySQL 扩展

## License

Apache-2.0
