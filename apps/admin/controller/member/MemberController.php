<?php
/**
 * @copyright (C)2016-2099 Hnaoyun Inc.
 * @author XingMeng
 * @email hnxsh@foxmail.com
 * @date 2019年10月05日
 *  会员控制器
 */
namespace app\admin\controller\member;

use core\basic\Controller;
use app\admin\model\member\MemberModel;

require_once dirname(__DIR__, 4) . '/include/member/include/admin-audit.fun.php';

class MemberController extends Controller
{

    private $model;

    public function __construct()
    {
        $this->model = new MemberModel();
    }

    // 会员列表
    public function index()
    {
        if ((! ! $id = get('id', 'int')) && $result = $this->model->getMember($id)) {
            $this->assign('more', true);
            $this->assign('fields', $this->model->getFields());
            $this->assign('member', $result);
        } else {
            $this->assign('list', true);
            if (! ! ($field = get('field', 'var')) && ! ! ($keyword = get('keyword', 'vars'))) {
                $result = $this->model->findMember($field, $keyword);
            } else {
                $result = $this->model->getList();
            }
            
            // 会员等级
            $this->assign('groups', model('admin.member.MemberGroup')->getSelect());
            $this->assign('members', $result);
        }
        $this->display('member/member.html');
    }

    // 会员增加
    public function add()
    {
        global $dsql;
        if ($_POST) {
            // 获取数据
            $ucode = get_auto_code($this->model->getLastCode(), 1);
            $username = post('username');
            $useremail = post('useremail');
            $usermobile = post('usermobile');
            $nickname = post('nickname');
            $password = post('password');
            $headpic = post('headpic');
            $status = post('status') ?: 1;
            $gid = post('gid');
            $score = post('score');
            $register_time = get_datetime();
            
            if (! $username) {
                alert_back('用户账号不能为空！');
            }
            
            if (! preg_match('/^[\w\@\.]+$/', $username)) {
                //alert_back('用户账号含有不允许的特殊字符！');
            }
            
            if ($useremail && ! preg_match('/^[\w]+@[\w\.]+\.[a-zA-Z]+$/', $useremail)) {
                alert_back('邮箱账号格式不正确！');
            }
            
            if ($usermobile && ! preg_match('/^1[0-9]{10}$/', $usermobile)) {
                alert_back('手机号码格式不正确！');
            }
            
            if ($username && $this->model->checkMember("username='$username' OR useremail='$username' OR usermobile='$username'")) {
                alert_back('用户名已经存在！');
            }
            
            if ($useremail && $this->model->checkMember("username='$useremail' OR useremail='$useremail' OR usermobile='$useremail'")) {
                alert_back('邮箱账号已经存在！');
            }
            
            if ($usermobile && $this->model->checkMember("username='$usermobile' OR useremail='$usermobile' OR usermobile='$usermobile'")) {
                alert_back('手机号码已经存在！');
            }
            
            if (! $password) {
                alert_back('密码不能为空！');
            } else {
                $password = md5(md5($password));
            }
            
            // 构建数据
            $data = array(
                'ucode' => $ucode,
                'username' => $username,
                'useremail' => $useremail,
                'usermobile' => $usermobile,
                'nickname' => $nickname,
                'password' => $password,
                'headpic' => $headpic,
                'status' => $status,
                'gid' => $gid,
                'wxid' => '',
                'qqid' => '',
                'wbid' => '',
                'activation' => 1,
                'score' => $score,
                'register_time' => $register_time,
                'login_count' => 0,
                'last_login_ip' => 0,
                'last_login_time' => 0
            );
            
            // 执行添加
            if ($this->model->addMember($data)) {
                $insertedId = method_exists($dsql, 'insertId') ? (int) $dsql->insertId() : 0;
                $after = $insertedId > 0 ? $this->auditPrimaryMemberRow($insertedId) : null;
                if (is_array($after) && (string) $after['ucode'] === (string) $ucode) {
                    \sh_admin_audit_append(\sh_admin_audit_member_event('member.created', $after, null, \sh_admin_audit_member_snapshot($after), '后台新增了会员账号。'));
                } else {
                    error_log('后台会员审计未写入：新增账号后无法读取主库记录。');
                }
                $this->log('新增会员成功！');
                if (! ! $backurl = get('backurl')) {
                    success('新增成功！', base64_decode($backurl));
                } else {
                    success('新增成功！', url('/admin/Member/index'));
                }
            } else {
                $this->log('新增会员失败！');
                error('新增失败！', - 1);
            }
        }
    }

    // 会员删除
    public function del()
    {
        // 执行批量删除
        if ($_POST) {
            if (! ! $list = post('list')) {
                $beforeRows = array();
                $requestedIds = is_array($list) ? $list : preg_split('/[,;\s]+/', (string) $list, -1, PREG_SPLIT_NO_EMPTY);
                $seenIds = array();
                foreach ((array) $requestedIds as $memberId) {
                    $memberId = (int) $memberId;
                    if ($memberId > 0 && empty($seenIds[$memberId]) && ($member = $this->auditPrimaryMemberRow($memberId))) {
                        $seenIds[$memberId] = true;
                        $beforeRows[] = $member;
                    }
                }
                $affected = (int) $this->model->delMemberList($list);
                if ($affected > 0) {
                    $events = array();
                    if ($affected === count($beforeRows)) {
                        foreach ($beforeRows as $member) {
                            $after = $this->auditPrimaryMemberRow((int) $member['id']);
                            if ($after === null) {
                                $events[] = \sh_admin_audit_member_event('member.deleted', $member, \sh_admin_audit_member_snapshot($member), null, '后台批量删除了会员账号。');
                            } else {
                                error_log('后台会员删除审计跳过：主库复核后目标记录仍存在。');
                            }
                        }
                    } else {
                        error_log('后台会员删除审计跳过：批量影响行数与删除前主库快照数量不一致。');
                    }
                    if ($events) {
                        \sh_admin_audit_append_batch($events);
                    }
                    $this->log('批量删除会员成功！');
                    success('删除成功！', - 1);
                } else {
                    $this->log('批量删除会员失败！');
                    error('删除失败！', - 1);
                }
            } else {
                alert_back('请选择要删除的会员！');
            }
        }
        
        if (! $id = get('id', 'int')) {
            error('传递的参数值错误！', - 1);
        }
        
        $before = $this->auditPrimaryMemberRow($id);
        $deleted = (int) $this->model->delMember($id);
        if ($deleted > 0) {
            $after = $this->auditPrimaryMemberRow($id);
            if (is_array($before) && $after === null) {
                \sh_admin_audit_append(\sh_admin_audit_member_event('member.deleted', $before, \sh_admin_audit_member_snapshot($before), null, '后台删除了会员账号。'));
            } else {
                error_log('后台会员删除审计跳过：无法通过主库快照确认删除前后的目标记录。');
            }
            $this->log('删除会员' . $id . '成功！');
            success('删除成功！', - 1);
        } else {
            $this->log('删除会员' . $id . '失败！');
            error('删除失败！', - 1);
        }
    }

