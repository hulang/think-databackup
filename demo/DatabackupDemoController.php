<?php

/**
 * demo 后端对接参考（非扩展内置控制器，需宿主项目按需拷贝到自己的 controller / route）。
 *
 * 约定：所有接口返回 JSON：{"code": 0, "msg": "ok", "data": <state|manifest>}
 * 前端把后端返回的 state 原样带回下一次步进接口；扩展分批方法返回的 progress
 * 字段直接用于 layui 进度条渲染。
 *
 * 路由示例（宿主 route/app.php）：
 *   Route::post('databackup/backup/start',  \app\controller\DatabackupDemo::class . '@backupStart');
 *   Route::post('databackup/backup/step',   \app\controller\DatabackupDemo::class . '@backupStep');
 *   Route::post('databackup/backup/finalize',\app\controller\DatabackupDemo::class . '@backupFinalize');
 *   Route::post('databackup/restore/start',  \app\controller\DatabackupDemo::class . '@restoreStart');
 *   Route::post('databackup/restore/step',   \app\controller\DatabackupDemo::class . '@restoreStep');
 */

namespace app\controller;

use think\databackup\facade\Databackup;
use think\Request;

class DatabackupDemo
{
    /** 初始化分批备份 */
    public function backupStart(Request $request)
    {
        $payload = $request->post();

        $state = Databackup::startBackup(
            (array) ($payload['tables'] ?? []),
            (bool) ($payload['structure'] ?? true),
            (bool) ($payload['data'] ?? true),
            (bool) ($payload['gzip'] ?? false),
            $payload['name'] ?? null
        );

        return json(['code' => 0, 'msg' => 'ok', 'data' => $state]);
    }

    /** 推进一步备份，凭上一次 state 续跑 */
    public function backupStep(Request $request)
    {
        $state = Databackup::backupStep((array) $request->post('state', []));

        return json(['code' => 0, 'msg' => 'ok', 'data' => $state]);
    }

    /** 备份完成后生成 manifest */
    public function backupFinalize(Request $request)
    {
        $manifest = Databackup::finalizeBackup((array) $request->post('state', []));

        return json(['code' => 0, 'msg' => 'ok', 'data' => $manifest]);
    }

    /** 初始化分批还原 */
    public function restoreStart(Request $request)
    {
        $state = Databackup::startRestore(
            (string) $request->post('name', ''),
            (bool) $request->post('structure', true),
            (bool) $request->post('data', true)
        );

        return json(['code' => 0, 'msg' => 'ok', 'data' => $state]);
    }

    /** 推进一步还原，凭上一次 state 续跑 */
    public function restoreStep(Request $request)
    {
        $batch = (int) $request->post('batch', 200);
        $state = Databackup::restoreStep((array) $request->post('state', []), $batch);

        return json(['code' => 0, 'msg' => 'ok', 'data' => $state]);
    }
}
