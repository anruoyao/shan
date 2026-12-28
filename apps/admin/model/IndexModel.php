<?php
/**
 * @copyright (C)2016-2099 Hnaoyun Inc.
 * @author XingMeng
 * @email hnxsh@foxmail.com
 * @date 2017年3月13日
 *  首页模型类
 */
namespace app\admin\model;

use core\basic\Config;
use core\basic\Model;
use ShanEditorialAccess as EditorialAccess;

require_once dirname(__DIR__, 3) . '/include/editorial-access.php';

class IndexModel extends Model
{

    // 检查用户账号密码
    public function login($where)
    {
        // 执行登录
        $result = parent::table('ay_user')->field('id,ucode,username,realname')
            ->where($where)
            ->where('status=1')
            ->find();
        
        if ($result) { // 登录成功
            $this->updateLogin($where); // 执行更新登录记录
            $access = $this->activeAuthorization((string) $result->id, (string) $result->ucode);
            if ($access === null) return false;
            $menus = $this->getUserMenu($result->ucode, $access['full']);
            $result->menus = get_tree($menus, 0, 'mcode', 'pcode');
            $result->rcodes = $access['roles'];
            $result->levels = $access['levels'];
            
            $acodes = $this->getUserAcode($result->ucode, $access['full']);
            $areas = $this->getAreas();
            $first_acode = $areas[0]->acode;
            if (in_array($first_acode, $acodes)) {
                array_unshift($acodes, $first_acode);
                $acodes = array_unique($acodes);
            }
            $result->acodes = $acodes;
            $result->area_map = get_mapping($areas, 'name', 'acode'); // 区域代码名称映射表
            $result->area_tree = $this->getUserAreaTree($areas, 0, 'acode', 'pcode', 'son', $result->acodes); // 当前用户的区域树
            return $result;
        } else {
            return false;
        }
    }

    // 用户登录成功后更新登录信息
    private function updateLogin($where)
    {
        $data = array(
            'last_login_ip' => ip2long(get_user_ip()),
            'login_count' => '+=1'
        );
        return parent::table('ay_user')->where($where)
            ->autoTime()
            ->update($data);
    }

    /** A single primary read for the active identity and all current grants. */
    public function activeAuthorization(string $id, string $ucode): ?array
    {
        if (!preg_match('/\A[1-9][0-9]{0,9}\z/', $id) || !preg_match('/\A[1-9][0-9]{0,17}\z/', $ucode)) return null;
        $founder = EditorialAccess::isFounder($id, $ucode);
        if (!$founder && ($id === '1' || $ucode === '10001')) return null;
        $sql = "SELECT u.ucode,ur.rcode AS assigned_role,r.rcode,l.level FROM ay_user u
            LEFT JOIN ay_user_role ur ON ur.ucode=u.ucode LEFT JOIN ay_role r ON r.rcode=ur.rcode
            LEFT JOIN ay_role_level l ON l.rcode=r.rcode WHERE u.id=$id AND u.ucode='$ucode' AND u.status=1
            ORDER BY r.rcode,l.level";
        // The mysqli installation supports direct SELECT on the primary. Keep
        // SQLite / PDO-only historical installations usable through their adapter.
        if (Config::get('database.type') === 'mysqli') {
            $result = $this->query($sql, 'master');
            $rows = $result->fetch_all(MYSQLI_ASSOC);
            $result->free();
        } else {
            $rows = $this->all($sql, 1);
        }
        if (!$rows || (string)$rows[0]['ucode'] !== $ucode) return null;
        $roles = $levels = [];
        foreach ($rows as $row) {
            if ($row['rcode'] !== null && $row['rcode'] === $row['assigned_role']) $roles[] = (string) $row['rcode'];
            if ($row['level'] !== null && $row['level'] !== '') $levels[] = (string) $row['level'];
        }
        return ['full'=>$founder || EditorialAccess::isChief($roles),
            'roles'=>array_values(array_unique($roles)), 'levels'=>array_values(array_unique($levels))];
    }