    // 会员修改
    public function mod()
    {
        if (! ! $submit = post('submit')) {
            switch ($submit) {
                case 'verify1':
                    $list = post('list');
                    if (! $list) {
                        alert_back('请选择要操作的会员！');
                    }
                    $beforeRows = array();
                    $requestedIds = is_array($list) ? $list : preg_split('/[,;\s]+/', (string) $list, -1, PREG_SPLIT_NO_EMPTY);
                    $seenIds = array();
                    foreach ((array) $requestedIds as $memberId) {
                        $memberId = (int) $memberId;
                        if ($memberId > 0 && empty($seenIds[$memberId]) && ($member = $this->auditPrimaryMemberRow($memberId)) && (int) ($member['status'] ?? 0) !== 1) {
                            $seenIds[$memberId] = true;
                            $beforeRows[] = $member;
                        }
                    }
                    $affected = (int) $this->model->modMemberList($list, "status=1");
                    if ($affected > 0) {
                        $events = array();
                        if ($affected === count($beforeRows)) {
                            foreach ($beforeRows as $member) {
                                $after = $this->auditPrimaryMemberRow((int) $member['id']);
                                if (is_array($after) && (int) ($after['status'] ?? -1) === 1) {
                                    $events[] = \sh_admin_audit_member_event('member.enabled', $after, \sh_admin_audit_member_snapshot($member), \sh_admin_audit_member_snapshot($after), '后台批量启用了会员账号。');
                                } else {
                                    error_log('后台会员启用审计跳过：主库复核后状态无法确认。');
                                }
                            }
                        } else {
                            error_log('后台会员启用审计跳过：批量影响行数与变更前主库快照数量不一致。');
                        }
                        if ($events) {
                            \sh_admin_audit_append_batch($events);
                        }
                        $this->log('会员批量启用成功！');
                        success('启用成功！', - 1);
                    } else {
                        alert_back('启用失败！');
                    }
                    break;
                case 'verify0':
                    $list = post('list');
                    if (! $list) {
                        alert_back('请选择要操作的会员！');
                    }
                    $beforeRows = array();
                    $requestedIds = is_array($list) ? $list : preg_split('/[,;\s]+/', (string) $list, -1, PREG_SPLIT_NO_EMPTY);
                    $seenIds = array();
                    foreach ((array) $requestedIds as $memberId) {
                        $memberId = (int) $memberId;
                        if ($memberId > 0 && empty($seenIds[$memberId]) && ($member = $this->auditPrimaryMemberRow($memberId)) && (int) ($member['status'] ?? 0) !== 0) {
                            $seenIds[$memberId] = true;
                            $beforeRows[] = $member;
                        }
                    }
                    $affected = (int) $this->model->modMemberList($list, "status=0");
                    if ($affected > 0) {
                        $events = array();
                        if ($affected === count($beforeRows)) {
                            foreach ($beforeRows as $member) {
                                $after = $this->auditPrimaryMemberRow((int) $member['id']);
                                if (is_array($after) && (int) ($after['status'] ?? -1) === 0) {
                                    $events[] = \sh_admin_audit_member_event('member.disabled', $after, \sh_admin_audit_member_snapshot($member), \sh_admin_audit_member_snapshot($after), '后台批量禁用了会员账号。');
                                } else {
                                    error_log('后台会员禁用审计跳过：主库复核后状态无法确认。');
                                }
                            }
                        } else {
                            error_log('后台会员禁用审计跳过：批量影响行数与变更前主库快照数量不一致。');
                        }
                        if ($events) {
                            \sh_admin_audit_append_batch($events);
                        }
                        $this->log('会员批量禁用成功！');
                        success('禁用成功！', - 1);
                    } else {
                        alert_back('禁用失败！');
                    }
                    break;
            }
        }
        
        if (! $id = get('id', 'int')) {
            error('传递的参数值错误！', - 1);
        }
        
        // 单独修改状态
        if (($field = get('field', 'var')) && ! is_null($value = get('value', 'var'))) {
            $before = $this->auditPrimaryMemberRow($id);
            $changed = (int) $this->model->modMember($id, "$field='$value'");
            if ($changed > 0) {
                $after = $this->auditPrimaryMemberRow($id);
                if (is_array($before) && is_array($after)) {
                    \sh_admin_audit_append(\sh_admin_audit_member_event('member.field_updated', $after, \sh_admin_audit_member_snapshot($before), \sh_admin_audit_member_snapshot($after), '后台修改了会员字段。', array('field' => (string) $field)));
                } else {
                    error_log('后台会员字段审计跳过：主库复核后快照缺失。');
                }
                location(- 1);
            } else {
                alert_back('修改失败！');
            }
        }
        
        // 修改操作
        if ($_POST) {
            $before = $this->auditPrimaryMemberRow($id);
            
            // 获取数据
            $username = post('username');
            $useremail = post('useremail');
            $usermobile = post('usermobile');
            $nickname = post('nickname');
            $password = post('password');
            $headpic = post('headpic');
            $status = post('status')?1:0;
            $gid = post('gid');
            $score = post('score');
            $jinbi = post('jinbi');
            $validdate = post('validdate');
            
            if (! $username) {
                alert_back('用户账号不能为空！');
            }
            
            if (! preg_match('/^[\w\@\.]+$/', $username)) {
                //alert_back('用户账号含有不允许的特殊字符！');
            }
            
            if ($useremail && ! preg_match('/^[\w]+@[\w\.]+\.[a-zA-Z]+$/', $useremail)) {
                alert_back('邮箱账号格式不正确！');
            }
            
            if ($usermobile && ! preg_match('/^1[0-9]{10}$/', $usermobile)) {
                alert_back('手机号码格式不正确！');
            }
            
            if ($username && $this->model->checkMember("(username='$username' OR useremail='$username' OR usermobile='$username') AND id<>$id")) {
                alert_back('用户名已经存在！');
            }
            
            if ($useremail && $this->model->checkMember("(username='$useremail' OR useremail='$useremail' OR usermobile='$useremail') AND id<>$id")) {
                alert_back('邮箱账号已经存在！');
            }
            
            if ($usermobile && $this->model->checkMember("(username='$usermobile' OR useremail='$usermobile' OR usermobile='$usermobile') AND id<>$id")) {
                alert_back('手机号码已经存在！');
            }
            
            // 构建数据
            $data = array(
                'username' => $username,
                'useremail' => $useremail,
                'usermobile' => $usermobile,
                'nickname' => $nickname,
                'headpic' => $headpic,
                'status' => $status,
                'gid' => $gid,
                'score' => $score,
                'jinbi' => $jinbi,
                'validdate' => $validdate
            );
            
            if ($password) {
                $data['password'] = md5(md5($password));
            }
            
            // 执行添加
            $changed = (int) $this->model->modMember($id, $data);
            if ($changed > 0) {
                $after = $this->auditPrimaryMemberRow($id);
                if (is_array($before) && is_array($after)) {
                    \sh_admin_audit_append(\sh_admin_audit_member_event('member.updated', $after, \sh_admin_audit_member_snapshot($before), \sh_admin_audit_member_snapshot($after), '后台修改了会员资料。', array('changed_fields' => array_keys($data), 'password_changed' => (bool) $password)));
                } else {
                    error_log('后台会员资料审计跳过：主库复核后快照缺失。');
                }
                $this->log('修改会员成功！');
                if (! ! $backurl = get('backurl')) {
                    success('修改成功！', base64_decode($backurl));
                } else {
                    success('修改成功！', url('/admin/Member/index'));
                }
            } else {
                $this->log('修改会员失败！');
                error('修改失败！', - 1);
            }
        } else {
            // 调取修改内容
            $this->assign('mod', true);
            if (! $result = $this->model->getMember($id)) {
                error('编辑的内容已经不存在！', - 1);
            }
            $x=$result->validdate;
            if($x=='0000-00-00 00:00:00'){
                $x=$result->register_time;
                global $dsql;
                $dsql->amd("update ay_member set validdate='$x' where ucode=$id limit 1");
                $result->validdate=$x;
            }
            // 会员等级
            $this->assign('groups', model('admin.member.MemberGroup')->getSelect());
            $this->assign('member', $result);
            $this->display('member/member.html');
        }
    }

