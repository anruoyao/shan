<?php
namespace core\basic {
    class Config
    {
        public static function get($key)
        {
            if (isset($GLOBALS['epayLocalConfig'])) {
                return $GLOBALS['epayLocalConfig'];
            }
            return array('host' => 'localhost', 'port' => 0, 'socket' => $GLOBALS['epayTestSocket'],
                'user' => 'epay_test', 'passwd' => getenv('EPAY_TEST_PASSWORD') ?: '', 'dbname' => 'epay_test');
        }
    }
}

namespace {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }

    require_once dirname(__DIR__) . '/pay/epay/orders.php';

    function payment_check($expected, $actual, $message)
    {
        if ($expected !== $actual) {
            throw new RuntimeException($message . '，实际结果：' . var_export($actual, true));
        }
    }

    function session($name)
    {
        return $_SESSION[$name] ?? null;
    }

    function get_datetime()
    {
        return date('Y-m-d H:i:s');
    }

    function payment_result($order, $trade)
    {
        return array('pid' => '123', 'out_trade_no' => $order['ding'], 'trade_no' => $trade,
            'money' => $order['je'], 'type' => (int) $order['lx'] === 1 ? 'wxpay' : 'alipay', 'trade_status' => 'TRADE_SUCCESS');
    }

    function payment_balance($uid)
    {
        return (int) epay_sql(epay_db(), "SELECT jinbi FROM ay_member WHERE ucode=$uid")->fetch_assoc()['jinbi'];
    }

    $pay_ready = 'fixture__697code.com';
    $pay_appid = '123';
    $pay_appsecret = 'fixture-signing-key';
    $PC_URL = 'https://books.example.test/';
    $pay_btn = 3;
    $pay_ka = '月卡-30-9.99';
    $rmb2jinbi = 100;
    $tg_jinbi = '10%';
    $locoysafe = 'fixture-referral-key';
    $ready_pay_num = 20;

    payment_check(101, epay_amount_cents('01.01'), '按分读取金额');
    payment_check(50, epay_amount_cents('.5'), '支持省略整数部分');
    foreach (array(array(), true, '-1', '1e2', '0.001', '1.') as $amount) {
        payment_check(null, epay_amount_cents($amount), '拒绝非标准金额');
    }
    payment_check(6971, epay_coins(epay_amount_cents('69.71')), '保留金额兑换比例');
    $rmb2jinbi = 75;
    payment_check(8, epay_coins(10), '整数金币沿用半入');
    payment_check(1, epay_coins(1), '使用配置中的比例');
    $rmb2jinbi = 100;
    payment_check(array(2), array_keys(epay_methods()), '仅开放配置的支付宝');
    payment_check(false, (bool) epay_order_number('123 456'), '拒绝无效订单号');
    payment_check(true, (bool) epay_order_number('20261209120100000001'), '保留完整的 20 位订单号');

    $order = array('ding' => '20261209120100000001', 'je' => '10.25', 'lx' => 2);
    $returnUrl = 'https://mobile.example.test/?member/pay/ok/' . $order['ding'];
    $params = epay_payment_parameters($order, '金币充值', $returnUrl);
    $url = epay_gateway()->getPayLink($params);
    parse_str(parse_url($url, PHP_URL_QUERY), $_GET);
    payment_check('10.25', $_GET['money'], '收银台金额来自订单');
    payment_check('alipay', $_GET['type'], '收银台渠道来自订单');
    payment_check($returnUrl, $_GET['return_url'], '保留移动端结果地址');
    payment_check('https://books.example.test/pay/epay/notify.php', $_GET['notify_url'], '使用统一回调地址');
    payment_check(true, epay_gateway()->verifyNotify(), '验证签名');
    $_GET['money'] = '11.25';
    payment_check(false, epay_gateway()->verifyNotify(), '拒绝更改金额的通知');
    $_GET['sign'] = array('invalid');
    payment_check(false, epay_gateway()->verifyReturn(), '拒绝数组签名');
    foreach (array(array('money' => '10.24', 'pid' => 'wrong'), array('type' => array('alipay')), array('trade_no' => '')) as $invalid) {
        payment_check('review', epay_settle($invalid + payment_result($order, 'fixture-01')), '拒绝不合格交易数据');
    }
    echo "易支付金额、渠道和验签通过\n";

    if (!isset($argv[1])) {
        exit;
    }
    $temporary = $argv[1] === '--local';
    if ($temporary) {
        $epayLocalConfig = (require dirname(__DIR__) . '/config/database.php')['database'];
        $epayLocalConfig['host'] = '127.0.0.1';
        unset($epayLocalConfig['socket']);
    } else {
        $epayTestSocket = realpath($argv[1]) ?: '';
        if (!preg_match('~\A/tmp/shbook-epay-test\.[A-Za-z0-9]+/mysql\.sock\z~', $epayTestSocket) || filetype($epayTestSocket) !== 'socket') {
            throw new RuntimeException('必须指定隔离测试实例的临时 Unix socket');
        }
    }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = epay_db();
    $db->query("SET SESSION sql_mode=CONCAT_WS(',',NULLIF(@@SESSION.sql_mode,''),'STRICT_TRANS_TABLES')");
    if (!$temporary) {
        payment_check(0, (int) $db->query('SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetch_assoc()['n'], '测试库必须为空');
    }
    $create = $temporary ? 'CREATE TEMPORARY TABLE' : 'CREATE TABLE';
    $db->query("$create ay_member (ucode INT PRIMARY KEY, status INT DEFAULT 1, jinbi INT UNSIGNED DEFAULT 0,
        sign INT DEFAULT 3, payxx VARCHAR(255) NOT NULL DEFAULT '{697}{697}',
        mka INT DEFAULT 0, mka_date VARCHAR(64) NOT NULL DEFAULT '', validdate DATETIME NOT NULL) ENGINE=InnoDB");
    $db->query("$create ay_member_money (idx INT AUTO_INCREMENT PRIMARY KEY, uid INT, status INT, ding VARCHAR(20),
        je DECIMAL(10,2), jb INT UNSIGNED, lx VARCHAR(1), pay VARCHAR(1), id VARCHAR(255), create_time DATETIME,
        tip VARCHAR(255) NOT NULL, KEY (uid), KEY (ding)) ENGINE=InnoDB");
    $db->query("$create ay_tg_jinbi (id INT AUTO_INCREMENT PRIMARY KEY, tgid INT, uid INT,
        jinbi INT UNSIGNED, uid_ INT, je DECIMAL(10,2), ding VARCHAR(20), update_time DATETIME) ENGINE=InnoDB");
    foreach (array('20261209_epay_orders.sql', '20261209_epay_orders.sql', '20261209_epay_orders_rollback.sql') as $file) {
        $sql = file_get_contents(dirname(__DIR__) . '/upgrade/sql/' . $file);
        if ($temporary) {
            if (strpos($file, '_rollback') !== false) {
                continue;
            }
            $sql = str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE IF NOT EXISTS', $sql);
        }
        $db->multi_query($sql);
        do {
            $result = $db->store_result();
            if ($result) {
                $result->free();
            }
        } while ($db->more_results() && $db->next_result());
    }
    $db->query("INSERT INTO ay_member (ucode,validdate) VALUES (1,'2020-01-01'),(2,'2099-01-01')");

    $_SESSION['tg'] = '3-2-' . md5('32' . $locoysafe);
    $order = epay_create_order(1, '69.71', 2);
    payment_check('', $db->query("SELECT tip FROM ay_member_money WHERE ding='{$order['ding']}'")->fetch_row()[0], '充值订单备注初始为空');
    payment_check(null, epay_order($order['ding'], 2), '拒绝读取他人订单');
    $row = epay_order($order['ding'], 1);
    payment_check(0, epay_order_card($row), '普通金币订单与会员卡编码冲突时按元数据识别');
    payment_check($order['ding'], epay_resume_order($row['idx'], 1)['ding'], '续付使用原订单号');
    payment_check(null, epay_resume_order($row['idx'], 2), '他人不能续付此订单');
    payment_check('review', epay_settle(array('money' => '69.70') + payment_result($order, 'fixture-01')), '拒绝金额不符');
    payment_check('review', epay_settle(array('type' => 'wxpay') + payment_result($order, 'fixture-01')), '拒绝渠道不符');
    payment_check(false, epay_cancel_order(2, $row['idx'], false), '拒绝取消他人订单');
    payment_check(true, epay_cancel_order(1, $row['idx'], false), '本人取消未支付订单');
    payment_check('paid', epay_settle(payment_result($order, 'fixture-01')), '取消后网关确认付款仍入账');
    payment_check('paid', epay_settle(payment_result($order, 'fixture-01')), '同一通知重复到达仍应答成功');
    payment_check(6971, payment_balance(1), '金币只入账一次');
    payment_check(698, payment_balance(2), '推广奖励只发放一次');
    payment_check(1, (int) epay_order($order['ding'])['status'], '已到账订单恢复正常状态');
    payment_check(false, epay_cancel_order(1, $row['idx'], false), '已到账订单不能取消');
    payment_check('review', epay_settle(payment_result($order, 'fixture-other')), '拒绝修改已绑定的渠道交易号');
    unset($_SESSION['tg']);

    $next = epay_create_order(1, '1.05', 2);
    payment_check('review', epay_settle(payment_result($next, 'fixture-01')), '渠道交易号仅能绑定一张订单');
    payment_check('0', (string) epay_order($next['ding'])['pay'], '冲突时保留待付款状态');

    $db->query("INSERT INTO ay_member_money (uid,status,ding,je,jb,lx,pay,id,create_time,tip)
        VALUES (1,1,'2026120912010111',1.05,105,'2','3','0',NOW(),'')");
    $legacy = epay_order('2026120912010111');
    payment_check('review', epay_settle(payment_result($legacy, 'fixture-legacy')), '旧异常单需要人工核对历史余额');
    payment_check(6971, payment_balance(1), '旧异常单不能自动重复入账');
    payment_check('paid', epay_settle(payment_result($next, 'fixture-02')), '独立交易正常入账');
    payment_check(7076, payment_balance(1), '补入账使用订单金币数');

    $card = epay_create_order(1, '9.99', 2, 0, 1);
    $pay_ka = '月卡-90-10.99';
    payment_check('paid', epay_settle(payment_result($card, 'fixture-card')), '发放下单时购买的会员卡权益');
    $member = $db->query('SELECT mka,mka_date,jinbi FROM ay_member WHERE ucode=1')->fetch_assoc();
    list($begin, $end) = explode(',', $member['mka_date']);
    payment_check(30 * 86400, (int) $end - (int) $begin, '会员时长采用订单快照');
    payment_check(7076, (int) $member['jinbi'], '会员卡只发放会员权益');

    // 走实际提现入口，避免手工构造的订单掩盖严格模式下漏写必填字段的问题。
    define('ROOT_PATH', dirname(__DIR__));
    function is_mobile() { return false; }
    function pbcode() { return '#'; }
    function error($message) { throw new RuntimeException($message); }
    class WithdrawalSubmitted extends RuntimeException {}
    function success($message) { throw new WithdrawalSubmitted($message); }
    require_once ROOT_PATH . '/include/member/include/member.fun.php';
    $dsql = new class {
        public function one($sql) { return epay_db()->query($sql)->fetch_assoc(); }
    };
    $pay_ = 'tx';
    $tx2rmb = 1;
    $tx2sxf = '1%';
    $_SESSION['pboot_ucode'] = 1;
    $_POST = array('pay01' => 'account', 'pay02' => 'name', 'pay03' => 'fixture', 'pay04' => 'fixture', 'je' => '1', 'jb' => '200');
    try {
        money_fun();
        throw new LogicException('提现未返回提交结果');
    } catch (WithdrawalSubmitted $result) {
        payment_check(6876, payment_balance(1), '提现申请冻结金币');
    }
    $request = $db->query("SELECT idx,tip FROM ay_member_money WHERE uid=1 AND lx='5'")->fetch_assoc();
    payment_check('', $request['tip'], '提现订单备注初始为空');
    $withdrawal = $request['idx'];
    payment_check(false, epay_cancel_order(2, $withdrawal, true), '拒绝取消他人提现');
    payment_check(true, epay_cancel_order(1, $withdrawal, true), '待处理提现取消成功');
    payment_check(false, epay_cancel_order(1, $withdrawal, true), '提现不能重复退回');
    payment_check(7076, payment_balance(1), '只退回一笔冻结金币');

    $_SESSION['tg'] = '3-2-' . md5('32' . $locoysafe);
    $rollback = epay_create_order(1, '1.00', 2);
    $db->query("SET SESSION sql_mode='STRICT_ALL_TABLES'");
    try {
        $db->query("ALTER TABLE ay_tg_jinbi MODIFY tgid TINYINT UNSIGNED");
        $db->query("UPDATE ay_epay_order SET promotion_id=256 WHERE ding='{$rollback['ding']}'");
        epay_settle(payment_result($rollback, 'fixture-rollback'));
        throw new LogicException('预期推广入库失败');
    } catch (mysqli_sql_exception $exception) {
        payment_check(1264, $exception->getCode(), '触发预期的入库异常');
    }
    payment_check(7076, payment_balance(1), '失败时回滚充值金币');
    payment_check(698, payment_balance(2), '失败时回滚推广金币');
    payment_check('0', (string) epay_order($rollback['ding'])['pay'], '失败时回滚订单状态');
    $db->query("UPDATE ay_epay_order SET promotion_id=3 WHERE ding='{$rollback['ding']}'");
    payment_check('paid', epay_settle(payment_result($rollback, 'fixture-rollback')), '入库失败后可原交易重试');
    echo "易支付数据库迁移、到账、订单归属、重复通知和回滚通过\n";
}
