<?php
/**
 * @copyright (C)2016-2099 Hnaoyun Inc.
 * @author XingMeng
 * @email hnxsh@foxmail.com
 * @date 2019年10月05日
 *  会员模型类
 */
namespace app\admin\model\member;

use core\basic\Config;
use core\basic\Model;

class MemberModel extends Model
{

    // 获取会员列表
    public function getList()
    {
        $field = array(
            'a.*',
            'b.gname'
        );
        $join = array(
            'ay_member_group b',
            'a.gid=b.id',
            'LEFT'
        );
        return parent::table('ay_member a')->field($field)
            ->join($join)
            ->order('a.id desc')
            ->page()
            ->select();
    }

    // 查找会员
    public function findMember($field, $keyword)
    {
        $fields = array(
            'a.*',
            'b.gname'
        );
        $join = array(
            'ay_member_group b',
            'a.gid=b.id',
            'LEFT'
        );
        return parent::table('ay_member a')->field($fields)
            ->join($join)
            ->like($field, $keyword)
            ->order('a.id desc')
            ->page()
            ->select();
    }

    // 作者管理的计数和列表必须使用同一过滤条件。
    public function searchAuthors($keyword, $page, $size)
    {
        global $dsql;
        $cfg = Config::get('database.slave') ?: Config::get('database');
        if (is_multi_array($cfg)) {
            $cfg = $cfg['slave' . mt_rand(1, count($cfg))];
        }
        $conn = $dsql->conn($cfg);

        $where = ' from ay_member where sign!=0';
        $types = '';
        $params = array();
        if ($keyword !== '') {
            // 百分号、下划线和转义符本身均按字面匹配，兼容历史 HTML 实体写入。
            $escape = array('!' => '!!', '%' => '!%', '_' => '!_');
            $like = '%' . strtr($keyword, $escape) . '%';
            $encoded = '%' . strtr(htmlspecialchars($keyword, ENT_QUOTES, 'UTF-8'), $escape) . '%';
            $where .= " and (nickname like ? escape '!' or username like ? escape '!'";
            $types = 'ss';
            $params = array($like, $like);
            if ($encoded !== $like) {
                $where .= " or nickname like ? escape '!' or username like ? escape '!'";
                $types .= 'ss';
                array_push($params, $encoded, $encoded);
            }
            if (preg_match('/^[0-9]{1,10}$/D', $keyword)) {
                $where .= ' or ucode=?';
                $types .= 'i';
                $params[] = (int) $keyword;
            }
            $where .= ')';
        }

        $count = $conn->prepare('select count(*) as total' . $where);
        if ($types !== '') $count->bind_param($types, ...$params);
        $count->execute();
        $total = (int) $count->get_result()->fetch_assoc()['total'];
        $count->close();

        $pages = max(1, (int) ceil($total / $size));
        $page = min($pages, max(1, (int) $page));
        $offset = ($page - 1) * $size;
        $params[] = $offset;
        $params[] = $size;
        $list = $conn->prepare('select id,ucode,status,username,nickname,register_time,last_login_time,score,jinbi,sign' . $where . ' order by id desc limit ?,?');
        $list->bind_param($types . 'ii', ...$params);
        $list->execute();
        $rows = $list->get_result()->fetch_all(MYSQLI_ASSOC);
        $list->close();
        $conn->close();
        return array('total' => $total, 'pages' => $pages, 'page' => $page, 'rows' => $rows);
    }

    // 检查会员
    public function checkMember($where)
    {
        return parent::table('ay_member')->where($where)->find();
    }

    // 获取最后一个code
    public function getLastCode()
    {
        return parent::table('ay_member')->order('id DESC')->value('ucode');
    }

    // 获取会员详情
    public function getMember($id)
    {
        $field = array(
            'a.*',
            'b.gname'
        );
        $join = array(
            'ay_member_group b',
            'a.gid=b.id',
            'LEFT'
        );
        return parent::table('ay_member a')->field($field)
            ->join($join)
            ->where("a.id=$id")
            ->find();
    }

    // 添加会员
    public function addMember(array $data)
    {
        return parent::table('ay_member')->insert($data);
    }

    // 删除会员
    public function delMember($id)
    {
        return parent::table('ay_member')->where("id=$id")->delete();
    }

    // 删除会员
    public function delMemberList($ids)
    {
        return parent::table('ay_member')->delete($ids);
    }

    // 修改会员
    public function modMember($id, $data)
    {
        return parent::table('ay_member')->where("id=$id")->update($data);
    }

    // 修改会员
    public function modMemberList($ids, $data)
    {
        return parent::table('ay_member')->in('id', $ids)->update($data);
    }

    // 会员字段
    public function getFields()
    {
        return parent::table('ay_member_field')->where('status=1')
            ->order('sorting')
            ->select();
    }
}