    public function author()
    {
        global $dsql;
        $OnePAGE_NUM=50;
        $uid=get('uid','int');
        $page=get('page','int');
        $status=gpvar('status');
        $sign=gpvar('sign');
        $keyword = '';
        $list = $pagebar = $username = '';
        if($uid){
            $x=$dsql->one("select username from ay_member where ucode=$uid limit 1",1);
            $username=$x['username'];
            $time=time();
            $m=date('Y-m',$time);
            $e=date('d',$time);
            for($i=$e;$i>=1;$i--){
                $c=$m.'-'.$i;
                $c=strtotime($c);
                $x=$dsql->one("select * from ay_member_author where uid=$uid and create_time='$c' limit 1",1);
                $chapter=$x['chapter'];
                $words=$x['words'];
                if(!$chapter){
                    $chapter=0;
                }
                if(!$words){
                    $words=0;
                }
                $list.='
                <tr>
                    <td>'.date('Y-m-d',$c).'</td>
                    <td>'.$chapter.'</td>
                    <td>'.$words.'</td>
                </tr>';
            }
        }else if($status){
            $arr=explode('_',$status);
            $uidcur=$arr[0];
            $status=$arr[1];
            if(!$uidcur || !is_numeric($uidcur) || ($status!='0' && $status!='1')){
                $x='数据有误！';
                $url='?p=/Member/author';
                error($x,$url,3);
            }
            $uidcur = (int) $uidcur;
            $before = $this->auditPrimaryMemberByCode($uidcur);
            if ($dsql->amd("update ay_member set status=$status where ucode=$uidcur limit 1") > 0) {
                $after = $this->auditPrimaryMemberByCode($uidcur);
                if (is_array($before) && is_array($after) && (int) ($after['status'] ?? -1) === (int) $status && (int) ($before['status'] ?? -1) !== (int) $status) {
                    \sh_admin_audit_append(\sh_admin_audit_member_event('author.status_changed', $after, \sh_admin_audit_member_snapshot($before), \sh_admin_audit_member_snapshot($after), '后台修改了作者账号状态。'));
                } else {
                    error_log('后台作者状态审计跳过：主库复核后快照缺失或状态不一致。');
                }
            }
            $url='?p=/Member/author';
            location($url);
        }else if($sign){
            $arr=explode('_',$sign);
            $uidcur=$arr[0];
            $sign=$arr[1];
            if(!$uidcur || !is_numeric($uidcur) || !$sign || !is_numeric($sign)){
                $x='数据有误！';
                $url='?p=/Member/author';
                error($x,$url,3);
            }
            $uidcur = (int) $uidcur;
            $sign = (int) $sign;
            $before = $this->auditPrimaryMemberByCode($uidcur);
            if ($dsql->amd("update ay_member set sign=$sign where ucode=$uidcur limit 1") > 0) {
                $after = $this->auditPrimaryMemberByCode($uidcur);
                if (is_array($before) && is_array($after) && (int) ($after['sign'] ?? -1) === $sign && (int) ($before['sign'] ?? -1) !== $sign) {
                    \sh_admin_audit_append(\sh_admin_audit_member_event('author.sign_changed', $after, \sh_admin_audit_member_snapshot($before), \sh_admin_audit_member_snapshot($after), '后台修改了作者签约/认证状态。'));
                } else {
                    error_log('后台作者签约状态审计跳过：主库复核后快照缺失或状态不一致。');
                }
            }
            $url='?p=/Member/author';
            location($url);
        }else{
            $input = $_GET['keyword'] ?? '';
            if (is_string($input) && mb_check_encoding($input, 'UTF-8')) {
                $keyword = mb_substr(trim($input), 0, 100, 'UTF-8');
            }
            $results = $this->model->searchAuthors($keyword, $page, $OnePAGE_NUM);
            $total = $results['total'];
            $pagenum = $results['pages'];
            $page = $results['page'];
            $prepg = $page - 1;
            $nextpg = $page < $pagenum ? $page + 1 : 0;
            $dd = $results['rows'];
            foreach($dd as $xx){
                $ucode=(int) $xx['ucode'];
                $status=$xx['status'];
                $username=htmlspecialchars((string) $xx['username'], ENT_QUOTES, 'UTF-8', false);
                $nickname=htmlspecialchars((string) $xx['nickname'], ENT_QUOTES, 'UTF-8', false);
                $x=explode(' ', (string) $xx['register_time']);
                $register_time=htmlspecialchars($x[0], ENT_QUOTES, 'UTF-8');
                $last_login_time=htmlspecialchars((string) $xx['last_login_time'], ENT_QUOTES, 'UTF-8');
                $score=(int) $xx['score'];
                $jinbi=(int) $xx['jinbi'];
                $sign=$xx['sign'];
                $x=$dsql->one("select count(*) from ay_content where uid=$ucode",1);
                $artnum=$x['count(*)'];
                if(!$artnum){
                    $artnum=0;
                }
                if($status==1){
                    $status='<a href="?p=/Member/author/status/'.$ucode.'_0"><i class="fa fa-toggle-on"></i></a>';
                }else{
                    $status='<a href="?p=/Member/author/status/'.$ucode.'_1"><i class="fa fa-toggle-off"></i></a>';
                }
                if($sign!=1){
                    $zzsh='<a href="?p=/Member/author/sign/'.$ucode.'_1"><i class="fa fa-toggle-on"></i></a>';
                    if($sign==3){
                        $zzqy='<a href="?p=/Member/author/sign/'.$ucode.'_2"><i class="fa fa-toggle-on"></i></a>';
                    }else{
                        $zzqy='<a href="?p=/Member/author/sign/'.$ucode.'_3"><i class="fa fa-toggle-off"></i></a>';
                        if($sign==4){
                            $zzqy.='<span style="position:relative;top:-3px;color:red">（申请中）</span>';
                        }
                    }
                }else{
                    $zzsh='<a href="?p=/Member/author/sign/'.$ucode.'_2"><i class="fa fa-toggle-off"></i></a>';
                    $zzqy='<a href="?p=/Member/author/sign/'.$ucode.'_3"><i class="fa fa-toggle-off"></i></a>';
                }
                $id=(int) $xx['id'];
                $list.='
                <tr>
                    <td>'.$ucode.'</td>
                    <td><a href="?p=/Member/index/id/'.$id.'&backurl='.base64_encode('?p=/Member/author').'" style="text-decoration:underline">'.$username.'</a></td>
                    <td>'.$nickname.'</td>
                    <td>'.$status.'</td>
                    <td>'.$zzsh.'</td>
                    <td>'.$zzqy.'</td>
                    <td>'.$score.'/'.$jinbi.'</td>
                    <td>'.$register_time.'</td>
                    <td>'.$last_login_time.'</td>
                    <td><a href="?p=/Sort/index/mode/4/uid/'.$ucode.'" class="layui-btn layui-btn-xs">作品（'.$artnum.'）</a></td>
                </tr>';
            }
            if (!$dd) {
                $empty = $keyword === '' ? '暂无作者' : '没有符合搜索条件的作者';
                $list = '<tr><td colspan="10" class="layui-text-center">' . $empty . '</td></tr>';
            }
            $pagebar=pagebox('author',$total,$pagenum,$page,$prepg,$nextpg,null,$keyword);
        }
        $this->assign('author_keyword',htmlspecialchars($keyword, ENT_QUOTES, 'UTF-8'));
        $this->assign('uid',$uid);
        $this->assign('list',$list);
        $this->assign('pagebar',$pagebar);
        $this->assign('username',$username);
        $this->display('member/author.html');
    }

