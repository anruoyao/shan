<?php
declare(strict_types=1);

use app\home\model\RedPacketException;
use app\home\model\RedPacketModel;

// 在项目根目录用 Bash 运行；每次创建全新容器，绝不读取站点数据库配置。
// (set -e
//  export REDPACKET_TEST_MYSQL_PASSWORD=$(php -r 'echo bin2hex(random_bytes(24));')
//  c=$(docker run --pull=never --rm -d -p 127.0.0.1::3306 -e MYSQL_RANDOM_ROOT_PASSWORD=yes \
//    -e MYSQL_DATABASE=shbook_redpacket_fixture -e MYSQL_USER=shbook_redpacket_test \
//    -e MYSQL_PASSWORD="$REDPACKET_TEST_MYSQL_PASSWORD" mysql:8.4 --skip-log-bin)
//  trap 'docker stop "$c" >/dev/null' EXIT
//  export REDPACKET_TEST_MYSQL_PORT=$(docker port "$c" 3306/tcp | cut -d: -f2)
//  docker exec "$c" sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysqladmin -h127.0.0.1 -u"$MYSQL_USER" --wait=60 ping'
//  php tests/redpacket.php --fixture)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (($argv[1] ?? '') !== '--fixture') {
    exit("请按文件顶部示例启动一次性 MySQL 8.4，再运行 php tests/redpacket.php --fixture\n");
}
date_default_timezone_set('Asia/Shanghai');

function check(bool $ok, string $case): void
{
    if (!$ok) {
        throw new RuntimeException($case);
    }
}

function rejects(int $expected, callable $operation): void
{
    try {
        $operation();
    } catch (RedPacketException $error) {
        check($error->getCode() === $expected, "预期 HTTP {$expected}，实际 {$error->getCode()}：{$error->getMessage()}");
        return;
    }
    throw new RuntimeException("应拒绝请求并返回 HTTP {$expected}");
}

function packetInput(string $type = 'normal', int $count = 1, int $amount = 50): array
{
    return ['book_id' => '11', 'type' => $type, 'count' => (string) $count, 'amount' => (string) $amount,
        'message' => '来读好书 📚', 'request_id' => bin2hex(random_bytes(16))];
}

function reader(int $id): array
{
    return ['id' => $id, 'ucode' => 99000 + $id];
}

