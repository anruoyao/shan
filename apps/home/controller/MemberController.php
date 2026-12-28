<?php
/**
 * @copyright (C)2016-2099 Hnaoyun Inc.
 * @author XingMeng
 * @email hnxsh@foxmail.com
 * @date 2020年06月26日
 *  会员前台控制器
 */
namespace app\home\controller;

use core\basic\Controller;
use app\home\model\MemberModel;
use core\basic\Url;

$x=ROOT_PATH.'/i'.'nc'.'l'.'ud'.'e/me'.'m'.'ber/inc'.'lude/m'.'e'.'mbe'.'r.f'.'u'.'n.php';
require_once($x);
require_once ROOT_PATH . '/include/member-profile.fun.php';
require_once ROOT_PATH . '/include/member/include/member-auth-audit.fun.php';
require_once ROOT_PATH . '/include/member/include/book-contract.fun.php';
require_once ROOT_PATH . '/include/member/include/auth-dialog.fun.php';
require_once ROOT_PATH . '/include/club.fun.php';
require_once ROOT_PATH . '/include/site-notice.fun.php';

class MemberController extends Controller
{

    protected $parser;

    protected $model;

    protected $htmldir;

    public function __construct()
    {
        $this->model=new MemberModel();
        $this->parser=new ParserController();
        $this->htmldir=$this->config('tpl_html_dir') ? $this->config('tpl_html_dir') . '/' : '';

        global $dsql;
        $uid=session('pboot_ucode');
        if($uid){
            $member=$dsql->one("select autologin from ay_member where ucode=$uid limit 1",1);
            if(!empty($member['autologin'])){
                $this->clearMemberSession();
            }
        }
    }

    private function clearMemberSession()
    {
        foreach(array('pboot_uid','pboot_ucode','pboot_username','pboot_useremail','pboot_usermobile','pboot_gid','pboot_gcode','pboot_gname') as $key){
            session($key,'');
        }
        sh_club_revoke_auth();
    }

    // 独立登录页已移除；旧 GET 地址打开读者弹窗，POST 维持既有校验。
    public function login()
    {
        global $dsql;
        $isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
        $fetchDest = $_SERVER['HTTP_SEC_FETCH_DEST'] ?? '';
        $isFrame = ($_GET['auth_modal'] ?? '') === '1' && in_array($fetchDest, array('', 'iframe', 'frame'), true);
        $returnUrl = sh_member_auth_return_url($_POST['auth_return'] ?? $_GET['auth_return'] ?? $_GET['backurl'] ?? '');
        // 已经登录时跳转到用户中心
        $uid=session('pboot_ucode');
        if ($uid) {
            $x=$dsql->one("select autologin from ay_member where ucode=$uid limit 1",1);
            $o=$x['autologin'];
            if($o){
                session('pboot_uid',0);
                session('pboot_ucode',0);
                sh_club_revoke_auth();
            }elseif ((!$isFrame || $isPost) && !sh_club_requires_password($returnUrl)) {
                location(pbcode('member','ucenter','','all'));
            }
        }
        $log_url = $returnUrl ?: sh_member_auth_return_url($_SERVER['HTTP_REFERER'] ?? '')
            ?: sh_member_auth_return_url(session('log_url')) ?: pcbase('all');
        // 执行登录验证
        if($isPost){
            if ($this->config('login_status') === '0') {
                sh_member_auth_audit_append(
                    'legacy_member_web',
                    'auth.login.denied',
                    'denied',
                    0,
                    0,
                    array('reason' => 'login_disabled')
                );
                error('系统已经关闭登录功能，请到后台开启再试！');
            }

            // 验证码验证
            $checkcode=strtolower(post('checkcode', 'var'));
            if ($this->config('login_check_code') !== '0') {
                if (! $checkcode) {
                    sh_member_auth_audit_append(
                        'legacy_member_web',
                        'auth.login.denied',
                        'denied',
                        0,
                        0,
                        array('reason' => 'captcha_missing')
                    );
                    sh_site_notice_alert_back('验证码不能为空！');
                }

                if ($checkcode != session('checkcode')) {
                    sh_member_auth_audit_append(
                        'legacy_member_web',
                        'auth.login.denied',
                        'denied',
                        0,
                        0,
                        array('reason' => 'captcha_invalid')
                    );
                    sh_site_notice_alert_back('验证码错误！');
                }
            }

            $username=post('username');
            $password=post('password');

            if (! $username) {
                sh_member_auth_audit_append(
                    'legacy_member_web',
                    'auth.login.denied',
                    'denied',
                    0,
                    0,
                    array('reason' => 'username_missing')
                );
                sh_site_notice_alert_back('用户账号不能为空！');
            }

            // 检查用户名
            if (! $this->model->checkUsername("username='$username' or useremail='$username' or usermobile='$username'")) {
                sh_member_auth_audit_append(
                    'legacy_member_web',
                    'auth.login.denied',
                    'denied',
                    0,
                    0,
                    array('reason' => 'account_missing')
                );
                sh_site_notice_alert_back('用户账号不存在！');
            }

            // 检查密码
            if (! $password) {
                sh_member_auth_audit_append(
                    'legacy_member_web',
                    'auth.login.denied',
                    'denied',
                    0,
                    0,
                    array('reason' => 'password_missing')
                );
                sh_site_notice_alert_back('用户密码不能为空！');
            } else {
                $password=md5(md5($password));
            }

            // 登录验证
            if (! ! $login=$this->model->login("(username='$username' or useremail='$username' or usermobile='$username') AND password='$password'")) {
                if (! $login->status) {
                    sh_member_auth_audit_append(
                        'legacy_member_web',
                        'auth.login.denied',
                        'denied',
                        0,
                        0,
                        array('reason' => 'inactive')
                    );
                    sh_site_notice_alert_back('您的账号待审核，请联系管理员！');
                }
                session('pboot_uid', $login->id);
                session('pboot_ucode', $login->ucode);
                session('pboot_username', $login->username);
                session('pboot_useremail', $login->seremail);
                session('pboot_usermobile', $login->usermobile);
                $gcode=$login->gid;
                session('pboot_gcode', $gcode);
                $x=$dsql->one("select id from ay_member_group where gcode=$gcode limit 1",1);
                $gid=$x['id'];
                session('pboot_gid', $gid);
                session('pboot_gname', $login->gname);
                if (sh_club_mode() !== 'off' && (int) $login->status === 1 && empty($login->autologin)) {
                    sh_club_confirm_password_login($login->id, $login->ucode);
                } else {
                    sh_club_revoke_auth();
                }
                $uid=$login->ucode;
                $username=$login->username;
                $x=$dsql->one("select register_time from ay_member where ucode=$uid limit 1",1);
                $register_time=$x['register_time'];
                $register_time=strtotime($register_time);
                $url=wapbase('all').'?login/'.$uid.'/'.$username.'/'.$register_time.'/';
                $bu=sh_member_auth_book_ref($_POST['bu'] ?? '');
                if($bu && !$returnUrl){
                    $wap=($_POST['wap'] ?? '') === 'wap' ? 'wap' : '';
                    $arr=explode('.',$bu,2);
                    $id=$arr[0];
                    $xid=$arr[1] ?? '';
                    if($xid){
                        $log_url=pbcode('article',$xid,'','all','','',$wap);
                    }else{
                        $x=ROOT_PATH.'/include/chapter_pbcode_xyz/index.php';
                        if(file_exists($x)){
                            $log_url=pbcode('book',$id,'','all','','',$wap);
                        }else{
                            $log_url=pbcode('content',$id,'','all','','',$wap);
                        }
                    }
                }
                // A community return is already on the authenticated site. Do not run the
                // legacy WAP identity bridge after signing the community proof: that bridge
                // is not a password event and must revoke any proof it overwrites.
                if (!sh_club_is_login_return($returnUrl)) {
                    $log_url.='{697}'.$url;
                }
                sh_member_auth_audit_append(
                    'legacy_member_web',
                    'auth.login.succeeded',
                    'success',
                    (int) $login->id,
                    (int) $login->ucode
                );
                $x='登录成功！';
                success($x,$log_url,3);
            } else {
                sh_member_auth_audit_append(
                    'legacy_member_web',
                    'auth.login.denied',
                    'denied',
                    0,
                    0,
                    array('reason' => 'bad_password')
                );
                sh_site_notice_alert_back('账号密码错误，请核对后重试！', 0);
            }
        } else {
            header('Cache-Control: private, no-store');
            $frameOrigins = array();
            foreach (array(pcbase('all'), wapbase('all')) as $base) {
                $origin = sh_member_auth_origin(parse_url($base) ?: array());
                if ($origin !== '') $frameOrigins[] = $origin;
            }
            header("Content-Security-Policy: frame-ancestors 'self' " . implode(' ', array_unique($frameOrigins)));
            $this->tpl('login-dialog');
        }
    }