    public function tx()
    {
        global $dsql;
        $OnePAGE_NUM=50;
        $page=get('page','int');
        $status=gpvar('status');
        $pay=gpvar('pay');
        $uid=gpvar('uid');
        $tip=gpvar('tip');
        if($status){
            $arr=explode('_',$status);
            $idx=$arr[0];
            $status=$arr[1];
            if(!$idx || !is_numeric($idx) || ($status!='0' && $status!='1')){
                $x='数据有误！';
                $url='?p=/Member/tx';
                error($x,$url,3);
            }
            require_once ROOT_PATH . '/pay/epay/orders.php';
            $idx = (int) $idx;
            $withdrawalBefore = $this->auditPrimaryRow("select idx,uid,status,ding,je,jb,pay from ay_member_money where idx=$idx and lx=5 and locate('{697}',id)>0 limit 1");
            $ownerBefore = $withdrawalBefore ? $this->auditPrimaryRow("select jinbi from ay_member where ucode=" . (int) $withdrawalBefore['uid'] . " limit 1") : array();
            try {
                $changed = epay_change_withdrawal_status($idx, $status);
            } catch (\Throwable $exception) {
                error_log('后台提现状态更新失败，错误码：' . $exception->getCode());
                $changed = false;
            }
            if (!$changed) {
                error('提现状态无法修改，请核对订单和金币余额', '?p=/Member/tx', 3);
            }
            $withdrawal = $this->auditPrimaryRow("select idx,uid,status,ding,je,jb,pay from ay_member_money where idx=" . (int) $idx . " and lx=5 and locate('{697}',id)>0 limit 1");
            $ownerAfter = $withdrawal ? $this->auditPrimaryRow("select jinbi from ay_member where ucode=" . (int) $withdrawal['uid'] . " limit 1") : array();
            if ($withdrawal && $withdrawalBefore && (string) $withdrawal['uid'] === (string) $withdrawalBefore['uid'] && (string) $withdrawal['status'] === (string) $status && (string) $withdrawalBefore['status'] !== (string) $status) {
                \sh_admin_audit_append(array(
                    'action' => 'withdrawal.status_changed', 'object_type' => 'withdrawal',
                    'object_id' => (string) $withdrawal['idx'], 'object_label' => '提现申请 #' . $withdrawal['idx'],
                    'author_id' => (string) $withdrawal['uid'], 'description' => '后台处理了作者提现申请状态。',
                    'before' => array('status' => (string) $withdrawalBefore['status'], 'pay' => (string) $withdrawalBefore['pay'], 'author_coin_balance' => $ownerBefore['jinbi'] ?? null),
                    'after' => array('status' => (string) $withdrawal['status'], 'pay' => (string) $withdrawal['pay'], 'author_coin_balance' => $ownerAfter['jinbi'] ?? null),
                    'detail' => array('amount' => $withdrawal['je'], 'coin_amount' => $withdrawal['jb'], 'order_no' => $withdrawal['ding'])
                ));
            } else {
                error_log('后台提现审计跳过：未能通过主库核实提现状态变更。');
            }
            $url='?p=/Member/tx';
            location($url);
        }else if($pay){
            $arr=explode('_',$pay);
            $idx=$arr[0];
            $pay=$arr[1];
            if(!$idx || !is_numeric($idx) || ($pay!='0' && $pay!='1' && $pay!='2')){
                $x='数据有误！';
                $url='?p=/Member/tx';
                error($x,$url,3);
            }
            $idx=(int) $idx;
            $withdrawalSql = "select idx,uid,status,pay,je,jb,ding from ay_member_money where idx=$idx and lx=5 and locate('{697}',id)>0 limit 1";
            $x=$dsql->one($withdrawalSql,1);
            $status=$x['status'] ?? 0;
            if(!$status){
                $x='提现申请已被用户取消！';
                $url='?p=/Member/tx';
                error($x,$url,3);
            }
            $beforeWithdrawal = $this->auditPrimaryRow($withdrawalSql);
            if ($dsql->amd("update ay_member_money set pay=$pay where idx=$idx and status=1 and lx=5 and locate('{697}',id)>0 limit 1") > 0) {
                $afterWithdrawal = $this->auditPrimaryRow($withdrawalSql);
                if (is_array($beforeWithdrawal) && is_array($afterWithdrawal) && (int) $afterWithdrawal['pay'] === (int) $pay && (int) $beforeWithdrawal['pay'] !== (int) $pay && (int) $afterWithdrawal['uid'] === (int) $beforeWithdrawal['uid']) {
                    \sh_admin_audit_append(array(
                        'action' => 'withdrawal.payment_status_changed', 'object_type' => 'withdrawal',
                        'object_id' => (string) $idx, 'object_label' => '提现申请 #' . $idx,
                        'author_id' => (string) $afterWithdrawal['uid'], 'description' => '后台修改了作者提现申请的付款状态。',
                        'before' => array('pay' => (string) $beforeWithdrawal['pay']), 'after' => array('pay' => (string) $afterWithdrawal['pay']),
                        'detail' => array('amount' => $afterWithdrawal['je'], 'order_no' => $afterWithdrawal['ding'])
                    ));
                } else {
                    error_log('后台提现付款状态审计跳过：主库复核后状态无法确认。');
                }
            }
            $url='?p=/Member/tx';
            location($url);
        }else if($uid){
            $arr=explode('_',$uid);
            $uidcur=$arr[0];
            $status=$arr[1];
            if(!$uidcur || !is_numeric($uidcur) || ($status!='0' && $status!='1')){
                $x='数据有误！';
                $url='?p=/Member/tx';
                error($x,$url,3);
            }
            $uidcur=(int) $uidcur;
            $before=$this->auditPrimaryMemberByCode($uidcur);
            if ($dsql->amd("update ay_member set status=$status where ucode=$uidcur limit 1") > 0) {
                $after=$this->auditPrimaryMemberByCode($uidcur);
                if (is_array($before) && is_array($after) && (int) ($after['status'] ?? -1) === (int) $status && (int) ($before['status'] ?? -1) !== (int) $status) {
                    \sh_admin_audit_append(\sh_admin_audit_member_event('member.status_changed', $after, \sh_admin_audit_member_snapshot($before), \sh_admin_audit_member_snapshot($after), '后台修改了提现申请所属会员的账号状态。'));
                } else {
                    error_log('后台会员状态审计跳过：主库复核后快照缺失或状态不一致。');
                }
            }
            $url='?p=/Member/tx';
            location($url);
        }else if($tip && is_numeric($tip)){
            if ($_POST) {
                $tip_=gpvar('tip_');
                $tip_=strip_tags($tip_);
                $tip_=trim($tip_);
                $tip_=str_replace("'","\'",$tip_);
                $tip=(int) $tip;
                $before=$dsql->one("select idx,uid,tip,je,ding from ay_member_money where idx=$tip and lx=5 and locate('{697}',id)>0 limit 1",1);
                if ($dsql->amd("update ay_member_money set tip='$tip_' where idx=$tip and lx=5 and locate('{697}',id)>0 limit 1") > 0 && $before) {
                    \sh_admin_audit_append(array(
                        'action' => 'withdrawal.tip_updated', 'object_type' => 'withdrawal',
                        'object_id' => (string) $tip, 'object_label' => '提现申请 #' . $tip,
                        'author_id' => (string) $before['uid'], 'description' => '后台修改了提现申请的提成备注。',
                        'before' => array('tip' => $before['tip']), 'after' => array('tip' => $tip_),
                        'detail' => array('amount' => $before['je'], 'order_no' => $before['ding'])
                    ));
                }
                $x='提成成功！';
                $url='?p=/Member/tx';
                success($x,$url,3);
            }
            $dtarr=$dsql->one("select * from ay_member_money where idx=$tip and lx=5 and locate('{697}',id)>0 limit 1",1);
            $id=$dtarr['id'];
            $id=str_replace('{697}','、',$id);
            $dtarr['id']=$id;
            $this->assign('dtarr',$dtarr);
            $this->display('member/tx_tip.html');
        }else{
            $x=$dsql->one("select count(*) from ay_member_money where lx=5 and locate('{697}',id)>0",1);
            $total=$x["count(*)"];
            $pagenum=ceil($total/$OnePAGE_NUM);
            $page?'':$page='1';
            $page=min($pagenum,$page);!$page?$page=1:"";
            $prepg=$page-1;
            $nextpg=($page==$pagenum?0:$page+1);
            $offset=($page-1)*$OnePAGE_NUM;
            $dd=$dsql->all("select idx,uid,status,ding,je,jb,pay,id,create_time,tip from ay_member_money where lx=5 and locate('{697}',id)>0 order by idx desc limit $offset,$OnePAGE_NUM",1);
            foreach($dd as $xx){
                $idx=$xx['idx'];
                $uid=$xx['uid'];
                $status=$xx['status'];
                $ding=$xx['ding'];
                $je=$xx['je'];
                $jb=$xx['jb'];
                $pay=$xx['pay'];
                $payxx=$xx['id'];
                $create_time=$xx['create_time'];
                $tip=$xx['tip'];
                if($pay==1){
                    $pay='<a href="?p=/Member/tx/pay/'.$idx.'_0"><i class="fa fa-toggle-on"></i></a>';
                    $yichang='<a href="?p=/Member/tx/pay/'.$idx.'_2"><i class="fa fa-toggle-off"></i></a>';
                }else{
                    if($pay==2){
                        $yichang='<a href="?p=/Member/tx/pay/'.$idx.'_1"><i class="fa fa-toggle-on"></i></a>';
                    }else{
                        $yichang='<a href="?p=/Member/tx/pay/'.$idx.'_2"><i class="fa fa-toggle-off"></i></a>';
                    }
                    $pay='<a href="?p=/Member/tx/pay/'.$idx.'_1"><i class="fa fa-toggle-off"></i></a>';
                    if($status==1){
                        $pay.='<span style="position:relative;top:-3px;color:red">（待处理）</span>';
                    }
                }
                if($status==1){
                    $status='<a href="?p=/Member/tx/status/'.$idx.'_0"><i class="fa fa-toggle-on"></i></a>';
                }else{
                    $status='<a href="?p=/Member/tx/status/'.$idx.'_1"><i class="fa fa-toggle-off"></i></a>';
                }
                $x=$dsql->one("select id,status,username,jinbi from ay_member where ucode=$uid limit 1",1);
                $id=$x['id'];
                $status2=$x['status'];
                $username=$x['username'];
                $jinbi=$x['jinbi'];
                if($status2==1){
                    $status2='<a href="?p=/Member/tx/uid/'.$uid.'_0"><i class="fa fa-toggle-on"></i></a>';
                }else{
                    $status2='<a href="?p=/Member/tx/uid/'.$uid.'_1"><i class="fa fa-toggle-off"></i></a>';
                }
                $arr=explode('{697}',$payxx);
                $pay01=$arr[0];
                $pay02=$arr[1];
                if(!$pay01 || !$pay02){
                    $zh='<span style="position:relative;top:-3px;color:red">（异常，未填账户）</span>';
                }else{
                    $zh='<font class="fxx">'.$pay01.'</font><font class="fxx">'.$pay02.'</font>';
                }
                $tip='<a href="?p=/Member/tx/tip/'.$idx.'" class="layui-btn layui-btn-xs">添加/编辑</a><br><span style="padding:5px">'.$tip.'</span>';
                $list.='
                <tr>
                    <td>'.$idx.'</td>
                    <td>'.$ding.'</td>
                    <td>'.$status.'</td>
                    <td><a href="?p=/Member/mod/id/'.$id.'&backurl='.base64_encode('?p=/Member/tx').'" style="text-decoration:underline">'.$username.'</a></td>
                    <td>'.$status2.'</td>
                    <td>'.$jinbi.'</td>
                    <td>'.$jb.'</td>
                    <td>'.$je.'</td>
                    <td>'.$zh.'</td>
                    <td>'.$pay.'</td>
                    <td>'.$yichang.'</td>
                    <td>'.$create_time.'</td>
                    <td>'.$tip.'</td>
                </tr>';
            }
            $pagebar=pagebox('tx',$total,$pagenum,$page,$prepg,$nextpg);
        }
        $list.='
        <style>
        .fxx{float:left;width:100%;height:16px;line-height:16px;overflow:hidden;}
        .fxx:first-child{margin-top:1px;}
        </style>';
        $this->assign('list',$list);
        $this->assign('pagebar',$pagebar);
        $this->display('member/tx.html');
    }

