<?php
namespace app\admin\controller\system;

use core\basic\Controller;

/**
 * App 版本管理：发布 App 新版本，供 App 端检查更新。
 */
require_once ROOT_PATH . '/include/site-notice.fun.php';
require_once ROOT_PATH . '/include/member/include/admin-desk-audit.fun.php';

class AppController extends Controller
{
    // 版本列表
    public function index()
    {
        global $dsql;

        $rows = $dsql->all("select * from ay_app_version order by version_code desc,id desc", 1, usedbname());
        $list = '';
        foreach ((array) $rows as $row) {
            $id = intval($row['id']);
            $versionName = $row['version_name'];
            $versionCode = intval($row['version_code']);
            $downloadUrl = $row['download_url'];
            $forceText = intval($row['force_update']) === 1
                ? '<span class="layui-badge layui-bg-red">强制</span>'
                : '否';

            if (intval($row['status']) === 1) {
                $status = '<a href="?p=/App/status/id/' . $id . '/value/0" title="点击停用"><i class="fa fa-toggle-on"></i></a>';
            } else {
                $status = '<a href="?p=/App/status/id/' . $id . '/value/1" title="点击启用"><i class="fa fa-toggle-off"></i></a>';
            }

            $list .= '
            <tr>
                <td>' . $id . '</td>
                <td>V' . $versionName . '</td>
                <td>' . $versionCode . '</td>
                <td><a href="' . $downloadUrl . '" target="_blank">' . $downloadUrl . '</a></td>
                <td>' . $forceText . '</td>
                <td>' . $status . '</td>
                <td>' . $row['create_time'] . '</td>
                <td>
                    <a href="?p=/App/del/id/' . $id . '" onclick="return confirm(\'确定删除该版本吗？\')" class="layui-btn layui-btn-xs layui-btn-danger" title="删除">删除</a>
                    <a href="?p=/App/edit/id/' . $id . '" class="layui-btn layui-btn-xs">编辑</a>
                </td>
            </tr>';
        }

        if ($list === '') {
            $list = '<tr><td colspan="8" style="text-align:center;color:#999;">暂无版本记录，请先在「新增版本」中发布</td></tr>';
        }

        $this->assign('version_list', $list);
        $this->display('system/app.html');
    }

    // 新增版本
    public function add()
    {
        global $dsql;

        $versionName = gpvar('version_name');
        $versionCode = intval(gpvar('version_code'));
        $downloadUrl = gpvar('download_url');
        $changelog = gpvar('changelog');
        $forceUpdate = intval(gpvar('force_update')) === 1 ? 1 : 0;
        $status = intval(gpvar('status')) === 0 ? 0 : 1;

        if (! $versionName) {
            sh_site_notice_alert_back('版本号不能为空！');
        }
        if ($versionCode <= 0) {
            sh_site_notice_alert_back('版本序号必须为大于 0 的整数！');
        }
        if (! $downloadUrl) {
            sh_site_notice_alert_back('下载地址不能为空！');
        }

        $now = get_datetime();
        $sql = "insert into ay_app_version
            (version_name,version_code,download_url,changelog,force_update,status,create_time,update_time)
            values
            ('$versionName',$versionCode,'$downloadUrl','$changelog',$forceUpdate,$status,'$now','$now')";
        $result = $dsql->amd($sql, usedbname());
        if ($result) {
            sh_admin_desk_receipt($dsql, 'app_release.created', null);
            $this->log('新增 App 版本 ' . $versionName . ' 成功！');
            sh_site_notice_success('新增版本成功！', '?p=/App/index');
        } else {
            $this->log('新增 App 版本 ' . $versionName . ' 失败！');
            sh_site_notice_error('新增版本失败！', -1);
        }
    }

    // 编辑版本
    public function edit()
    {
        global $dsql;

        $id = get('id', 'int');
        if (! $id) {
            sh_site_notice_error('传递的参数值错误！', -1);
        }

        if ($_POST) {
            $versionName = gpvar('version_name');
            $versionCode = intval(gpvar('version_code'));
            $downloadUrl = gpvar('download_url');
            $changelog = gpvar('changelog');
            $forceUpdate = intval(gpvar('force_update')) === 1 ? 1 : 0;
            $status = intval(gpvar('status')) === 0 ? 0 : 1;

            if (! $versionName) {
                sh_site_notice_alert_back('版本号不能为空！');
            }
            if ($versionCode <= 0) {
                sh_site_notice_alert_back('版本序号必须为大于 0 的整数！');
            }
            if (! $downloadUrl) {
                sh_site_notice_alert_back('下载地址不能为空！');
            }

            $now = get_datetime();
            $sql = "update ay_app_version set
                version_name='$versionName',version_code=$versionCode,download_url='$downloadUrl',
                changelog='$changelog',force_update=$forceUpdate,status=$status,update_time='$now'
                where id=$id limit 1";
            $result = $dsql->amd($sql, usedbname());
            if ($result) {
                sh_admin_desk_receipt($dsql, 'app_release.updated', $id);
                $this->log('编辑 App 版本 ' . $versionName . ' 成功！');
                sh_site_notice_success('编辑版本成功！', '?p=/App/index');
            } else {
                $this->log('编辑 App 版本 ' . $versionName . ' 失败！');
                sh_site_notice_error('编辑版本失败！', -1);
            }
        }

        $row = $dsql->one("select * from ay_app_version where id=$id limit 1", 0, usedbname());
        if (! $row) {
            error('该版本记录不存在！', -1);
        }
        $this->assign('dtarr', $row);
        $this->display('system/appedit.html');
    }

    // 删除版本
    public function del()
    {
        global $dsql;

        $id = get('id', 'int');
        if (! $id) {
            error('传递的参数值错误！', -1);
        }

        $result = $dsql->amd("delete from ay_app_version where id=$id limit 1", usedbname());
        if ($result) {
            sh_admin_desk_receipt($dsql, 'app_release.deleted', $id);
            $this->log('删除 App 版本 ' . $id . ' 成功！');
            location(-1);
        } else {
            $this->log('删除 App 版本 ' . $id . ' 失败！');
            error('删除失败！', -1);
        }
    }

    // 启用 / 停用
    public function status()
    {
        global $dsql;

        $id = get('id', 'int');
        if (! $id) {
            error('传递的参数值错误！', -1);
        }

        $value = intval(get('value')) === 1 ? 1 : 0;
        $result = $dsql->amd("update ay_app_version set status=$value where id=$id limit 1", usedbname());
        if ($result) {
            sh_admin_desk_receipt($dsql, $value === 1 ? 'app_release.enabled' : 'app_release.disabled', $id);
            $this->log('修改 App 版本状态 ' . $id . ' 成功！');
            location(-1);
        } else {
            $this->log('修改 App 版本状态 ' . $id . ' 失败！');
            error('修改失败！', -1);
        }
    }
}