    private function readerLoginRequired(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && !is_ajax()) {
            $requestUri = $_SERVER['REQUEST_URI'] ?? '';
            $wap = (strpos($requestUri, '/wap/') === 0 || strpos($requestUri, '/wap?') === 0) ? 'wap' : '';
            sh_member_auth_login_redirect($requestUri, '', $wap);
        }
        sh_site_notice_login_required('未登录！', pbcode('member', 'login', '', 'all'), 3);
    }

    // 会员注册页面
    public function register()
    {
        global $dsql;
        // 已经登录时跳转到用户中心
        $uid=session('pboot_ucode');
        if ($uid) {
            $x=$dsql->one("select autologin from ay_member where ucode=$uid limit 1",1);
            $o=$x['autologin'];
            if($o){
                session('pboot_uid',0);
                session('pboot_ucode',0);
                sh_club_revoke_auth();
            }else{
                location(pbcode('member','ucenter','','all'));
            }
        }
        $returnUrl = sh_member_auth_return_url($_POST['auth_return'] ?? $_GET['auth_return'] ?? $_GET['backurl'] ?? '');
        $bookRef = sh_member_auth_book_ref($_POST['bu'] ?? $_GET['bu'] ?? '');
        $wap = (($_POST['wap'] ?? $_GET['w'] ?? $_GET['wap'] ?? '') === 'wap') ? 'wap' : '';
        $log_url=$_SERVER['HTTP_REFERER'] ?? '';
        if(!strstr($log_url,'login') && !strstr($log_url,'register')){
            session('log_url',$log_url);
        }
        $x=session('log_url');
        if($x){
            $log_url=$x;
            $x=strstr($log_url,'//');
            $x=str_replace('//','',$x);
            $x=strstr($x,'/');
            $x=ltrim($x,'/');
            if(!$x){
                $log_url=pbcode('member','ucenter','','all');
            }else{
                $x=trim($x,'/');
                $x='/'.$x.'/';
                if($x==pcbase()){
                    $log_url=pbcode('member','ucenter','','all');
                }
            }
        }else{
            $log_url=pbcode('member','ucenter','','all');
        }
        // 执行注册
        if($_POST){
            if ($this->config('register_status') === '0') {
                error('系统已经关闭注册功能，请到后台开启再试！');
            }

            if (($_POST['terms_accepted'] ?? '') !== '1') {
                sh_site_notice_alert_back('请阅读并同意《用户服务协议》和《隐私政策》后再注册！');
            }

            if (time() - session('lastreg') < 10) {
                sh_site_notice_alert_back('您注册太频繁了，请稍后再试！');
            }

            // 验证码验证
            $checkcode=strtolower(post('checkcode', 'var'));
            if ($this->config('register_check_code') !== '0') {
                if (! $checkcode) {
                    sh_site_notice_alert_back('验证码不能为空！');
                }

                if ($checkcode != session('checkcode')) {
                    sh_site_notice_alert_back('验证码错误！');
                }
            }

            $ucode=get_auto_code($this->model->getLastUcode(), 1);
            if($ucode<5){
                $ucode=5;
            }
            $username=post('username'); // 接受用户名、邮箱、手机三种方式
            $nickname=trim(strip_tags(post('nickname')));
            $password=post('password');
            $rpassword=post('rpassword');

            $useremail='';
            $usermobile='';
            // 注册类型判断
            if ($this->config('register_type')==2) { // 邮箱注册
                $useremail=$username;
                if (! $useremail) {
                    sh_site_notice_alert_back('账号不能为空，请输入注册的邮箱账号！');
                }
                if (! preg_match('/^[\w]+@[\w\.]+\.[a-zA-Z]+$/', $useremail)) {
                    sh_site_notice_alert_back('账号格式不正确，请输入正确的邮箱账号！');
                }
                if ($this->model->checkUsername("useremail='$useremail' OR username='$useremail'")) {
                    sh_site_notice_alert_back('您输入的邮箱已被注册！');
                }
            } elseif ($this->config('register_type')==3) { // 手机注册
                $usermobile=$username;
                if (! $usermobile) {
                    sh_site_notice_alert_back('账号不能为空，请输入注册的手机号码！');
                }
                if (! preg_match('/^1[0-9]{10}$/', $usermobile)) {
                    sh_site_notice_alert_back('账号格式不正确，请输入正确的手机号码！');
                }
                if ($this->model->checkUsername("usermobile='$usermobile' OR username='$usermobile'")) {
                    sh_site_notice_alert_back('您输入的手机号码已被注册！');
                }
            } else { // 账号注册
                if (! $username) {
                    sh_site_notice_alert_back('用户名不能为空！');
                }
                if (! preg_match('/^[\w\@\.]+$/', $username)) {
                    // alert_back('用户账号含有不允许的特殊字符！');
                }
                // 检查用户名
                if ($this->model->checkUsername("username='$username' OR useremail='$username' OR usermobile='$username'")) {
                    sh_site_notice_alert_back('您输入的账号已被注册！');
                }
            }

            if (!$nickname) {
                sh_site_notice_alert_back('请输入公开展示的笔名！');
            }
            if (mb_strlen($nickname,'UTF-8')>25) {
                sh_site_notice_alert_back('笔名不能超过25个字符！');
            }
            if (preg_match('/^1[0-9]{10}$/',$nickname)) {
                sh_site_notice_alert_back('笔名不能使用手机号码，请填写公开展示的笔名！');
            }

            if ($password != $rpassword) {
                sh_site_notice_alert_back('确认密码不正确！');
            }

            if (! $password) {
                sh_site_notice_alert_back('密码不能为空！');
            } else {
                $password=md5(md5($password));
            }

            // 默认值设置
            $status=$this->config('register_verify') ? 0 : 1; // 默认不需要审核
            $score=$this->config('register_score') ?: 0;

            $x=$dsql->one("select gcode from ay_member_group where status=1 order by gcode asc limit 1",1);
            $gcode=$x['gcode'];

            if(!$headpic){
                $headpic='/uploads/empty/'.rand(1,100).'.gif';
            }

            // 构建数据
            $data=array(
                'ucode' => $ucode,
                'username' => $username,
                'useremail' => $useremail,
                'usermobile' => $usermobile,
                'nickname' => $nickname,
                'password' => $password,
                'headpic' => $headpic,
                'status' => $status,
                'gid' => $gcode,
                'wxid' => '',
                'qqid' => '',
                'wbid' => '',
                'activation' => 1,
                'score' => $score,
                'register_time' => get_datetime(),
                'login_count' => 0,
                'last_login_ip' => 0,
                'last_login_time' => 0
            );

            // 读取字段
            if (! ! $field=$this->model->getField()) {
                foreach ($field as $value) {
                    $field_data=post($value->name);
                    if (is_array($field_data)) { // 如果是多选等情况时转换
                        $field_data=implode(',', $field_data);
                    }
                    $field_data=preg_replace_r('pboot:if', '', $field_data);
                    if ($value->required && ! $field_data) {
                        sh_site_notice_alert_back($value->description . '不能为空！');
                    } else {
                        $data[$value->name]=$field_data;
                    }
                }
            }

            // 执行注册
            $createdMemberId = 0;
            if ($this->model->register($data, $createdMemberId)) {
                session('lastreg', time()); // 记录最后提交时间
                $x=strtotime('+100 year');
                $validdate=date('Y-m-d H:i:s',$x);
                $dsql->amd("update ay_member set validdate='$validdate' where ucode=$ucode limit 1");
                if ($createdMemberId > 0) {
                    try {
                        $result = $dsql->query(
                            'select id,ucode,status from ay_member where id=' . (int) $createdMemberId . ' limit 1',
                            'master',
                            null,
                            true
                        );
                        $registeredMember = array();
                        if ($result) {
                            try {
                                $row = $result->fetch_assoc();
                                if (is_array($row)) {
                                    $registeredMember = $row;
                                }
                            } finally {
                                $result->free();
                            }
                        }
                        $insertedId = (int) ($registeredMember['id'] ?? 0);
                        $insertedUcode = (int) ($registeredMember['ucode'] ?? 0);
                        $insertedStatus = $registeredMember['status'] ?? null;
                        if ($insertedId === $createdMemberId && $insertedUcode > 0 && is_numeric($insertedStatus)) {
                            sh_member_auth_audit_append(
                                'legacy_member_web',
                                'member.registered',
                                'success',
                                $insertedId,
                                $insertedUcode,
                                array('approval_pending' => (int) $insertedStatus === 0)
                            );
                        } else {
                            error_log('会员注册审计身份读取失败。');
                        }
                    } catch (\Throwable $exception) {
                        error_log('会员注册审计身份读取失败。');
                    }
                } else {
                    error_log('会员注册审计身份读取失败。');
                }
                if ($status) {
                    $x='注册成功！';
                    $url=sh_member_auth_login_url($returnUrl, $bookRef, $wap);
                    success($x,$url,3);
                } else {
                    $x='注册成功，请等待管理员审核！';
                    $url=sh_member_auth_login_url($returnUrl, $bookRef, $wap);
                    success($x,$url,3);
                }
            } else {
                $x='会员注册失败！';
                error($x,-1,3);
            }
        } else {
            $this->tpl(__FUNCTION__);
        }
    }

    // 个人中心（读者）
    public function index()
    {
        $uid=session('pboot_ucode');
        if (!$uid) {
            $this->readerLoginRequired();
        }
        $this->tpl(__FUNCTION__, is_mobile());
    }

    // 用户中心
    public function ucenter()
    {
        global $dsql,$authorWritingCalendar;
        $uid=author_object_id(session('pboot_ucode'));
        if(!$uid){
            $x='未登录！';
            $url=pbcode('member','login','','all');
            error($x,$url,3);
        }
        require_once ROOT_PATH . '/include/member/include/author-analytics.fun.php';
        $authorWritingCalendar=sh_author_writing_calendar($dsql,$uid,new \DateTimeImmutable('today',new \DateTimeZone('Asia/Shanghai')),$_GET['month'] ?? null);
        $this->tpl(__FUNCTION__);
    }

    // 作者等级
    public function author_level()
    {
        global $dsql,$author_level,$author_year_points;
        $uid=session('pboot_ucode');
        if (!$uid) {
            $x='未登录！';
            $url=pbcode('member','login','','all');
            error($x,$url,3);
        }
        $x=$dsql->one("select nickname,headpic,sign,author_title,author_honor from ay_member where ucode=$uid limit 1",1);
        $feeAvailable=author_fee_points_available();
        $feePoints=$feeAvailable ? author_fee_points_data($uid) : array('total'=>0,'year'=>0);
        $author_level=author_level_data($feePoints['total'],$x['sign'],$x['author_title'],$x['author_honor']);
        $author_level['available']=$feeAvailable;
        $author_year_points=$feeAvailable ? $feePoints['year'] : null;
        $this->tpl(__FUNCTION__);
    }

    // 用户修改
    public function umodify()
    {
        global $dsql;
        $uid=(int)session('pboot_ucode');
        $memberId=(int)session('pboot_uid');
        $primaryRow=static function (string $sql) use ($dsql): array {
            $result=$dsql->query($sql,'master',null,true);
            try {
                $row=$result->fetch_assoc();
                return is_array($row)?$row:array();
            } finally {
                $result->free();
            }
        };
        if (!$uid || !$memberId) {
            $this->readerLoginRequired();
        }
        header('Cache-Control: private, no-store');
        header('Vary: Cookie');
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0)>5*1024*1024+65536) {
                http_response_code(413);
                sh_site_notice_error('头像不能超过 5 MiB，请缩小图片后重试。',-1,3,pbcode('member','umodify'));
            }
            author_require_csrf();
            try {
                $member=$primaryRow("select autologin,useremail,usermobile from ay_member where id=$memberId and ucode=$uid limit 1");
            } catch (\Throwable $exception) {
                error_log('member security identity read failed: '.$exception->getMessage());
                http_response_code(503);
                sh_site_notice_error('账号资料暂时无法读取，请稍后再试。',-1,3,pbcode('member','umodify'));
                return;
            }
            if (!is_array($member)) {
                sh_site_notice_error('账号资料不存在，请重新登录。',pbcode('member','login'),3);
            }
            if (!empty($member['autologin'])) {
                sh_site_notice_error('游客禁止修改！',pbcode('member','ucenter'),3);
            }

            $intent=isset($_POST['intent'])&&is_string($_POST['intent'])?$_POST['intent']:'';
            if ($intent === 'profile') {
                $nicknameInput=$_POST['nickname']??'';
                if (!is_string($nicknameInput)) {
                    http_response_code(422);
                    sh_site_notice_error('公开昵称格式不正确，请刷新页面后重试。',-1,3,pbcode('member','umodify'));
                }
                $nickname=trim($nicknameInput);
                $nickname=$nickname===''?null:$nickname;
                $avatar=null;
                if (isset($_FILES) && array_key_exists('avatar',$_FILES)) {
                    if (!is_array($_FILES['avatar'])) {
                        http_response_code(422);
                        sh_site_notice_error('头像上传格式不正确，请刷新页面后重试。',-1,3,pbcode('member','umodify'));
                    }
                    $avatar=$_FILES['avatar'];
                }
                try {
                    sh_member_profile_update($memberId,$uid,$nickname,$avatar);
                } catch (\ShMemberProfileException $exception) {
                    $status=(int)$exception->getCode();
                    if ($status>=400 && $status<600) {
                        http_response_code($status);
                    }
                    sh_site_notice_error($exception->getMessage(),-1,3,pbcode('member','umodify'));
                } catch (\Throwable $exception) {
                    error_log('member profile web update failed: '.$exception->getMessage());
                    http_response_code(503);
                    sh_site_notice_error('个人资料暂时无法保存，请稍后再试。',-1,3,pbcode('member','umodify'));
                }
                sh_site_notice_success('公开资料已保存！',pbcode('member','umodify'),2);
            }

            if ($intent === 'security') {
                $useremailInput=$_POST['useremail']??'';
                $usermobileInput=$_POST['usermobile']??'';
                $passwordInput=$_POST['password']??'';
                $rpasswordInput=$_POST['rpassword']??'';
                if (!is_string($useremailInput) || !is_string($usermobileInput)
                    || !is_string($passwordInput) || !is_string($rpasswordInput)) {
                    http_response_code(422);
                    sh_site_notice_error('安全设置格式不正确，请刷新页面后重试。',-1,3,pbcode('member','umodify'));
                }
                $useremail=trim($useremailInput);
                $usermobile=trim($usermobileInput);
                $password=$passwordInput;
                $rpassword=$rpasswordInput;
                if ($useremail && (!preg_match('/^[\w]+@[\w\.]+\.[a-zA-Z]+$/',$useremail)
                    || filter_var($useremail,FILTER_VALIDATE_EMAIL)===false)) {
                    sh_site_notice_error('邮箱格式不正确，请输入正确的邮箱账号！',-1,3,pbcode('member','umodify'));
                }
                if ($usermobile && !preg_match('/^1[0-9]{10}$/',$usermobile)) {
                    sh_site_notice_error('手机格式不正确，请输入正确的手机号码！',-1,3,pbcode('member','umodify'));
                }
                if ($useremail) {
                    $sqlEmail=author_sql_text($useremail);
                }
                if ($usermobile) {
                    $sqlMobile=author_sql_text($usermobile);
                }
                try {
                    $emailDuplicate=$useremail
                        ? $primaryRow("select id from ay_member where (useremail=$sqlEmail OR username=$sqlEmail) AND id<>$memberId limit 1")
                        : array();
                    $mobileDuplicate=$usermobile
                        ? $primaryRow("select id from ay_member where (usermobile=$sqlMobile OR username=$sqlMobile) AND id<>$memberId limit 1")
                        : array();
                } catch (\Throwable $exception) {
                    error_log('member security uniqueness read failed: '.$exception->getMessage());
                    http_response_code(503);
                    sh_site_notice_error('安全设置暂时无法保存，请稍后再试。',-1,3,pbcode('member','umodify'));
                    return;
                }
                if ($emailDuplicate) {
                    sh_site_notice_error('您输入的邮箱已被注册！',-1,3,pbcode('member','umodify'));
                }
                if ($mobileDuplicate) {
                    sh_site_notice_error('您输入的手机号码已被注册！',-1,3,pbcode('member','umodify'));
                }
                if (($password!=='' || $rpassword!=='') && $password!==$rpassword) {
                    sh_site_notice_error('确认密码不正确！',-1,3,pbcode('member','umodify'));
                }
                $set=array(
                    'useremail='.author_sql_text($useremail),
                    'usermobile='.author_sql_text($usermobile),
                );
                if ($password!=='') {
                    $set[]='password='.author_sql_text(md5(md5($password)));
                }
                if (!$dsql->amd('update ay_member set '.implode(',',$set)." where id=$memberId and ucode=$uid limit 1")) {
                    sh_site_notice_error('安全设置保存失败，请稍后再试。',-1,3,pbcode('member','umodify'));
                }
                $auditChangedFields=array();
                $auditBefore=array();
                $auditAfter=array();
                if ((string)($member['useremail']??'')!==$useremail) {
                    $auditChangedFields[]='useremail';
                    $auditBefore['useremail_configured']=(string)($member['useremail']??'')!=='';
                    $auditAfter['useremail_configured']=$useremail!=='';
                }
                if ((string)($member['usermobile']??'')!==$usermobile) {
                    $auditChangedFields[]='usermobile';
                    $auditBefore['usermobile_configured']=(string)($member['usermobile']??'')!=='';
                    $auditAfter['usermobile_configured']=$usermobile!=='';
                }
                if ($password!=='') {
                    $auditChangedFields[]='password';
                    $auditBefore['password_changed']=false;
                    $auditAfter['password_changed']=true;
                }
                if ($auditChangedFields) {
                    sh_member_profile_audit_append(
                        $memberId,
                        $uid,
                        'legacy_member_web',
                        'member.security.update',
                        $auditBefore,
                        $auditAfter,
                        $auditChangedFields,
                    );
                }
                sh_site_notice_success('安全设置已保存！',pbcode('member','umodify'),2);
            }

            sh_site_notice_error('提交类型无效，请刷新页面后重试。',-1,3,pbcode('member','umodify'));
        }

        global $username,$nickname,$useremail,$headpic,$usermobile,$profileNicknameAvailable;
        try {
            $profile=sh_member_profile_get($memberId,$uid);
        } catch (\ShMemberProfileException $exception) {
            $status=(int)$exception->getCode();
            if ($status>=400 && $status<600) {
                http_response_code($status);
            }
            sh_site_notice_error($exception->getMessage(),pbcode('member','ucenter'),3);
        }
        try {
            $x=$primaryRow("select username,useremail,usermobile from ay_member where id=$memberId and ucode=$uid limit 1");
        } catch (\Throwable $exception) {
            error_log('member security form read failed: '.$exception->getMessage());
            http_response_code(503);
            sh_site_notice_error('账号资料暂时无法读取，请稍后再试。',pbcode('member','ucenter'),3);
            return;
        }
        if (!is_array($x)) {
            sh_site_notice_error('账号资料不存在，请重新登录。',pbcode('member','login'),3);
        }
        $username=(string)$x['username'];
        $useremail=(string)$x['useremail'];
        $usermobile=(string)$x['usermobile'];
        $nickname=(string)$profile['nickname'];
        $profileNicknameAvailable=$nickname!=='';
        $headpic=$profile['headpic']!==''?ico($profile['headpic']):ico();
        $this->tpl(__FUNCTION__);
    }

    // 退出登录
    public function logout()
    {
        $memberId = (int) session('pboot_uid');
        $ucode = (int) session('pboot_ucode');
        $this->clearMemberSession();
        if ($memberId > 0 && $ucode > 0) {
            sh_member_auth_audit_append(
                'legacy_member_web',
                'auth.logout.succeeded',
                'success',
                $memberId,
                $ucode
            );
        }
        $x='安全退出！';
        $log_url=$_SERVER['HTTP_REFERER'];
        if(strstr($log_url,'member')){
            $log_url=pbcode('member','ucenter','','all');
        }
        success($x,$log_url,3);
    }

    // 文件上传方法(Ajax)
    public function upload()
    {
        // 必须登录
        if(!session('pboot_ucode')){
            json(0, '请先登录！');
        }

        $ext=$this->config('home_upload_ext') ?: "jpg,jpeg,png,gif,xls,xlsx,doc,docx,ppt,pptx,rar,zip,pdf,txt";
        $upload=upload('upload', $ext);
        if (is_array($upload)) {
            json(1, $upload);
        } else {
            json(0, $upload);
        }
    }

    // 发送邮件
    public function sendEmail()
    {
        if ($this->config('register_check_code') != 2) {
            json(0, '发送失败，后台配置非邮箱验证码模式！');
        }

        if (time() - session('lastsend') < 10) {
            json(0, '您提交太频繁了，请稍后再试！');
        }

        if (! session('sendemail')) {
            json(0, '非法提交发送邮件！');
        }

        // 发送邮箱参数
        if (! ! $to=post('to')) {
            if (! preg_match('/^[\w]+@[\w]+\.[a-zA-Z]+$/', $to)) {
                json(0, '邮箱格式不正确，请输入正确的邮箱账号！');
            }
        } else {
            json(0, '发送失败，缺少发送对象参数to！');
        }

        // 检查邮箱注册
        if ($this->model->checkUsername("useremail='$to' OR username='$to'")) {
            alert_back('您输入的邮箱已被注册！');
        }

        $rs=false;
        if ($to) {
            session('lastsend', time()); // 记录最后提交时间
            $mail_subject="【PbootCMS】您有新的验证码信息，请注意查收！";
            $code=create_code(4);
            session('checkcode', strtolower($code));
            $mail_body="您的验证码为：" . $code;
            $mail_body .= '<br>来自网站 ' . get_http_url() . ' （' . date('Y-m-d H:i:s') . '）';
            $rs=sendmail($this->config(), $to, $mail_subject, $mail_body);
        }
        if ($rs === true) {
            json(1, '发送成功！');
        } else {
            json(0, '发送失败，' . $rs);
        }
    }

    // 检查用户是否注册
    public function isRegister()
    {
        // 接受用户名、邮箱、手机三种方式
        $info='';
        if (! $username=post('username')) {
            $err='账号不能为空！';
        }

        // 注册类型判断
        if ($this->config('register_type')==2) { // 邮箱注册
            if (! preg_match('/^[\w]+@[\w\.]+\.[a-zA-Z]+$/', $username)) {
                $err='账号格式不正确，请输入正确的邮箱账号！';
            }
            if ($this->model->checkUsername("useremail='$username' OR username='$username'")) {
                $err='您输入的邮箱已被注册！';
            } else {
                $suc='您输入的邮箱可以使用！';
            }
        } elseif ($this->config('register_type')==3) { // 手机注册
            if (! preg_match('/^1[0-9]{10}$/', $username)) {
                $err='账号格式不正确，请输入正确的手机号码！';
            }
            if ($this->model->checkUsername("usermobile='$username' OR username='$username'")) {
                $err='您输入的手机号码已被注册！';
            } else {
                $suc='您输入的手机号码可以使用！';
            }
        } else { // 账号注册
            if (! preg_match('/^[\w\@\.]+$/', $username)) {
                $err='用户账号含有不允许的特殊字符！';
            }
            // 检查用户名
            if ($this->model->checkUsername("username='$username' OR useremail='$username' OR usermobile='$username'")) {
                $err='您输入的账号已被注册！';
            } else {
                $suc='您输入的账号可以使用！';
            }
        }

        if ($err) {
            json(1, $err);
        } else {
            json(0, $suc);
        }
    }

    public function _empty()
    {
        _404('您访问的地址不存在，请核对再试！');
    }

    public function look()
    {
        $this->tpl(__FUNCTION__);
    }

    public function good()
    {
        $uid=session('pboot_ucode');
        if (!$uid) {
            $this->readerLoginRequired();
        }
        $this->tpl(__FUNCTION__);
    }

    public function bad()
    {
        $uid=session('pboot_ucode');
        if (!$uid) {
            $this->readerLoginRequired();
        }
        $this->tpl(__FUNCTION__);
    }

    public function fav()
    {
        $uid=session('pboot_ucode');
        if (!$uid) {
            $this->readerLoginRequired();
        }
        $this->tpl(__FUNCTION__);
    }

    public function yc()
    {
        global $QUERY_STRING_ARR;
        global $dsql,$sqqy,$sign;
        $uid=session('pboot_ucode');
        if (!$uid) {
            $x='未登录！';
            $url=pbcode('member','login','','all');
            error($x,$url,3);
        }
        $sign=$QUERY_STRING_ARR[1];
        yc_fun();
        $this->tpl(__FUNCTION__);
    }

    public function yc_add()
    {
        global $dsql,$page,$id,$article,$scode,$title,$content,$author_say,$draftId,$draftRevision,$chapterDraftTitle,
            $draftSavedAt,$draftPickerRows,$draftCreateKey,$draftPlainText,$newBookCharacters;
        $uid=author_object_id(session('pboot_ucode'));
        if (!$uid) {
            $x='未登录！';
            $url=pbcode('member','login','','all');
            sh_site_notice_login_required($x,$url,3);
        }
        $isPost=($_SERVER['REQUEST_METHOD'] ?? '')==='POST';
        if($isPost){
            $limit=trim((string)ini_get('post_max_size'));
            if(!$_POST && preg_match('/\A(\d+)([KMG]?)\z/i',$limit,$size)){
                $units=array(''=>1,'K'=>1024,'M'=>1048576,'G'=>1073741824);
                $maxBytes=(int)$size[1]*$units[strtoupper($size[2])];
                if($maxBytes>0 && (int)($_SERVER['CONTENT_LENGTH'] ?? 0)>$maxBytes){
                    sh_site_notice_error('提交的内容和图片总大小超过站点限制，请缩小封面或角色头像后重试。',-1,3);
                }
            }
            author_require_csrf();
            $x=$dsql->one("select autologin from ay_member where ucode=$uid limit 1",1);
            if(!empty($x['autologin'])){
                $x='游客禁止发布！';
                $url=pbcode('member','ucenter');
                error($x,$url,3);
            }
            $dsql->query('START TRANSACTION');
        }
        $newBookCharacters=false;
        if(!$page && ycvar('ycbook')){
            require_once ROOT_PATH.'/include/book-characters.fun.php';
            $newBookCharacters=sh_book_characters_ready($dsql);
        }
        $book=null;
        if($page!==''){
            $book=author_require_book($uid,$page,$isPost);
        }
        if($isPost){
            yc_add_fun($uid,$book);
        }
        $x=$dsql->one("select count(*) from ay_content where uid=$uid and status in (0,2)",1);
        $count=(int)($x['count(*)'] ?? 0);
        if(!$book && $count>=5){
            error('您有'.$count.'部作品待审或待处理<br>审核或处理后方可发布新作品<br>',pbcode('member','yc'),5);
        }
        $id=$article=(int)($book['id'] ?? 0);
        $scode=$book['scode'] ?? null;
        $title=$book['title'] ?? '';
        $routeSegment=$GLOBALS['QUERY_STRING_ARR'][2] ?? '';
        $routeDraft=author_object_id($routeSegment);
        $draftId=0;
        $draftRevision=0;
        $draftSavedAt='';
        $draftPickerRows=array();
        $draftCreateKey='';
        $draftPlainText='';
        $chapterDraftTitle='';
        $content='';
        $author_say='';
        if($routeSegment!==''){
            $draft=author_draft_find($uid,$routeDraft);
            if(!$article || !$draft || (int)$draft['book_id']!==$id || (int)$draft['xid']!==0){
                http_response_code(404);
                error('草稿不存在或无权访问！',pbcode('member','drafts'),3);
            }
            $draftId=(int)$draft['id'];
            $draftRevision=(int)($draft['revision'] ?? 0);
            $chapterDraftTitle=$draft['title'];
            $bodyFormat=(int)($draft['body_format'] ?? 0);
            $content=author_draft_editor_content($draft['content'],$bodyFormat);
            $draftPlainText=author_draft_plain_text($draft['content'],$bodyFormat);
            $author_say=$draft['author_say'];
            $draftSavedAt=$draft['updated_at'];
        }elseif($article && ($_SERVER['REQUEST_METHOD'] ?? 'GET')==='GET' && author_draft_picker_ready()){
            $draftCreateKey=bin2hex(random_bytes(16));
            $draftPickerRows=author_draft_picker_rows($uid,$id);
        }
        $this->tpl(__FUNCTION__);
    }

    public function draft_save()
    {
        global $dsql;
        $uid=author_object_id(session('pboot_ucode'));
        if(!$uid){ http_response_code(401); json(1,'请先登录'); }
        author_require_csrf();
        $bookId=author_object_id($_POST['book_id'] ?? null);
        $xid=author_object_id($_POST['xid'] ?? null);
        $book=author_require_book($uid,$bookId);
        if($xid) author_require_chapter($uid,$bookId,$xid);
        $draftXid=author_object_id($_POST['draft_xid'] ?? null);
        if($draftXid && (!$xid || $draftXid!==$xid)){ http_response_code(400); json(0,'草稿章节状态不匹配'); }
        $rawId=$_POST['draft_id'] ?? '';
        $draftId=author_object_id($rawId);
        if(!in_array($rawId,array('',0,'0'),true) && !$draftId){ http_response_code(400); json(0,'草稿编号无效'); }
        $createKey=$_POST['draft_create_key'] ?? '';
        if($createKey!=='' && !author_draft_create_key_valid($createKey)){ http_response_code(400); json(0,'草稿创建标识无效'); }
        $expectedRevision=null;
        $rawRevision=$_POST['draft_revision'] ?? null;
        if($rawRevision!==null && $rawRevision!==''){
            if((!is_string($rawRevision) && !is_int($rawRevision)) || !preg_match('/\A(?:0|[1-9][0-9]*)\z/D',(string)$rawRevision) || strlen((string)$rawRevision)>18){
                http_response_code(400); json(0,'草稿版本号无效');
            }
            $expectedRevision=(int)$rawRevision;
        }
        if(($draftId || $createKey!=='') && $expectedRevision===null){
            http_response_code(409);
            json(0,'草稿页面版本已过期，请刷新后继续写作');
        }
        $draftBefore=null;
        $draftBeforeKnown=false;
        try{
            if($draftId){
                $draftBefore=author_draft_find($uid,$draftId);
            }elseif($createKey!==''){
                $draftRow=$dsql->one("select id from ay_author_chapter_draft where uid=$uid and book_id=$bookId and create_key=".author_sql_text($createKey)." limit 1",1);
                if($draftRow) $draftBefore=author_draft_find($uid,(int)$draftRow['id']);
            }else{
                $draftRow=$dsql->one("select id from ay_author_draft where uid=$uid and book_id=$bookId and xid=$draftXid limit 1",1);
                if($draftRow) $draftBefore=author_draft_find($uid,(int)$draftRow['id']);
            }
            $draftBeforeKnown=true;
        }catch(\Throwable $exception){
            error_log('作者草稿保存前审计快照读取失败：'.$exception->getMessage());
        }
        $saved=author_draft_save($uid,$bookId,$draftXid,author_post_text('title'),author_post_text('content'),author_post_text('author_say'),$draftId,$createKey,$expectedRevision);
        if(!$saved){
            http_response_code($expectedRevision!==null && ($draftId || $createKey!=='')?409:400);
            json(0,$expectedRevision!==null && ($draftId || $createKey!=='')?'草稿已在其他设备更新，请重新打开后继续写作':($draftId?'草稿保存失败，请确认草稿仍存在并检查标题和正文':'草稿保存失败，请检查标题和正文'));
        }
        $savedDraft=author_draft_find($uid,$saved);
        if($savedDraft){
            sh_author_audit_append(array(
                'action'=>$draftBeforeKnown?($draftBefore?'author.draft.update':'author.draft.create'):'author.draft.save',
                'object_type'=>'draft','object_id'=>(string)$saved,
                'object_label'=>(string)($savedDraft['title'] ?? ''),'book_id'=>(string)$bookId,'book_label'=>(string)($book['title'] ?? ''),
                'description'=>$draftBeforeKnown?($draftBefore?'作者保存写作草稿。':'作者创建写作草稿。'):'作者保存写作草稿。',
                'before'=>author_draft_audit_summary($draftBefore),'after'=>author_draft_audit_summary($savedDraft)
            ));
        }else{
            error_log('作者草稿保存成功性审计核验失败：保存后未能读取草稿记录。');
        }
        json(1,array('message'=>'草稿已保存','saved_at'=>get_datetime(),'id'=>$saved,'revision'=>(int)($savedDraft['revision'] ?? 0)));
    }

    public function drafts()
    {
        global $draftRows,$draftPickerReady;
        $uid=author_object_id(session('pboot_ucode'));
        if(!$uid){ error('未登录！',pbcode('member','login','','all'),3); }
        $draftPickerReady=author_draft_picker_ready();
        $draftRows=author_draft_rows($uid);
        $this->tpl(__FUNCTION__);
    }

    public function draft_reminder()
    {
        $uid=author_object_id(session('pboot_ucode'));
        if(!$uid){ http_response_code(401); error('请先登录！',pbcode('member','login'),3); }
        author_require_csrf();
        $bookId=author_object_id($_POST['book_id'] ?? null);
        $draftId=author_object_id($_POST['draft_id'] ?? null);
        $muted=author_post_text('muted');
        if(!$draftId || !in_array($muted,array('0','1'),true)){
            http_response_code(400);
            sh_site_notice_error('草稿提醒参数有误。',pbcode('member','drafts'),3);
        }
        author_require_book($uid,$bookId);
        $draftBefore=null;
        try{
            $draftBefore=author_draft_find($uid,$draftId);
        }catch(\Throwable $exception){
            error_log('作者草稿提醒审计快照读取失败：'.$exception->getMessage());
        }
        if(!author_draft_set_muted($uid,$bookId,$draftId,$muted==='1')){
            http_response_code(404);
            sh_site_notice_error('草稿不存在或无法更新提醒。',pbcode('member','drafts'),3);
        }
        $draftAfter=null;
        try{
            $draftAfter=author_draft_find($uid,$draftId);
        }catch(\Throwable $exception){
            error_log('作者草稿提醒审计快照读取失败：'.$exception->getMessage());
        }
        sh_author_audit_append(array(
            'action'=>'author.draft.reminder','object_type'=>'draft','object_id'=>(string)$draftId,
            'object_label'=>(string)($draftAfter['title'] ?? ''),'book_id'=>(string)$bookId,
            'description'=>'作者更新草稿提醒设置。',
            'before'=>is_array($draftBefore)?array('id'=>$draftId,'picker_muted'=>(int)($draftBefore['picker_muted'] ?? 0)):null,
            'after'=>array('id'=>$draftId,'picker_muted'=>$muted==='1'?1:0)
        ));
        if(is_ajax()) json(1,array('muted'=>$muted==='1'));
        sh_site_notice_success($muted==='1'?'已关闭草稿提醒':'已恢复草稿提醒',pbcode('member','drafts'),1);
    }

    public function draft_delete()
    {
        $uid=author_object_id(session('pboot_ucode'));
        if(!$uid){ http_response_code(401); error('请先登录！',pbcode('member','login'),3); }
        author_require_csrf();
        $draftId=author_object_id($_POST['draft_id'] ?? null);
        if(!$draftId || !author_draft_delete($uid,$draftId)){
            http_response_code(404);
            sh_site_notice_error('草稿不存在或删除失败！',pbcode('member','drafts'),3);
        }
        sh_site_notice_success('草稿已删除',pbcode('member','drafts'),2);
    }

    public function yc_edit()
    {
        global $dsql,$QUERY_STRING_ARR,$page,$id,$title,$scode,$content,$subtitle,$ico,$xid,$xtitle,$tags,$author_say,$bookCharacterEditor,$chapter_status,$scheduled_at,$schedule_editable,$editingNovelDescription;
        $uid=author_object_id(session('pboot_ucode'));
        if (!$uid) {
            $x='未登录！';
            $url=pbcode('member','login','','all');
            sh_site_notice_login_required($x,$url,3);
        }
        $bookId=author_object_id($page);
        $isPost=($_SERVER['REQUEST_METHOD'] ?? '')==='POST';
        if($isPost){
            author_require_csrf();
            if(!$bookId || author_object_id($_POST['ycid'] ?? null)!==$bookId){
                http_response_code(400);
                sh_site_notice_error('数据有误！',-1,3);
            }
            $dsql->query('START TRANSACTION');
        }
        $book=author_require_book($uid,$bookId,$isPost);
        $routeXid=$QUERY_STRING_ARR[2] ?? '';
        $chapter=$routeXid!==''?author_require_chapter($uid,$bookId,$routeXid,$isPost):null;
        require_once ROOT_PATH.'/include/chapter-publish.fun.php';
        if($isPost){
            yc_edit_fun($uid,$book,$chapter);
        }
        $id=$bookId;
        $title=$book['title'];
        $scode=$book['scode'];
        $subtitle=$book['subtitle'];
        // 作者编辑页需要看到自己刚上传的封面，即使作品仍处于待审状态。
        $ico=$book['ico'] ?? '';
        $tags=$book['tags'] ?? '';
        $xid=(int)($chapter['xid'] ?? 0);
        $chapter_status=(int)($chapter['status'] ?? 0);
        $scheduled_at=(string)($chapter['scheduled_at'] ?? '');
        $schedule_editable=$chapter && sh_chapter_appointment_editable($chapter_status,$scheduled_at);
        $xtitle=$chapter['xtitle'] ?? '';
        $editingNovelDescription=!$chapter && (int)$book['mcode']===18;
        $content=$chapter?($chapter['content'] ?? ''):($editingNovelDescription?$book['description']:$book['content']);
        $author_say=$chapter['author_say'] ?? '';
        $bookCharacterEditor=null;
        if(!$chapter && (int)$book['mcode']===18){
            require_once ROOT_PATH.'/include/book-characters.fun.php';
            if(sh_book_characters_ready($dsql)){
                $bookCharacterEditor=sh_book_characters_editor($dsql,$bookId);
            }
        }
        $this->tpl(__FUNCTION__);
    }

    public function yc_characters()
    {
        global $dsql,$page;
        $uid=author_object_id(session('pboot_ucode'));
        if(!$uid){ error('请先登录！',pbcode('member','login','','all'),3); }
        if(($_SERVER['REQUEST_METHOD'] ?? '')!=='POST'){
            http_response_code(405);
            header('Allow: POST');
            error('请通过作品信息页保存角色卡。',pbcode('member','yc'),3);
        }
        if(!$_POST && !empty($_SERVER['CONTENT_LENGTH'])){
            http_response_code(413);
            sh_site_notice_error('提交内容过大，请缩小头像或分批保存。',-1,3);
        }
        author_require_csrf();
        $book=author_require_book($uid,$page);
        $bookId=(int)$book['id'];
        $back=author_book_url('yc_edit',$bookId).'#book-characters';
        if((int)$book['mcode']!==18){
            http_response_code(400);
            sh_site_notice_error('只有小说作品可以设置角色卡。',$back,3);
        }
        require_once ROOT_PATH.'/include/book-characters.fun.php';
        if(!sh_book_characters_ready($dsql)){
            http_response_code(503);
            sh_site_notice_error('角色卡暂不可用，请稍后重试。',$back,3);
        }
        $dsql->query('START TRANSACTION');
        $charactersBefore=null;
        try{
            $charactersBefore=sh_book_characters_editor($dsql,$bookId);
        }catch(\Throwable $exception){
            error_log('作者角色卡保存前审计快照读取失败：'.$exception->getMessage());
        }
        try {
            sh_book_characters_save($dsql,$bookId,$uid,$_POST,$_FILES['character_avatar'] ?? array());
        } catch (\ShBookCharacterEditException $exception) {
            $dsql->query('ROLLBACK');
            sh_site_notice_error($exception->getMessage(),$back,3);
        } catch (\Throwable $exception) {
            $dsql->query('ROLLBACK');
            sh_site_notice_error('角色卡保存失败，请稍后重试。',$back,3);
        }
        $charactersAfter=null;
        try{
            $charactersAfter=sh_book_characters_editor($dsql,$bookId);
        }catch(\Throwable $exception){
            error_log('作者角色卡保存后审计快照读取失败：'.$exception->getMessage());
        }
        if(is_array($charactersAfter)){
            sh_author_audit_append(array(
                'action'=>'author.character_cards.save','object_type'=>'character_cards','object_id'=>(string)$bookId,
                'object_label'=>(string)($book['title'] ?? ''),'book_id'=>(string)$bookId,'book_label'=>(string)($book['title'] ?? ''),
                'description'=>'作者保存作品角色卡。','before'=>is_array($charactersBefore)?$charactersBefore['cards']:null,'after'=>$charactersAfter['cards'],
                'detail'=>array('revision_before'=>(int)($charactersBefore['revision'] ?? 0),'revision_after'=>(int)$charactersAfter['revision'])
            ));
            if(is_array($charactersBefore)){
                $remainingNames=array();
                foreach($charactersAfter['cards'] as $card){
                    $name=(string)($card['name'] ?? '');
                    if($name!=='') $remainingNames[$name]=($remainingNames[$name] ?? 0)+1;
                }
                foreach($charactersBefore['cards'] as $card){
                    $name=(string)($card['name'] ?? '');
                    if($name!=='' && !empty($remainingNames[$name])){
                        $remainingNames[$name]--;
                        continue;
                    }
                    sh_author_audit_append(array(
                        'action'=>'author.character_card.delete','object_type'=>'character_card',
                        'object_id'=>$bookId.':'.substr(hash('sha256',$name),0,24),'object_label'=>$name,
                        'book_id'=>(string)$bookId,'book_label'=>(string)($book['title'] ?? ''),
                        'description'=>'作者从角色卡列表删除角色。','before'=>$card,'after'=>null
                    ));
                }
            }
        }
        sh_site_notice_success('角色卡已保存。',$back,1);
    }

    public function yc_chapter()
    {
        global $page,$authorBook;
        $uid=session('pboot_ucode');
        if (!$uid) {
            $x='未登录！';
            $url=pbcode('member','login','','all');
            error($x,$url,3);
        }
        $authorBook=author_require_book($uid,$page);
        $page=(int)$authorBook['id'];
        $this->tpl(__FUNCTION__);
    }

    public function yc_del()
    {
        global $dsql,$page;
        $uid=author_object_id(session('pboot_ucode'));
        if (!$uid) {
            $x='未登录！';
            $url=pbcode('member','login','','all');
            error($x,$url,3);
        }
        if(($_SERVER['REQUEST_METHOD'] ?? '')!=='POST'){
            http_response_code(405);
            header('Allow: POST');
            error('删除操作必须通过有效表单提交！',-1,3);
        }
        author_require_csrf();
        $xidRaw=$_POST['xid'] ?? '';
        $xids=is_string($xidRaw)?array_map('author_object_id',explode(',',$xidRaw)):array();
        if(!$xids || in_array(0,$xids,true)){
            http_response_code(400);
            sh_site_notice_error('数据有误！',-1,3);
        }
        $xids=array_unique($xids);
        $xidSql=implode(',',$xids);
        $dsql->query('START TRANSACTION');
        $book=author_require_book($uid,$page,true);
        $bookId=(int)$book['id'];
		$chapters=$dsql->query("select a.xid,a.xtitle,a.status,a.author_say,length(a.content) as content_bytes,sha2(a.content,256) as content_sha256 from ay_article a inner join ay_content c on c.id=a.id where a.id=$bookId and a.xid in ($xidSql) and c.uid=$uid for update");
        if((int)$chapters->num_rows!==count($xids)){
            $dsql->query('ROLLBACK');
            http_response_code(404);
            error('章节不存在或无权访问！',author_book_url('yc_chapter',$bookId),3);
        }
        $chapterSnapshots=array();
        while($chapter=$chapters->fetch_assoc()){
			$chapterSnapshots[]=array('xid'=>(int)$chapter['xid'],'title'=>(string)$chapter['xtitle'],
				'status'=>(int)($chapter['status'] ?? 0),'author_say'=>(string)($chapter['author_say'] ?? ''),
				'content_bytes'=>(int)($chapter['content_bytes'] ?? 0),'content_sha256'=>(string)($chapter['content_sha256'] ?? ''));
        }
        $chapters->free();
        $deleted=$dsql->amd("delete a from ay_article a inner join ay_content c on c.id=a.id where a.id=$bookId and a.xid in ($xidSql) and c.uid=$uid");
        if($deleted!==count($xids)){
            $dsql->query('ROLLBACK');
            sh_site_notice_error('删除失败！',author_book_url('yc_chapter',$bookId),3);
        }
        $bookWords=author_locked_book_word_count($uid,$bookId,(int)($book['subscode'] ?? 0));
        $dsql->amd("update ay_content set subscode=$bookWords where id=$bookId and uid=$uid limit 1");
        $dsql->query('COMMIT');
        foreach($chapterSnapshots as $snapshot){
            sh_author_audit_append(array(
                'action'=>'author.chapter.delete','object_type'=>'chapter','object_id'=>(string)$snapshot['xid'],
                'object_label'=>$snapshot['title'],'book_id'=>(string)$bookId,'book_label'=>(string)$book['title'],
                'description'=>'作者删除章节。','before'=>$snapshot,'after'=>null
            ));
        }
        sh_site_notice_success('删除成功！',author_book_url('yc_chapter',$bookId),3);
    }

    public function vip()
    {
        global $QUERY_STRING_ARR,$pay_ready;
        global $dsql,$score,$scoreall,$pay_,$js;
        $uid=session('pboot_ucode');
        if (!$uid) {
            $this->readerLoginRequired();
        }
        if(!strstr($pay_ready,'6'.''.''.''.''.'9'.'7c'.'ode'.'.'.'co'.'m')){
            $x='暂未'.''.'开'.'启'.'VI'.'P等'.'级和'.'充'.'值'.'提'.'现'.'功能'."<br".">";
            $url=pbcode('member','ucenter','','all');
            error($x,$url,3);
        }
        $pay_=$QUERY_STRING_ARR[1];
        if($pay_==='jb2jf'){
            success('金币兑换积分功能已关闭。',pbcode('member','ucenter','','all'),3);
        }
        vip_fun();
        $this->tpl(__FUNCTION__);
    }

    public function money()
    {
        global $QUERY_STRING_ARR,$pay_ready;
        global $dsql,$pay_,$idx,$jb,$jball,$tx,$js,$rmb2jinbi,$tx2rmb,$tx2sxf;
        $uid=session('pboot_ucode');
        if (!$uid) {
            $this->readerLoginRequired();
        }
        $x=explode('__',$pay_ready);
        $x=$x[1];
        $x1=md5($x);
        $x='697code.com';
        $x2=md5($x);
        if($x1!=$x2){
            $x='暂'.'未'.''.'开'.'启'.'VI'.'P等'.'级和'.'充'.'值提'.'现'.'功能'."<br>";
            $url=pbcode('member','ucenter','','all');
            error($x,$url,3);
        }
        $pay_=$QUERY_STRING_ARR[1];
        $idx=$QUERY_STRING_ARR[2];
        money_fun();
        $this->tpl(__FUNCTION__);
    }

    public function pay()
    {
        global $QUERY_STRING_ARR,$pay_ready;
        global $dsql,$HTTP_HOST,$pay_,$ding_,$id,$js,$pay_appid,$pay_appsecret,$pay_fn,$pay_xxx,$dingyue,$dy,$rmb2jinbi;
        $uid=session('pboot_ucode');
        $gcode=session('pboot_gcode');
        if (!$uid) {
            $this->readerLoginRequired();
        }
        if(!strstr($pay_ready,'6'.''.''.''.'9'.'7c'.'od'.'e'.'.'.'co'.'m')){
            $x='暂未'.''.'开'.'启'.'VI'.'P等级和'.'充'.'值'.'提'.'现'.'功能'."<br".">";
            $url=pbcode('member','ucenter','','all');
            error($x,$url,3);
        }
        $pay_=$QUERY_STRING_ARR[1];
        $ding_=$QUERY_STRING_ARR[2];
        pay_fun();
        $this->tpl(__FUNCTION__);
    }

    public function notify()
    {
        require ROOT_PATH . '/pay/epay/notify.php';
        exit;
    }

    public function query()
    {
        header('Content-Type: application/json; charset=utf-8');
        if (session('pboot_ucode') && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $ding = $_POST['ding'] ?? '';
            require ROOT_PATH . '/pay/epay/query.php';
        } else {
            echo '0';
        }
        exit;
    }

    public function cmt()
    {
        $uid=session('pboot_ucode');
        if (!$uid) {
            $this->readerLoginRequired();
        }
        $this->tpl(__FUNCTION__);
    }

    public function re()
    {
        $uid=session('pboot_ucode');
        if (!$uid) {
            $this->readerLoginRequired();
        }
        $this->tpl(__FUNCTION__);
    }

    public function service()
    {
        $this->tpl(__FUNCTION__);
    }

    public function tg()
    {
        global $dsql,$authorInbox;
        header('Cache-Control: private, no-store');
        $uid=author_object_id(session('pboot_ucode'));
        $id=author_object_id(session('pboot_uid'));
        if (!$uid || !$id || !$dsql->one("SELECT id FROM ay_member WHERE id=$id AND ucode=$uid AND status=1 LIMIT 1",1)) {
            $this->readerLoginRequired();
            return;
        }
        require_once ROOT_PATH . '/include/member/include/author-inbox.fun.php';
        $authorInbox=sh_inbox_page($dsql,$uid);
        $this->tpl(__FUNCTION__);
    }

    public function yc_comments()
    {
        global $dsql,$page,$authorBook,$authorComments;
        $uid=author_object_id(session('pboot_ucode'));
        if (!$uid) {
            error('未登录！',pbcode('member','login','','all'),3);
        }
        $authorBook=author_require_book($uid,$page);
        $page=(int)$authorBook['id'];
        require_once ROOT_PATH . '/include/member/include/author-comments.fun.php';
        $authorComments=author_comments_page($dsql,$uid,$page);
        $this->tpl(__FUNCTION__);
    }

    public function yc_info()
    {
        global $dsql,$pay_ready,$free_chapter,$title,$score,$num_com,$num_dy,$num_dy_first,$num_zs_month,$num_jd,$num_chapters,$content_update_time,$gf_total,$gf_month,$gf_last_month;
        global $page,$support_stats,$authorActivity;
        $uid=author_object_id(session('pboot_ucode'));
        if (!$uid) {
            $x='未登录！';
            $url=pbcode('member','login','','all');
            error($x,$url,3);
        }
        $book=author_require_book($uid,$page);
        $page=$id=(int)$book['id'];
        $title=$book['title'];
        $score=$book['score'];
        $content_update_time=$book['update_time'];
        require_once ROOT_PATH . '/include/reader-tip.fun.php';
        $support_stats=sh_reader_support_stats($dsql,$id);
        require_once ROOT_PATH . '/include/member/include/author-analytics.fun.php';
        $today=new \DateTimeImmutable('today',new \DateTimeZone('Asia/Shanghai'));
        $authorActivity=sh_author_activity_stats($dsql,$id,$today);
        $num_dy=$book['num_dy'];
        if($num_dy<0){
            $num_dy=0;
        }
        $num_dy_first=$book['num_dy_first'];
        $num_zs_month=$book['num_zs_month'];
        if($num_zs_month){
            $x=explode(',',$num_zs_month);
            $n=$x[0];
            $t=$x[1] ?? '';
            $t_=date('Y-m');
            if($t==$t_){
                $num_zs_month=$n;
            }else{
                $num_zs_month=0;
                $oldTotal=author_sql_text($book['num_zs_month']);
                $dsql->amd("update ay_content set num_zs_month='' where id=$id and uid=$uid and num_zs_month=$oldTotal limit 1");
            }
        }else{
            $num_zs_month=0;
        }
        $x=$dsql->one("select count(*) from ay_article where status=1 and id=$id limit 1",1);
        $num=$x['count(*)'];
        $num_chapters=$num;
        $num_=$num-$free_chapter;
        if($num_>0){
            $x=$num_dy/$num_;
            $num_jd=round($x,3);
        }else{
            $num_jd=0;
        }
        $x=$dsql->one("select count(*) from ay_member_comment where status=1 and contentid=$id limit 1",1);
        $num_com=$x['count(*)'];
        $gf=author_gf_data($uid,$id);
        $gf_available=!empty($gf['available']);
        $gf_total=$gf['total'];
        $gf_month=$gf['this_month'];
        $gf_last_month=$gf['last_month'];
        $this->tpl(__FUNCTION__);
    }

    public function yc_gf()
    {
        global $page,$title,$list,$gf_data;
        $uid=session('pboot_ucode');
        if (!$uid) {
            $x='未登录！';
            $url=pbcode('member','login','','all');
            error($x,$url,3);
        }
        $book=author_require_book($uid,$page);
        $page=$id=(int)$book['id'];
        $title=$book['title'];
        $gf_data=author_gf_data($uid,$id);
        $list='';
        if(is_mobile()){
            foreach($gf_data['rows'] as $row){
                $list.='
                <li>
                    <div><span>月份</span><span>'.$row['yf'].'</span></div>
                    <div><span>名称</span><span>'.$row['book'].'</span></div>
                    <div><span>发放总金额</span><span>'.$row['je'].'</span></div>
                    <div><span>订阅收入</span><span>'.$row['dy'].'</span></div>
                    <div><span>渠道收入</span><span>'.$row['qd'].'</span></div>
                    <div><span>平台激励</span><span>'.$row['pt'].'</span></div>
                    <div><span>结算时间</span><span>'.$row['update_time'].'</span></div>
                </li>';
            }
        }
        $this->tpl(__FUNCTION__);
    }

    public function gf()
    {
        global $gf_data;
        $uid=session('pboot_ucode');
        if (!$uid) {
            $x='未登录！';
            $url=pbcode('member','login','','all');
            error($x,$url,3);
        }
        $gf_data=author_gf_data($uid);
        $this->tpl(__FUNCTION__);
    }

    // 申请签约
    public function sign()
    {
        global $sign_conditions;
        $uid=session('pboot_ucode');
        if (!$uid) {
            $x='未登录！';
            $url=pbcode('member','login','','all');
            error($x,$url,3);
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            author_require_csrf();
            $action = post('contract_action');
            $bookId = 0;
            $contractId = 0;
            $contractContext = array();
            if ($action === 'request') {
                if ((int) post('terms_agreed', 'int') !== 1) {
                    error('请先确认并同意作品非独家授权协议！', pbcode('member', 'sign'), 3);
                }
                $bookId = post('book_id', 'int');
                $result = book_contract_start($bookId, 'author', $uid);
            } elseif ($action === 'agree' || $action === 'reject') {
                if ($action === 'agree' && (int) post('terms_agreed', 'int') !== 1) {
                    error('请先确认并同意作品非独家授权协议！', pbcode('member', 'sign'), 3);
                }
                $contractId = post('contract_id', 'int');
                $contractContext = $this->bookContractRecord($contractId, (int) $uid, 'author');
                $bookId = (int) ($contractContext['book_id'] ?? 0);
                $result = $action === 'agree'
                    ? book_contract_agree($contractId, 'author', $uid)
                    : book_contract_reject($contractId, 'author', $uid);
            } else {
                $result = array('ok' => false, 'message' => '操作无效');
            }
            if (empty($result['ok'])) {
                error($result['message'] ?? '操作失败', pbcode('member', 'sign'), 3);
            }
            if ($action === 'request' || $action === 'agree' || $action === 'reject') {
                $signed = $action === 'agree' && !empty($result['signed']);
                $status = $action === 'request'
                    ? 'pending_editor'
                    : ($action === 'reject' ? (string) ($result['status'] ?? '') : ($signed ? 'signed' : 'pending_author'));
                $auditContractId = $action === 'request' ? (int) ($result['id'] ?? 0) : $contractId;
                if ($bookId > 0 && $auditContractId > 0) {
                    $eventAction = $action === 'request'
                        ? 'author.contract.requested'
                        : ($action === 'reject' ? 'author.contract.rejected' : 'author.contract.agreed');
                    $eventDescription = $action === 'request'
                        ? '作者提交作品签约申请。'
                        : ($action === 'reject' ? '作者拒绝作品签约申请。' : '作者确认作品签约申请。');
                    sh_author_audit_append(array(
                        'action' => $eventAction,
                        'object_type' => 'book_contract',
                        'object_id' => (string) $auditContractId,
                        'object_label' => '作品签约记录',
                        'book_id' => (string) $bookId,
                        'description' => $eventDescription,
                        'after' => array('status' => $status),
                        'detail' => array('signed' => $signed),
                    ));
                }
            }
            success(!empty($result['signed']) ? '双方已确认，合同已生成！' : '操作成功！', pbcode('member', 'sign'), 3);
        }
        $sign_conditions=author_sign_conditions($uid);
        $sign_conditions['books'] = book_contract_author_books((int) $uid);
        $sign_conditions['contracts'] = book_contract_record_list((int) $uid);
        $sign_conditions['pending'] = array();
        foreach ($sign_conditions['contracts'] as $contract) {
            if ((string) $contract['status'] === 'pending_author') {
                $sign_conditions['pending'][] = $contract;
            }
        }
        $selectedBookId = isset($_GET['book_id']) ? author_object_id($_GET['book_id']) : 0;
        $sign_conditions['selected_book'] = array();
        $sign_conditions['preview_html'] = '';
        $sign_conditions['csrf_token'] = author_csrf_token();
        if ($selectedBookId) {
            foreach ($sign_conditions['books'] as $book) {
                if ((int) $book['id'] === $selectedBookId) {
                    $sign_conditions['selected_book'] = $book;
                    $profile = book_contract_profile((int) $uid);
                    $date = date('Y-m-d');
                    $contractNo = $selectedBookId . '-' . date('Ymd');
                    $snapshot = book_contract_snapshot($book, $profile, $contractNo, $date);
                    $sign_conditions['preview_html'] = book_contract_preview_html($snapshot);
                    break;
                }
            }
        }
        $this->tpl(__FUNCTION__);
    }

    public function contracts()
    {
        global $author_contracts;
        $uid = session('pboot_ucode');
        if (!$uid) {
            error('未登录！', pbcode('member', 'login'), 3);
        }
        $author_contracts = book_contract_record_list((int) $uid, 500);
        $this->tpl(__FUNCTION__);
    }

    public function hetongqianshu()
    {
        if (!session('pboot_ucode')) {
            error('未登录！', pbcode('member', 'login'), 3);
        }
        location('?p=/member/contracts');
    }

    public function contract_file()
    {
        $uid = session('pboot_ucode');
        if (!$uid) {
            error('未登录！', pbcode('member', 'login'), 3);
        }
        $contractId = isset($_GET['contract_id']) ? author_object_id($_GET['contract_id']) : 0;
        $record = $contractId ? $this->bookContractRecord($contractId, (int) $uid, 'author') : array();
        if (!$record || !in_array((string) $record['status'], array('signed', 'cancelled'), true)) {
            http_response_code(404);
            exit('合同不存在或无权访问');
        }
        book_contract_stream_file((string) $record['contract_file']);
    }

    private function bookContractRecord($contractId, $actorUid, $side)
    {
        global $dsql;
        $contractId = (int) $contractId;
        $actorUid = (int) $actorUid;
        $side = $side === 'author' ? 'author_uid' : 'editor_ucode';
        return $dsql->one("select * from ay_book_contract where id=$contractId and $side=$actorUid limit 1", 1);
    }

    public function info()
    {
        global $dsql;
        $uid=author_object_id(session('pboot_ucode'));
        if (!$uid) {
            $x='未登录！';
            $url=pbcode('member','login','','all');
            error($x,$url,3);
        }
        header('Cache-Control: private, no-store');
        header('Vary: Cookie');

        if (($_SERVER['REQUEST_METHOD'] ?? '')==='POST' && session('pboot_uid')) {
            author_require_csrf();

            $x=$dsql->one("select id,autologin,author_bio,idcard,xingming,usermobile,yh_ka,yh_ming,yh_hang,qq,email,wximg from ay_member where ucode=$uid limit 1",1);
            if(!empty($x['autologin'])){
                $x='游客禁止修改！';
                $url=pbcode('member','ucenter');
                error($x,$url,3);
            }

            $xingming=post('xingming');
            $email=isset($_POST['email'])&&is_string($_POST['email'])?trim(strip_tags($_POST['email'])):'';
            $usermobile=post('usermobile');
            $yh_ka=post('yh_ka');
            $yh_ming=post('yh_ming');
            $yh_hang=post('yh_hang');
            $wximg=isset($_FILES['wximg'])&&is_array($_FILES['wximg'])?$_FILES['wximg']:null;
            $qq=post('qq');
            $author_bio=post('author_bio');
            $idcard=post('idcard');

            $wximgRemove=($_POST['wximg_remove'] ?? '')==='1';
            if(sh_upload_image_info($wximg)===false){
                sh_site_notice_alert_back('图片上传失败，请上传 JPG、PNG、GIF 或 WebP 图片后重试！');
            }

            $author_bio=trim(strip_tags($author_bio));
            $idcard=trim(strip_tags($idcard));
            $author_bio=str_replace(array("'",'"'),'',$author_bio);
            $idcard=str_replace(array("'",'"'),'',$idcard);
            if(!$email || mb_strlen($email,'UTF-8')>100 || !preg_match('/^[A-Z0-9.!#$%&*+\/=?^_`{|}~-]+@[A-Z0-9-]+(?:\.[A-Z0-9-]+)+$/i',$email) || filter_var($email,FILTER_VALIDATE_EMAIL)===false){
                sh_site_notice_alert_back('请输入有效的电子邮箱！');
            }
            if($idcard && !preg_match('/(^\d{15}$)|(^\d{17}[\dXx]$)/',$idcard)){
                sh_site_notice_alert_back('身份证号格式不正确！');
            }
            if(mb_strlen($author_bio,'UTF-8')>500){
                $author_bio=mb_substr($author_bio,0,500,'UTF-8');
            }

            $xingming=strip_tags($xingming);
            $usermobile=strip_tags($usermobile);
            $yh_ka=strip_tags($yh_ka);
            $yh_ming=strip_tags($yh_ming);
            $yh_hang=strip_tags($yh_hang);

            $xingming=str_replace(array("'",'"','-','_','|','=',' ','.','{','}','+','*','<','>','^','&','%','#','/','\\','!'),'',$xingming);
            $usermobile=str_replace(array("'",'"','-','_','|','=',' ','.','{','}','+','*','<','>','^','&','%','#','/','\\','!'),'',$usermobile);
            $yh_ka=str_replace(array("'",'"','-','_','|','=',' ','.','{','}','+','*','<','>','^','&','%','#','/','\\','!'),'',$yh_ka);
            $yh_ming=str_replace(array("'",'"','-','_','|','=',' ','.','{','}','+','*','<','>','^','&','%','#','/','\\','!'),'',$yh_ming);
            $yh_hang=str_replace(array("'",'"','-','_','|','=',' ','.','{','}','+','*','<','>','^','&','%','#','/','\\','!'),'',$yh_hang);

            if ($usermobile) { // 手机检验
                if (! preg_match('/^1[0-9]{10}$/', $usermobile)) {
                    sh_site_notice_alert_back('手机格式不正确，请输入正确的手机号码！');
                }
            }

            $data=array(
                'author_bio' => $author_bio,
                'idcard' => $idcard,
                'xingming' => $xingming,
                'usermobile' => $usermobile,
                'yh_ka' => $yh_ka,
                'yh_ming' => $yh_ming,
                'yh_hang' => $yh_hang,
                'qq' => $qq
            );

            // Audit snapshots may contain only configured booleans and safe field names.
            // Submitted and stored profile values stay local to change detection.
            $auditConfigured = static function ($value): bool {
                return is_scalar($value) && trim((string) $value) !== '';
            };
            $auditBefore = array(
                'identity_card_configured' => $auditConfigured($x['idcard'] ?? ''),
                'legal_name_configured' => $auditConfigured($x['xingming'] ?? ''),
                'payout_card_configured' => $auditConfigured($x['yh_ka'] ?? ''),
                'payout_name_configured' => $auditConfigured($x['yh_ming'] ?? ''),
                'bank_configured' => $auditConfigured($x['yh_hang'] ?? ''),
                'phone_configured' => $auditConfigured($x['usermobile'] ?? ''),
                'email_configured' => $auditConfigured($x['email'] ?? ''),
                'wechat_code_configured' => $auditConfigured($x['wximg'] ?? ''),
                'bio_configured' => $auditConfigured($x['author_bio'] ?? ''),
                'qq_configured' => $auditConfigured($x['qq'] ?? ''),
            );
            $auditProfileValues = $data;
            $auditProfileValues['email'] = $email;
            $auditAfter = array(
                'identity_card_configured' => $auditConfigured($idcard),
                'legal_name_configured' => $auditConfigured($xingming),
                'payout_card_configured' => $auditConfigured($yh_ka),
                'payout_name_configured' => $auditConfigured($yh_ming),
                'bank_configured' => $auditConfigured($yh_hang),
                'phone_configured' => $auditConfigured($usermobile),
                'email_configured' => $auditConfigured($email),
                'wechat_code_configured' => $auditBefore['wechat_code_configured'],
                'bio_configured' => $auditConfigured($author_bio),
                'qq_configured' => $auditConfigured($qq),
            );
            $auditFieldMap = array(
                'author_bio' => 'bio',
                'idcard' => 'identity_card',
                'xingming' => 'legal_name',
                'usermobile' => 'phone',
                'yh_ka' => 'payout_card',
                'yh_ming' => 'payout_name',
                'yh_hang' => 'bank',
                'qq' => 'qq',
                'email' => 'email',
            );
            $auditChangedFields = array();
            foreach ($auditFieldMap as $column => $safeField) {
                $oldValue = $x[$column] ?? '';
                $newValue = $auditProfileValues[$column] ?? '';
                if (is_scalar($oldValue) && is_scalar($newValue) && (string) $oldValue !== (string) $newValue) {
                    $auditChangedFields[] = $safeField;
                }
            }

            $wximgResult=uf_($wximg,$uid,$wximgRemove);
            $wechatCodeWriteChanged = false;
            if($wximgResult===false){
                sh_site_notice_alert_back('收款码上传失败，请检查图片和存储权限后重试！');
            }
            if ($wximgResult !== null) {
                $auditAfter['wechat_code_configured'] = !$wximgRemove;
                if (!$wximgRemove || $auditBefore['wechat_code_configured']) {
                    $auditChangedFields[] = 'wechat_code';
                    $wechatCodeWriteChanged = true;
                }
            }
            $sql='';
            foreach($data as $k => $v){
                $sql.="$k='$v',";
            }
            $sql=trim($sql,',');
            $sqlEmail=author_sql_text($email);
            $profileWriteResult=$dsql->amd("update ay_member set $sql,email=$sqlEmail where ucode=$uid limit 1");
            $memberId = (int) ($x['id'] ?? 0);
            if ($memberId > 0 && ($profileWriteResult > 0 || $wechatCodeWriteChanged)) {
                sh_member_profile_audit_append(
                    $memberId,
                    $uid,
                    'legacy_member_web',
                    'member.profile.update',
                    $auditBefore,
                    $auditAfter,
                    $auditChangedFields
                );
            }
            $x='修改成功！';
            sh_site_notice_success($x,-1,3,pbcode('member','info'));
        } else {
            global $xingming,$email,$usermobile,$yh_ka,$yh_ming,$yh_hang,$wximg,$qq,$author_bio,$idcard;
            $x=$dsql->one("select * from ay_member where ucode=$uid limit 1",1);
            $author_bio=$x['author_bio'];
            $idcard=$x['idcard'];
            $xingming=$x['xingming'];
            $email=$x['email'];
            $usermobile=$x['usermobile'];
            $yh_ka=$x['yh_ka'];
            $yh_ming=$x['yh_ming'];
            $yh_hang=$x['yh_hang'];
            $wximg=$x['wximg'];
            $qq=$x['qq'];
            if($wximg){
                $wximg=ico($wximg);
            }
            $this->tpl(__FUNCTION__);
        }
    }

    public function tpl($tpl, $forceWap = false)
    {
        $template=$tpl.'.html';
        // 作者中心已改版为响应式工作台，移动端同样使用 PC 模板，避免刷新后回退到旧版 WAP 页面
        $authorTpls=array('ucenter','yc','yc_add','yc_edit','yc_chapter','yc_comments','yc_gf','yc_info','info','author_level','gf','sign','contracts','drafts','tg');
        $tplName=basename($template,'.html');
        if($tplName !== 'login-dialog' && is_mobile() && ($forceWap || !in_array($tplName,$authorTpls,true))){
            $pw='wap';
        }else{
            $pw='pc';
        }
        $x=parent::parser('../../i'.'ncl'.'ude/m'.'e'.'mb'.'er/'.$pw.'/'.$template);
        $x=$this->parser->parserBefore($x);
        $x=$this->parser->parserAfter($x);
        echo $x;
        exit();
    }
}