    public function order()
    {
        global $dsql;
        $OnePAGE_NUM=50;
        $page=get('page','int');

        $key = gpvar('key');
        $payok = gpvar('payok');
        $list = '';
        $sql = "WHERE lx IN ('1','2')";
        if (array_key_exists('check_order', $_POST)) {
            require_once ROOT_PATH . '/pay/epay/orders.php';
            $ding = $_POST['check_order'];
            if (!epay_order_number($ding)) {
                error('订单号无效', -1, 3);
            }
            try {
                $order = epay_order($ding);
                $state = $order ? epay_check_order($order) : 'review';
            } catch (\Throwable $exception) {
                error_log('易支付后台查单失败，错误码：' . $exception->getCode());
                $state = 'unavailable';
            }
            if ($state === 'paid') {
                success('已确认到账', -1, 3);
            }
            $messages = array('pending' => '易支付尚未确认付款', 'cancelled' => '订单已取消，尚未确认到账',
                'review' => '订单需核对，请检查商户订单号、支付金额及渠道', 'unavailable' => '暂时无法查询易支付');
            error($messages[$state], -1, 3);
        }

        if ($key) {
            $sql .= " AND (ding LIKE '%$key%' OR uid IN (SELECT ucode FROM ay_member WHERE username LIKE '%$key%'))";
        }

        $sql_ = $sql . ($payok ? " AND pay='1'" : '');

        $x=$dsql->one("select count(*) from ay_member_money $sql_",1);
        $total=$x["count(*)"];
        $pagenum=ceil($total/$OnePAGE_NUM);
        $page?'':$page='1';
        $page=min($pagenum,$page);!$page?$page=1:"";
        $prepg=$page-1;
        $nextpg=($page==$pagenum?0:$page+1);
        $offset=($page-1)*$OnePAGE_NUM;
        $dd=$dsql->all("select * from ay_member_money $sql_ order by idx desc limit $offset,$OnePAGE_NUM",1);
        foreach($dd as $xx){
            $idx=$xx['idx'];
            $uid=$xx['uid'];
            $status=$xx['status'];
            $ding=$xx['ding'];
            $je=$xx['je'];
            $jb=$xx['jb'];
            $lx=$xx['lx'];
            $pay=$xx['pay'];
            $create_time=$xx['create_time'];
            $x=$dsql->one("select username from ay_member where ucode=$uid limit 1",1);
            $username=$x['username'];
            $method = $lx == 1 ? '微信' : '支付宝';
            $action = '';
            if ($pay == 1) {
                $state = '<span style="color:red">已到账</span>';
            } else {
                $state = $pay == 3 ? '待核对' : ($status == 0 ? '已取消' : '待确认');
                if (preg_match('/\A[0-9]{1,20}\z/', $ding)) {
                    $action = '<button type="submit" name="check_order" value="'.$ding.'" class="layui-btn layui-btn-xs">易支付查单</button>';
                }
            }
            $list .= '
            <tr>
                <td>'.$idx.'</td>
                <td>'.htmlspecialchars((string) $username, ENT_QUOTES, 'UTF-8').'</td>
                <td>'.htmlspecialchars((string) $ding, ENT_QUOTES, 'UTF-8').'</td>
                <td>'.$je.'</td>
                <td>'.$state.'</td>
                <td>'.$method.'</td>
                <td>'.$create_time.'</td>
                <td>'.$action.'</td>
            </tr>';
        }
        $pagebar=pagebox('order',$total,$pagenum,$page,$prepg,$nextpg);


        $x=$dsql->one("select sum(je) from ay_member_money $sql",1);
        $je_all=$x['sum(je)'];
        if(!$je_all){
            $je_all=0;
        }
        $sql .= " AND pay='1'";
        $x=$dsql->one("select sum(je) from ay_member_money $sql",1);
        $je_1=$x['sum(je)'];
        if(!$je_1){
            $je_1=0;
        }

        $je_all='<a style="color:blue;text-decoration:underline" href="?p=/Member/order&key='.rawurlencode(stripslashes($key)).'">'.$je_all.'</a>';
        $je_1='<a style="color:blue;text-decoration:underline" href="?p=/Member/order&key='.rawurlencode(stripslashes($key)).'&payok=1">'.$je_1.'</a>';

        $tip='当前列表，总金额：'.$je_all.'，已成功支付：'.$je_1;
        $this->assign('tip',$tip);


        $this->assign('key',$key);
        $this->assign('list',$list);
        $this->assign('pagebar',$pagebar);
        $this->display('member/order.html');
    }
    