    // 获取用户菜单列表
    public function getUserMenu($ucode, bool $full = false)
    {
        if ($full) {
            $field = array(
                'id',
                'mcode',
                'pcode',
                'name',
                'url',
                'shortcut',
                'ico',
                'sorting',
                'status'
            );
            $order = array(
                'sorting',
                'pcode',
                'id'
            );
            $result = parent::table('ay_menu')->distinct()
                ->field($field)
                ->order($order)
                ->select();
        } else {
            $table = array(
                'ay_user',
                'ay_user_role',
                'ay_role',
                'ay_role_level',
                'ay_menu'
            );
            $field = array(
                'ay_menu.id',
                'ay_menu.mcode',
                'ay_menu.pcode',
                'ay_menu.name',
                'ay_menu.url',
                'ay_menu.shortcut',
                'ay_menu.ico',
                'ay_menu.sorting',
                'ay_menu.status'
            );
            $where = array(
                "ay_user.ucode='$ucode'",
                "ay_user.ucode=ay_user_role.ucode",
                "ay_role.rcode=ay_user_role.rcode",
                "ay_role.rcode=ay_role_level.rcode",
                "ay_menu.url=ay_role_level.level"
            );
            $order = array(
                'ay_menu.sorting',
                'ay_menu.pcode',
                'ay_menu.id'
            );
            $result = parent::table($table)->distinct()
                ->field($field)
                ->where($where)
                ->order($order)
                ->select();
        }
        return $result;
    }

    // 获取用户的角色代码
    public function getUserRcode($ucode)
    {
        return parent::table('ay_user_role')->where("ucode='$ucode'")->column('rcode');
    }

    // 获取用户权限列表
    public function getUserLevel($ucode)
    {
        $table = array(
            'ay_user',
            'ay_user_role',
            'ay_role',
            'ay_role_level'
        );
        $where = array(
            "ay_user.ucode='$ucode'",
            'ay_user.status=1',
            "ay_user.ucode=ay_user_role.ucode",
            "ay_role.rcode=ay_user_role.rcode",
            "ay_role.rcode=ay_role_level.rcode"
        );
        return parent::table($table)->distinct()
            ->where($where)
            ->column('ay_role_level.level');
    }

    // 获取用户可管理的区域代码
    public function getUserAcode($ucode, bool $full = false)
    {
        if ($full) {
            $result = parent::table('ay_area')->distinct()->column('acode');
        } else {
            $table = array(
                'ay_user',
                'ay_user_role',
                'ay_role',
                'ay_role_area',
                'ay_area'
            );
            $where = array(
                "ay_user.ucode = '$ucode'",
                "ay_user.ucode=ay_user_role.ucode",
                "ay_role.rcode=ay_user_role.rcode",
                "ay_role.rcode=ay_role_area.rcode",
                "ay_area.acode=ay_role_area.acode"
            );
            $result = parent::table($table)->distinct()
                ->where($where)
                ->column('ay_area.acode');
        }
        return $result;
    }

    // 获取区域列表
    public function getAreas()
    {
        $result = parent::table('ay_area')->field('pcode,acode,name,is_default')
            ->order('is_default DESC,pcode,acode')
            ->select();
        return $result;
    }

    // 生成授权的区域树
    public function getUserAreaTree($data, $tid, $idField, $pidField, $sonName = 'son', $valid = array())
    {
        $tree = array();
        foreach ($data as $key => $value) {
            if ($value->$pidField == "$tid") { // 父亲找到儿子
                $value->$sonName = $this->getUserAreaTree($data, $value->$idField, $idField, $pidField, $sonName, $valid);
                if ($value->$sonName) {
                    $tree[] = $value;
                } elseif (in_array($value->$idField, $valid)) {
                    $tree[] = $value;
                }
            }
        }
        return $tree;
    }

    // 检查当前用户密码
    public function checkUserPwd($password)
    {
        return parent::table('ay_user')->field('id')
            ->where("id=" . session('id') . " AND password='$password'")
            ->find();
    }

    // 修改当前用户信息
    public function modUserInfo($data)
    {
        return parent::table('ay_user')->where("id=" . session('id'))->update($data);
    }

    // 获取用户信息
    public function getUserInfo($ucode)
    {
        $result = parent::table('ay_user')->field('id,ucode,username,realname,last_login_ip,update_time,login_count')
            ->where("ucode='$ucode'")
            ->find();
        return $result;
    }
}
