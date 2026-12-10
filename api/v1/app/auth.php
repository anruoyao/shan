<?php
/**
 * App API：注册、登录、退出。
 * 账号规则、密码算法、注册审核逻辑与现有会员系统保持一致。
 */
defined('IS_INDEX') || exit('Forbidden');

function app_api_auth_login()
{
    global $dsql;
    app_api_require_post();
    if (!app_api_login_open()) {
        app_api_fail(403, '登录功能已关闭');
    }

    $account = app_api_str('username');
    if ($account === '') {
        $account = app_api_str('account');
    }
    $password = app_api_str('password');
    if ($account === '' || $password === '') {
        app_api_fail(400, '请输入账号和密码');
    }

    $account = addslashes($account);
    $member = $dsql->one("select * from ay_member where (username='$account' or useremail='$account' or usermobile='$account') limit 1", 1);
    if (!$member) {
        app_api_fail(1001, '账号不存在');
    }
    if (!hash_equals((string) $member['password'], md5(md5($password)))) {
        app_api_fail(1002, '账号或密码错误');
    }
    if (intval($member['status']) !== 1) {
        app_api_fail(1003, '账号待审核或已被禁用');
    }

    $ip = sprintf('%u', ip2long(get_user_ip()));
    $now = get_datetime();
    $dsql->amd("update ay_member set login_count=login_count+1,last_login_ip='$ip',last_login_time='$now' where id=" . intval($member['id']) . " limit 1");
    $score = intval(app_api_site_config('login_score', 0));
    if ($score > 0) {
        require_once dirname(__DIR__, 3) . '/include/score-ticket.fun.php';
        sh_score_ticket_login_claim($dsql, $member['ucode'], $member['id'], $score);
    }

    $member = $dsql->one("select * from ay_member where id=" . intval($member['id']) . " limit 1", 1);
    app_api_bind_session($member);
    $token = app_api_token_create($member, app_api_str('device'));
    $payload = app_api_user_payload($member);
    $payload['token'] = $token;
    app_api_ok($payload, '登录成功');
}

function app_api_auth_register()
{
    global $dsql;
    app_api_require_post();
    if (!app_api_register_open()) {
        app_api_fail(403, '注册功能已关闭');
    }

    $type = intval(app_api_site_config('register_type', 1));
    $username = trim(strip_tags(app_api_str('username')));
    if ($username === '') {
        $username = trim(strip_tags(app_api_str('account')));
    }
    $nickname = trim(strip_tags(app_api_str('nickname')));
    $password = app_api_str('password');
    $rpassword = app_api_str('rpassword');
    if ($rpassword === '') {
        $rpassword = app_api_str('confirm_password');
    }

    $useremail = '';
    $usermobile = '';
    if ($type === 2) {
        $useremail = $username;
        if ($useremail === '') {
            app_api_fail(400, '请输入注册邮箱');
        }
        if (!preg_match('/^[\w]+@[\w\.]+\.[a-zA-Z]+$/', $useremail)) {
            app_api_fail(400, '邮箱格式不正确');
        }
    } elseif ($type === 3) {
        $usermobile = $username;
        if ($usermobile === '') {
            app_api_fail(400, '请输入注册手机号');
        }
        if (!preg_match('/^1[0-9]{10}$/', $usermobile)) {
            app_api_fail(400, '手机号格式不正确');
        }
    } else {
        if ($username === '') {
            app_api_fail(400, '请输入用户名');
        }
    }

    if ($nickname === '') {
        app_api_fail(400, '请输入昵称');
    }
    if (mb_strlen($nickname, 'UTF-8') > 25) {
        app_api_fail(400, '昵称不能超过25个字符');
    }
    if (preg_match('/^1[0-9]{10}$/', $nickname)) {
        app_api_fail(400, '昵称不能使用手机号码');
    }
    if ($password === '') {
        app_api_fail(400, '请输入密码');
    }
    if ($rpassword !== '' && $password !== $rpassword) {
        app_api_fail(400, '两次输入的密码不一致');
    }

    if (!function_exists('get_auto_code')) {
        require_once ROOT_PATH . '/apps/common/function.php';
    }

    $u = addslashes($username);
    $exists = $dsql->one("select id from ay_member where username='$u' or useremail='$u' or usermobile='$u' limit 1", 1);
    if ($exists) {
        app_api_fail(1004, '该账号已被注册');
    }

    $last = $dsql->one("select ucode from ay_member order by id desc limit 1", 1);
    $ucode = intval(get_auto_code($last ? $last['ucode'] : '', 1));
    if ($ucode < 5) {
        $ucode = 5;
    }
    for ($i = 0; $i < 5; $i++) {
        $used = $dsql->one("select id from ay_member where ucode=$ucode limit 1", 1);
        if (!$used) {
            break;
        }
        $ucode++;
    }

    $group = $dsql->one("select gcode from ay_member_group where status=1 order by gcode asc limit 1", 1);
    if (!$group) {
        app_api_fail(500, '会员等级配置异常');
    }
    $gid = intval($group['gcode']);
    $status = app_api_site_config('register_verify', '0') === '0' ? 1 : 0;
    $score = intval(app_api_site_config('register_score', 0));
    $headpic = '/uploads/empty/' . rand(1, 100) . '.gif';
    $now = get_datetime();
    $validdate = date('Y-m-d H:i:s', strtotime('+100 year'));

    $usernameSql = addslashes($username);
    $nicknameSql = addslashes($nickname);
    $emailSql = addslashes($useremail);
    $mobileSql = addslashes($usermobile);
    $passwordSql = md5(md5($password));
    $ok = $dsql->amd("insert into ay_member
        (ucode,username,useremail,usermobile,nickname,password,headpic,status,gid,
         wxid,qqid,wbid,activation,score,register_time,last_login_ip,last_login_time,
         payxx,mka_date,autologin,xxxaxd,last_read_time,xingming,yh_ka,yh_ming,yh_hang,wximg,validdate)
        values
        ($ucode,'$usernameSql','$emailSql','$mobileSql','$nicknameSql','$passwordSql','$headpic',$status,$gid,
         '','','',1,$score,'$now','','',
         '','','','','1970-01-01 00:00:00','','','','','','$validdate')");
    if (!$ok) {
        app_api_fail(500, '注册失败，请稍后重试');
    }

    if ($status !== 1) {
        app_api_ok(array('need_verify' => true), '注册成功，请等待管理员审核');
    }

    $member = $dsql->one("select * from ay_member where ucode=$ucode limit 1", 1);
    app_api_bind_session($member);
    $token = app_api_token_create($member, app_api_str('device'));
    $payload = app_api_user_payload($member);
    $payload['token'] = $token;
    app_api_ok($payload, '注册成功');
}

function app_api_auth_logout()
{
    global $dsql;
    $token = app_api_token();
    if ($token !== '') {
        $hash = app_api_token_hash($token);
        $dsql->amd("delete from ay_app_token where token_hash='$hash' limit 1");
    }
    app_api_ok(null, '已退出登录');
}