    public function mka()
    {
        global $dsql,$pay_ka;
        $ucode=(int) gpvar('ucode');
        $id=(int) gpvar('id');
        $before=$this->auditPrimaryMemberByCode($ucode);
        $x=$dsql->one("select * from ay_member where ucode=$ucode limit 1",1);
        $mka=$x['mka'] ?? 0;
        if($mka && $mka==$id){
            $changed=$dsql->amd("update ay_member set mka=0,mka_date='' where ucode=$ucode limit 1");
        }else{
            $t1=time();
            $arr=explode(',',$pay_ka);
            foreach($arr as $xx){
                $ii++;
                $arr_=explode('-',$xx);
                $x1=$arr_[0];
                $x2=$arr_[1];
                $x3=$arr_[2];
                if($ii==$id){
                    $x=$x2*24*60*60;
                    $t2=$t1+$x;
                    $mka_date=$t1.','.$t2;
                    break;
                }
            }
            if(!$mka_date){
                $mka_date=$t1.','.$t1;
            }
            $changed=$dsql->amd("update ay_member set mka=$id,mka_date='$mka_date' where ucode=$ucode limit 1");
        }
        if ($changed > 0) {
            $after=$this->auditPrimaryMemberByCode($ucode);
            if (is_array($before) && is_array($after) && (int) ($after['mka'] ?? -1) === ($mka && $mka == $id ? 0 : $id)) {
                \sh_admin_audit_append(\sh_admin_audit_member_event('member.card_membership_changed', $after, \sh_admin_audit_member_snapshot($before), \sh_admin_audit_member_snapshot($after), '后台修改了会员的卡类/会员期限。'));
            } else {
                error_log('后台会员卡类审计跳过：主库复核后快照缺失。');
            }
        }
        $x='修改成功！';
        success($x,-1,3);
    }
    
