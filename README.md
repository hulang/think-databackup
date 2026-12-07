# think-databackup

ThinkPHP 8.0+ 的 MySQL 数据库备份与还原扩展。按表导出结构与数据，按分卷阈值滚动切文件，可选 gzip 压缩，备份集以 `manifest.json` 记录清单，还原时逐卷安全拆分语句执行。

> 移植自 [hulang/php-databackup](https://github.com/hulang/php-databackup)，连接改由 ThinkPHP 数据库配置解析，不绑定任何后台界面。

## 特性

- 按表备份：可只备份结构、只备份数据，或结构 + 数据
- 分卷切文件：单卷超过阈值自动滚动下一卷，语句不跨卷切断
- gzip 压缩：备份卷可存为 `.sql.gz`，还原时自动解压
- gzip 落盘优化：分批阶段先写未压缩临时卷，全部表导出完成后一次性压缩成 `.sql.gz`，避免大表每批整卷解压重写
- 备份集清单：`manifest.json` 记录库名、表清单、卷大小与备份选项
- 安全还原：识别字符串/注释后再按分号拆语句，DDL 与 INSERT 可分别开关
- 分批可续跑：备份/还原均按批次推进，游标落盘 `state.json`，中断后凭游标续跑，前端可轮询进度
- 进度回执：备份按「当前表 + 表内行数」算单表与总百分比；还原按卷算文件与总百分比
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

### 分批备份（AJAX 轮询 / 断点续跑）

一次性 `backup()` 适合命令行或小库；大表/大库建议走分批接口，每个 HTTP 批次只推进一步，避免请求超时：

```php
use think\databackup\facade\Databackup;

// 1. 初始化，拿到游标 state（游标同时落盘到备份集目录 state.json）
$state = Databackup::startBackup([], true, true, false, 'manual_20261207');

// 2. 前端轮询：每次凭上一次返回的 state 推进一步
while (!$state['done']) {
    $state = Databackup::backupStep($state);
    // $state['progress'] 含：now_table / table_idx / tables_total / done_rows /
    // current_done / total_rows / table_percent / total_percent / volume
}

// 3. 全部完成后生成 manifest
$manifest = Databackup::finalizeBackup($state);

// 中断后凭备份集名从磁盘游标恢复续跑
$state = Databackup::loadBackupState('manual_20261207');
```

### 分批还原（AJAX 轮询 / 断点续跑）

```php
// 1. 初始化还原
$state = Databackup::startRestore('manual_20261207', true, true);

// 2. 轮询推进，每批默认 200 条语句；可传第二个参数调小批次
while (!$state['done']) {
    $state = Databackup::restoreStep($state, 200);
    // $state['progress'] 含：now_file / file_idx / files_total / statements /
    // inserts / file_percent / total_percent
}
```

> 分批接口只提供「步进 + 游标 + 进度回执」，不内置控制器与路由；由宿主项目自行写接口，把 `state` 原样回传给前端、下一轮再带回来即可。

## demo 前端示例

`demo/` 目录提供了基于 **layui 2.13.9** 的对接示例：

- `demo/index.html`：进度条用 `element.progress(filter, percent)`，AJAX 用 layui 自带 `layui.$`（jQuery）轮询备份/还原步进接口；
- `demo/DatabackupDemoController.php`：后端控制器参考实现（拷贝到宿主项目后按需调整命名空间与路由）。

> 扩展本身不绑定任何后台界面，demo 仅用于本地联调，接口地址在 `index.html` 顶部 `API` 配置处按实际路由修改。

## 备份集目录结构

```
runtime/databackup/
└── 20261207_120000/
    ├── manifest.json      # 备份完成后生成的清单
    ├── state.json         # 备份游标（完成并 finalize 后删除）
    ├── restore_state.json # 还原游标（完成后删除）
    ├── 001.sql
    ├── 002.sql
    └── 003.sql.gz        # 开启 gzip 时
```

## 测试

扩展自带 PHPUnit 测试：语句拆分器纯单元测试，以及「全量备份 → 分批还原 → COUNT(*) 逐表比对」集成测试。

```sh
# 安装开发依赖（含 phpunit/phpunit）
composer install

# 运行全部测试
vendor/bin/phpunit
```

集成测试需要本地 MySQL，连接信息可用环境变量覆盖：`DB_HOST` / `DB_PORT` / `DB_NAME` / `DB_USER` / `DB_PASS` / `DB_CHARSET`；测试会自动创建并清理 `<源库>_test` 临时库。

## 环境要求

- PHP >= 8.0.2
- topthink/framework >= 8.0
- PDO MySQL 扩展

## License

Apache-2.0