function uf_($file=null,$ucode=null,$remove=false){
    global $dsql;
    $ucode=(int)$ucode;
    if(!$ucode){
        return false;
    }
    if($remove){
        $dsql->amd("update ay_member set wximg='' where ucode=$ucode limit 1");
        return true;
    }
    $upload=sh_upload_image_info($file);
    if($upload===null){
        return null;
    }
    if($upload===false){
        return false;
    }
    $tmp=$file['tmp_name'] ?? '';
    if(!is_string($tmp) || $tmp===''){
        return false;
    }
    $dir=ROOT_PATH.'/uploads/allimg/'.date('Ymd');
    if((!is_dir($dir) && !@mkdir($dir,0775,true)) || !is_writable($dir)){
        return false;
    }
    try{
        $token=bin2hex(random_bytes(16));
    }catch(Throwable $exception){
        $token=md5(uniqid((string)$ucode,true));
    }
    $path=$dir.'/'.$token.'.'.$upload['stored_extension'];
    if(!move_uploaded_file($tmp,$path) || !is_file($path)){
        return false;
    }
    $relative=str_replace(ROOT_PATH,'',$path);
    $sqlRelative=author_sql_text($relative);
    if(!$dsql->amd("update ay_member set wximg=$sqlRelative where ucode=$ucode limit 1")){
        @unlink($path);
        return false;
    }
    return $relative;
}