    public function addnew()
    {
        global $dsql,$pay_ka;
        if($_POST){
            $num=gpvar('num');
            $ka=gpvar('ka');
            $status=gpvar('status');
            if(!$num || !is_numeric($num)){
                $x='数据有误！';
                $url='?p=/Member/addnew';
                error($x,$url,3);
            }
            if($ka){
                $arr=explode(',',$pay_ka);
                $x=$arr[$ka-1];
                if($x){
                    $x=explode('-',$x);
                    $d=$x[1];
                }
                if($d){
                    $time1=time();
                    $t=$d*24*60*60;
                    $time2=$time1+$t;
                    $mka=$ka;
                    $mka_date=$time1.','.$time2;
                }
            }
            $auditEvents=array();
            for($i=1;$i<=$num;$i++){
                $x=randnum(8);
                $username=strtolower($x);
                $pwd=md5(md5($username));
                $x=$dsql->one("select ucode from ay_member order by ucode desc limit 1",1);
                $ucode=$x['ucode'];
                if($ucode<5){
                    $ucode=5;
                }else{
                    $ucode=$ucode+1;
                }
                $headpic='/uploads/empty/'.rand(1,100).'.gif';
                $x=strtotime('+100 year');
                $validdate=date('Y-m-d H:i:s',$x);
                // 构建数据
                $data=array(
                    'ucode' => $ucode,
                    'username' => $username,
                    'useremail' => '',
                    'usermobile' => '',
                    'nickname' => $username,
                    'password' => $pwd,
                    'headpic' => $headpic,
                    'status' => $status,
                    'gid' => 1,
                    'wxid' => '',
                    'qqid' => '',
                    'wbid' => '',
                    'activation' => 1,
                    'score' => 0,
                    'register_time' => get_datetime(),
                    'validdate' => $validdate,
                    'login_count' => 0,
                    'last_login_ip' => 0,
                    'last_login_time' => 0,
                    'mka' => $mka,
                    'mka_date' => $mka_date
                );
                foreach($data as $k => $v){
                    $x1.=$k.',';
                    $x2.="'$v',";
                }
                $x1=trim($x1,',');
                $x2=trim($x2,',');
                if ($dsql->amd("insert into ay_member ($x1) values ($x2)") > 0) {
                    $insertedId=method_exists($dsql, 'insertId') ? (int) $dsql->insertId() : 0;
                    if ($insertedId > 0) {
                        // Generated usernames are also the legacy initial password. Never persist
                        // that credential value (or its duplicate nickname) in immutable audit.
                        $safeAuditData=$data;
                        unset($safeAuditData['username'], $safeAuditData['nickname'], $safeAuditData['password']);
                        $safeAuditData['id']=$insertedId;
                        $auditEvents[]=\sh_admin_audit_member_event('member.generated', $safeAuditData, null, \sh_admin_audit_member_snapshot($safeAuditData), '后台批量生成了会员账号。');
                    } else {
                        error_log('后台会员审计未写入：批量生成账号后无法确定插入记录主键。');
                    }
                }
                $x1='';
                $x2='';
            }
            if ($auditEvents) {
                \sh_admin_audit_append_batch($auditEvents);
            }
            $x='新增成功！';
            $url='?p=/Member/index';
            success($x,$url,3);
        }
        $this->display('member/addnew.html');
    }