// 各子进程有独立 PDO 连接。先确认全部就绪，再同时放行，避免串行运行冒充并发。
function race(array $requests): array
{
    $workers = [];
    foreach ($requests as $request) {
        $process = proc_open([PHP_BINARY, __FILE__, '--fixture', '--worker'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
        check(is_resource($process) && fgets($pipes[1]) === "ready\n", '并发进程启动失败');
        $workers[] = [$process, $pipes[0], $pipes[1], $request];
    }
    foreach ($workers as [, $input, , $request]) {
        fwrite($input, json_encode($request, JSON_THROW_ON_ERROR) . "\n");
        fclose($input);
    }
    $results = [];
    foreach ($workers as [$process, , $output]) {
        $line = fgets($output);
        fclose($output);
        check(proc_close($process) === 0, '并发进程异常退出');
        $results[] = json_decode((string) $line, true, 512, JSON_THROW_ON_ERROR);
    }
    return $results;
}

$port = filter_var(getenv('REDPACKET_TEST_MYSQL_PORT'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1024, 'max_range' => 65535]]);
$password = getenv('REDPACKET_TEST_MYSQL_PASSWORD');
check($port !== false && $password !== false && $password !== '', '请显式设置 REDPACKET_TEST_MYSQL_PORT 和 REDPACKET_TEST_MYSQL_PASSWORD');
$db = new PDO("mysql:host=127.0.0.1;port={$port};dbname=shbook_redpacket_fixture;charset=utf8mb4", 'shbook_redpacket_test', $password, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec("SET time_zone='+08:00'");
$value = static fn (string $sql): int => (int) $db->query($sql)->fetchColumn();
$balance = static fn (int $id): int => $value("SELECT jinbi FROM ay_member WHERE id={$id}");
check($value("SELECT DATABASE()='shbook_redpacket_fixture' AND VERSION() LIKE '8.4.%'") === 1, '只能在专用 MySQL 8.4 测试库执行');

require_once dirname(__DIR__) . '/apps/home/model/RedPacketException.php';
require_once dirname(__DIR__) . '/apps/home/model/RedPacketModel.php';
$model = new RedPacketModel($db);
if (($argv[2] ?? '') === '--worker') {
    check($value("SELECT COUNT(*) FROM ay_member WHERE id=1 AND ucode='99001' AND username='packet_sender'") === 1, '拒绝非合成数据');
    echo "ready\n";
    [$id, $payload] = json_decode((string) fgets(STDIN), true, 512, JSON_THROW_ON_ERROR);
    try {
        $result = is_array($payload) ? $model->send(reader($id), $payload) : $model->claim(reader($id), $payload);
    } catch (RedPacketException $error) {
        $result = ['error' => $error->getCode(), 'sqlState' => $error->getPrevious() ? $error->getPrevious()->getCode() : null];
    }
    exit(json_encode($result, JSON_THROW_ON_ERROR) . "\n");
}

check($db->query('SHOW TABLES')->fetch() === false, '数据库非空；请重建一次性容器');
$db->exec(file_get_contents(__DIR__ . '/fixtures/redpacket.sql'));
$migrate = static function (string $name) use ($db): void {
    // 升级文件含多语句，回滚文件还会返回两组账本统计；读完才能继续用当前连接。
    $db->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
    $statement = $db->query(file_get_contents(dirname(__DIR__) . "/upgrade/sql/{$name}.sql"));
    while ($statement->nextRowset()) {
        // 逐条推进，使后续语句的数据库错误也能抛出。
    }
    $db->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
};
check(!$model->ready(), '旧库未安装红包表时应关闭入口');
rejects(503, fn () => $model->send(reader(1), packetInput()));
$migrate('20261226_red_packets');
$migrate('20261226_red_packets');
$model = new RedPacketModel($db);
check($model->ready(), '重复升级后红包账本应可用');

$sender = reader(1);
$user = reader(2);
$send = static fn (array $input): array => $model->send($sender, $input);
rejects(503, fn () => $send(packetInput('recommend', 1, 100)));
rejects(503, fn () => $send(packetInput('fan')));
check($balance(1) === 10000 && !$value('SELECT COUNT(*) FROM ay_red_packet'), '依赖表未升级时不得扣款或落单');
$migrate('20261210_score_tickets');
$migrate('20261213_score_ticket_coin_delta');
$migrate('20261211_reader_tips');

foreach ([['type' => 'unknown'], ['amount' => '50.1'], ['amount' => '1000001'], ['count' => '0'],
    ['count' => '10001', 'amount' => '10001'], ['message' => '  '], ['message' => str_repeat('书', 61)],
    ['request_id' => str_repeat('g', 32)]] as $invalid) {
    rejects(422, fn () => $send($invalid + packetInput()));
}
rejects(401, fn () => $model->send(['id' => 2, 'ucode' => 99001], packetInput()));
rejects(401, fn () => $model->send(reader(6), packetInput()));
rejects(404, fn () => $send(['book_id' => '13'] + packetInput()));
rejects(409, fn () => $model->send(reader(3), packetInput()));
check($balance(1) === 10000 && $balance(3) === 59 && !$value('SELECT COUNT(*) FROM ay_red_packet'), '本金够但手续费不足时不得扣款或落单');

// 预置发包前的有效投票，后续把时间设为发包同秒，单独检验事件 ID 分界。
$db->exec("INSERT INTO ay_score_ticket_event (ucode,request_id,action,payload_hash,ticket_type,book_id,ticket_delta,created_at)
    VALUES (99002,'before','vote','a','recommend',11,-1,NOW())");
$rules = ['normal' => [1, 50], 'share' => [5, 100], 'recommend' => [10, 100],
    'favorite' => [20, 100], 'urge' => [100, 500], 'fan' => [1, 50]];
$published = RedPacketModel::rules();
$packets = [];
foreach ($rules as $type => [$each, $minimum]) {
    check($published[$type]['min_each'] === $each && $published[$type]['min_total'] === $minimum, "{$type} 对外规则");
    $count = intdiv($minimum, $each);
    rejects(422, fn () => $send(packetInput($type, 1, $minimum - 1)));
    rejects(422, fn () => $send(packetInput($type, $count + 1, $minimum)));
    $result = $send(packetInput($type, $count, $minimum));
    check($result['fee'] === intdiv($minimum, 5) && $result['balance'] === $balance(1), "{$type} 的最低合法发包金额和手续费");
    $packets[$type] = $result['packet_id'];
}
check(!$value('SELECT COUNT(*) FROM ay_red_packet WHERE expires_at <> created_at + INTERVAL 48 HOUR'), '有效期必须为 48 小时');
$input = ['message' => str_repeat('书', 60)] + packetInput('normal', 2, 51);
$start = $balance(1);
$sent = $send($input);
$packet = $sent['packet_id'];
check($sent['fee'] === 11 && $sent['paid'] === 62 && $sent['balance'] === $start - 62, '20% 手续费向上取整');
check($send($input)['packet_id'] === $packet, '重复请求返回原红包');
rejects(409, fn () => $send(['amount' => '52'] + $input));
check($balance(1) === $start - 62 && $value('SELECT COUNT(*) FROM ay_red_packet') === 7, '重试、冲突不重复扣费');
echo "PASS 六类金额及份数边界、手续费、余额不足、身份及发包幂等\n";

$claim = static fn (int $id, bool $vote = false): array => $model->claim($user, $id, $vote);
$first = $claim($packet);
check($first['amount'] >= 1 && $first['amount'] <= 50 && $first['balance'] === $first['amount'], '随机领取必须给最后一份留足本金');
check($claim($packet)['amount'] === $first['amount'] && $balance(2) === $first['amount'], '重领不重复入账');
check($model->refundExpired() === 0, '不得提前退款');
$db->exec("UPDATE ay_red_packet SET created_at=NOW()-INTERVAL 49 HOUR, expires_at=NOW()-INTERVAL 1 HOUR WHERE id={$packet}");
rejects(410, fn () => $model->claim(reader(3), $packet));
check($model->refundExpired(1) === 1 && $model->refundExpired() === 0, '超时退款只执行一次');
check($balance(1) === $start - 11 - $first['amount'] && $balance(3) === 59, '只退未领本金，手续费不退');
check($value("SELECT refunded_amount FROM ay_red_packet WHERE id={$packet} AND refunded_at IS NOT NULL
    AND remaining_count=0 AND remaining_amount=0") === 51 - $first['amount'], '账本记录实际退款金额并清空可领份额');
echo "PASS 领取幂等、过期拒领、部分退款及重复退款\n";

// 将发包时间回拨一小时，精确区分过时和有效的分享/投票，不依赖用例执行速度。
$db->exec("UPDATE ay_red_packet SET created_at=NOW(6)-INTERVAL 1 HOUR WHERE type IN ('share','recommend','urge')");
$db->exec("INSERT INTO ay_club_topic VALUES
    (1,2,'recommendation','visible',NOW()-INTERVAL 2 HOUR), (2,2,'recommendation','hidden',NOW()),
    (3,2,'discussion','visible',NOW()), (4,3,'recommendation','visible',NOW()), (5,2,'recommendation','visible',NOW());
    INSERT INTO ay_club_topic_book VALUES (1,11),(2,11),(3,11),(4,11),(5,12)");
rejects(412, fn () => $claim($packets['share']));
$db->exec('INSERT INTO ay_club_topic_book VALUES (5,11)');
check($claim($packets['share'])['amount'] === 5, '仅本人发包后公开推荐本书才可领');
$db->exec('INSERT INTO ay_member_stow VALUES (99002,12),(99003,11)');
rejects(403, fn () => $claim($packets['favorite']));
$db->exec('INSERT INTO ay_member_stow VALUES (99002,11)');
check($claim($packets['favorite'])['amount'] === 20, '须本人收藏本书');
$db->exec("INSERT INTO ay_reader_tip_event (ucode,request_id,payload_hash,book_id,author_uid,coins,coin_rate,gross_fen,author_fen,created_at)
    VALUES (99002,'a','a',12,99005,10,10,100,80,NOW()),(99003,'b','b',11,99005,10,10,100,80,NOW())");
rejects(403, fn () => $claim($packets['fan']));
$db->exec("INSERT INTO ay_reader_tip_event (ucode,request_id,payload_hash,book_id,author_uid,coins,coin_rate,gross_fen,author_fen,created_at)
    VALUES (99002,'c','c',11,99005,10,10,100,80,NOW())");
check($claim($packets['fan'])['amount'] === 1, '须本人打赏本书');
echo "PASS 分享、收藏和粉丝领取条件\n";

$db->exec("UPDATE ay_score_ticket_event SET created_at=(SELECT DATE_FORMAT(created_at,'%Y-%m-%d %H:%i:%s')
    FROM ay_red_packet WHERE type='recommend') WHERE request_id='before';
    INSERT INTO ay_score_ticket_member (ucode,tickets_recommend,tickets_urge,updated_at) VALUES (99002,1,7,NOW()),(99004,1,0,NOW());
    INSERT INTO ay_score_ticket_event (ucode,request_id,action,payload_hash,ticket_type,book_id,ticket_delta,created_at) VALUES
    (99002,'a','vote','a','recommend',11,-1,NOW()-INTERVAL 2 HOUR), (99002,'b','vote','b','recommend',12,-1,NOW()),
    (99002,'c','vote','c','urge',11,-1,NOW()), (99003,'d','vote','d','recommend',11,-1,NOW())");
rejects(428, fn () => $claim($packets['recommend']));
rejects(409, fn () => $model->claim(reader(5), $packets['recommend'], true));
$db->exec("INSERT INTO ay_score_ticket_event (ucode,request_id,action,payload_hash,ticket_type,book_id,ticket_delta,created_at)
    SELECT 99002,'e','vote','e','recommend',11,-1,DATE_FORMAT(created_at,'%Y-%m-%d %H:%i:%s') FROM ay_red_packet WHERE type='recommend'");
$db->exec('UPDATE ay_content SET status=0 WHERE id=11');
rejects(404, fn () => $model->claim(reader(4), $packets['recommend'], true));
rejects(404, fn () => $claim($packets['recommend']));
check($claim($packets['fan'])['amount'] === 1, '下架后仍可幂等查询原领取结果');
check($value('SELECT tickets_recommend FROM ay_score_ticket_member WHERE ucode=99004') === 1, '下架后不得再扣票');
$db->exec('UPDATE ay_content SET status=1 WHERE id=11');
check($claim($packets['recommend'])['amount'] === 10, '同秒内发包之后产生的本书推荐票有效');
rejects(428, fn () => $claim($packets['urge']));
check($claim($packets['urge'], true)['amount'] === 100, '不可复用投票，但可确认后原子投推荐票');
$claim($packets['urge'], true);
check($value('SELECT COUNT(*) FROM ay_score_ticket_member WHERE ucode=99002 AND tickets_recommend=0 AND tickets_urge=7') === 1
    && $value("SELECT COUNT(*) FROM ay_score_ticket_event WHERE ucode=99002 AND book_id=11 AND action='vote' AND ticket_type='recommend' AND ticket_delta=-1") === 4,
    '催更红包只消耗一张推荐票并写一次投票流水');
check(!$db->inTransaction() && $balance(2) === $first['amount'] + 136, '资格失败和重复请求不得多发本金');
echo "PASS 两类票包的时间、作品、票种、单次核销和投票幂等\n";

// 只让指定合成用户的票包流水写入失败，验证前序扣票、投票和份额更新整笔回滚。
$db->exec("CREATE TRIGGER fail_ticket_claim BEFORE INSERT ON ay_red_packet_claim FOR EACH ROW
    BEGIN IF NEW.ucode=99004 AND NEW.source_event_id IS NOT NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture claim failure';
    END IF; END");
rejects(503, fn () => $model->claim(reader(4), $packets['urge'], true));
check(!$db->inTransaction() && $balance(4) === 0
    && $value('SELECT tickets_recommend FROM ay_score_ticket_member WHERE ucode=99004') === 1
    && !$value('SELECT COUNT(*) FROM ay_score_ticket_event WHERE ucode=99004')
    && !$value('SELECT COUNT(*) FROM ay_red_packet_claim WHERE ucode=99004')
    && $value("SELECT COUNT(*) FROM ay_red_packet WHERE type='urge' AND remaining_count=4 AND remaining_amount=400") === 1,
    '投票后领包失败必须全部回滚');
echo "PASS 领取流水异常回滚扣票、事件、余额与份额\n";

$before = $balance(2);
$responses = race(array_fill(0, 3, [2, $packets['normal']]));
check(array_column($responses, 'amount') === [1, 1, 1] && $balance(2) === $before + 1, '同一人并发领取只入账一次');
$before = $balance(1);
$responses = race(array_fill(0, 3, [1, packetInput('normal', 2, 73)]));
$ids = array_column($responses, 'packet_id');
check(count($ids) === 3 && count(array_unique($ids)) === 1 && $balance(1) === $before - 88,
    '并发重复发送只付一次：' . json_encode($responses));
$id = $ids[0];
$before = $value('SELECT SUM(jinbi) FROM ay_member');
$responses = race([[2, $id], [3, $id], [4, $id], [5, $id]]);
$amounts = array_column($responses, 'amount');
check(array_column($responses, 'error') === [409, 409] && count($amounts) === 2 && min($amounts) >= 1 && array_sum($amounts) === 73
    && $value('SELECT SUM(jinbi) FROM ay_member') === $before + 73
    && $value("SELECT COUNT(*) FROM ay_red_packet_claim WHERE packet_id={$id}") === 2
    && $value("SELECT COUNT(*) FROM ay_red_packet WHERE id={$id} AND remaining_count=0 AND remaining_amount=0") === 1,
    '四人争抢两份，金额守恒且不超发：' . json_encode($responses));
$db->exec("UPDATE ay_red_packet SET expires_at=NOW()-INTERVAL 1 HOUR WHERE id={$id}");
check($model->refundExpired() === 0, '领完不再退款');
echo "PASS 并发重发、并发领取、已领完不退款\n";

// 首笔退款会超出钱包上限；同批下一笔仍应完成，即使作品已下架。
$db->exec('UPDATE ay_member SET jinbi=60 WHERE id=3');
$blocked = $model->send(reader(3), packetInput())['packet_id'];
$next = $send(packetInput())['packet_id'];
$before = $balance(1);
$db->exec("UPDATE ay_member SET jinbi=2147483647 WHERE id=3;
    UPDATE ay_content SET status=0 WHERE id=11;
    UPDATE ay_red_packet SET expires_at=NOW()-INTERVAL 1 HOUR WHERE id IN ({$blocked},{$next})");
fwrite(STDERR, "预期一条模拟余额超限的退款失败日志（红包编号：{$blocked}）\n");
rejects(503, fn () => $model->refundExpired());
check($balance(1) === $before + 50 && $balance(3) === 2147483647
    && $value("SELECT remaining_amount FROM ay_red_packet WHERE id={$blocked} AND refunded_at IS NULL AND refunded_amount=0") === 50,
    '单笔入账失败应保留本金待重试，不阻塞同批退款');
$db->exec('UPDATE ay_member SET jinbi=0 WHERE id=3');
check($model->refundExpired() === 1 && $balance(3) === 50 && $balance(1) === $before + 50, '只补退失败的本金');
$migrate('20261226_red_packets_rollback');
check($value("SELECT SUM(amount) FROM ay_red_packet_claim WHERE packet_id={$id}") === 73, '代码回滚保留账本');
echo "PASS 下架后退款、余额上限、逐笔失败隔离、补退及无损回滚\n";