    /** Read one member from the primary after/before a legacy write for audit attribution. */
    private function auditPrimaryMemberRow($id)
    {
        $id = (int) $id;
        return $id > 0 ? $this->auditPrimaryRow("select * from ay_member where id=$id limit 1") : false;
    }

    private function auditPrimaryMemberByCode($ucode)
    {
        $ucode = (int) $ucode;
        return $ucode > 0 ? $this->auditPrimaryRow("select * from ay_member where ucode=$ucode limit 1") : false;
    }

    /** @return array|null|false A row, confirmed absence, or an unavailable snapshot. */
    private function auditPrimaryRow($sql)
    {
        global $dsql;
        try {
            $result = $dsql->query($sql, 'master', null, true);
            try {
                $row = $result->fetch_assoc();
                return is_array($row) ? $row : ($row === null ? null : false);
            } finally {
                $result->free();
            }
        } catch (\Throwable $exception) {
            // A snapshot error is not proof of deletion and must not break the old write.
            error_log('旧后台会员审计：主库快照读取失败。');
            return false;
        }
    }
}
function pagebox($my,$total,$pagenum,$page,$prepg,$nextpg,$uid=null,$keyword=''){
    $suffix = $keyword === '' ? '' : '&amp;keyword=' . rawurlencode($keyword);
    $numnav = '';
    if($uid){
        $pageurl='?p=/Member/'.$my.'/uid/'.$uid.'/page/';
    }else{
        $pageurl='?p=/Member/'.$my.'/page/';
    }
    !$pagenum?$prepg='':'';
    if($prepg){
        $x=str_replace('page/','',$pageurl);
        if($prepg==1){
            $xurl=$x;
        }else{
            $xurl=$pageurl.$prepg;
        }
        $pre='<a href="'.$xurl.$suffix.'">前一页</a>';
        $first='<a href="'.$x.$suffix.'">首页</a>';
    }else{
        $pre='<a class="no">前一页</a>';
        $first='<a class="no">首页</a>';
    }
    if($nextpg){
        $next='<a href="'.$pageurl.$nextpg.$suffix.'">后一页</a>';
        $last='<a href="'.$pageurl.$pagenum.$suffix.'">尾页</a>';
    }else{
        $next='<a class="no">后一页</a>';
        $last='<a class="no">尾页</a>';
    }
    if($pagenum=='1'){
        $numnav='<a class="page-num page-num-current">1</a>';
    }else if($pagenum>1){
        if($page<3){
            for($i=1;$i<=(($pagenum>=3)?3:$pagenum);$i++){
                if($page==$i){
                    $numnav.='<a class="page-num page-num-current">'.$i.'</a>';
                }else{
                    $x=str_replace('page/','',$pageurl);
                    if($i!=1){
                        $x=$pageurl.$i;
                    }
                    $numnav.='<a class="page-num" href="'.$x.$suffix.'">'.$i.'</a>';
                }
            }
        }else{
            for($i=($page-1);$i<=((($page+1)<=$pagenum)?($page+1):$pagenum);$i++){
                if($page==$i){
                    $numnav.='<a class="page-num page-num-current">'.$i.'</a>';
                }else{
                    $numnav.='<a class="page-num" href="'.$pageurl.$i.$suffix.'">'.$i.'</a>';
                }
            }
        }
        $numnav.='<a class="page-num">...</a>';
        if($page!=$pagenum && $page!=($pagenum-1)){
            (($page+5)<=$pagenum)?$page_big=($page+5):$page_big=$pagenum;
            $numnav.='<a class="page-num" href="'.$pageurl.$page_big.$suffix.'">'.$page_big.'</a>';
        }
    }
    $xxx='
    <span class="page-status">共'.$total.'条 当前'.$page.'/'.$pagenum.'页</span>
    <span class="page-index">'.$first.'</span>
    <span class="page-pre">'.$pre.'</span>
    <span class="page-numbar">'.$numnav.'</span>
    <span class="page-next">'.$next.'</span>
    <span class="page-last">'.$last.'</span>';
    return $xxx;
}
