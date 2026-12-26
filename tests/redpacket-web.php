<?php
declare(strict_types=1);

use app\home\controller\RedPacketController;
use app\home\model\RedPacketModel;

// 用一次性书友圈夹具运行，沿用其数据库、临时站点和合成会员。绝不载入站点凭据。
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/club-interactions.php';

function packetWebRequest(string $method, string $url, array $session = [], array $post = []): array
{
    if (str_starts_with($url, '/club/')) {
        return interactionRequest($method, $url, $session, $post);
    }
    $_SERVER = ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $url, 'HTTP_HOST' => '127.0.0.1:8443', 'HTTPS' => 'on'];
    parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $_GET);
    $_POST = $post;
    $_SESSION = $session;
    http_response_code(200);
    ob_start();
    try {
        (new RedPacketController())->index();
        return [http_response_code(), ob_get_contents()];
    } finally {
        ob_end_clean();
    }
}

function packetWebFixture(callable $run): void
{
    $repo = dirname(__DIR__);
    loadInteractionClasses($repo);
    require_once $repo . '/apps/home/model/RedPacketException.php';
    require_once $repo . '/apps/home/model/RedPacketModel.php';
    require_once $repo . '/apps/home/model/RedPacketFeed.php';
    require_once $repo . '/apps/home/controller/RedPacketController.php';
    putenv('ADMIN_V2_AUDIT_DSN');
    withInteractionSite($repo, static function () use ($run): void {
        require_once ROOT_PATH . '/include/club.fun.php';
        interactionFixtureDb();
        $run(sh_club_database());
    });
}

function testPacketWeb(PDO $db): void
{
    checkInteraction((new RedPacketModel($db))->ready() && sh_club_model()->ready()
        && !$db->query('SELECT id FROM ay_red_packet LIMIT 1')->fetch(), '书友圈和空红包账本已就绪');
    $db->exec('UPDATE ay_member SET jinbi=5000 WHERE id IN (5001,5002)');
    $list = '/redpacket.php?book_id=910001';
    $club = '/club/?tab=redpacket';
    $csrf = bin2hex(random_bytes(32));
    $sender = interactionSession(5001, $csrf);
    $reader = interactionSession(5002, bin2hex(random_bytes(32)));
    $send = ['action' => 'send', 'csrf' => $csrf, 'book_id' => '910001', 'type' => 'normal',
        'count' => '1', 'amount' => '100', 'message' => '读书 <星港> & 📚', 'request_id' => interactionKey()];
    $post = static function (array $actor, array $input, int $expected = 200): array {
        [$status, $body] = packetWebRequest('POST', '/redpacket.php', $actor, $input);
        $json = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        if ($status !== $expected || $json['code'] !== ($expected === 200 ? 1 : $expected)) {
            throw new RuntimeException("预期 {$expected}，实际 {$status}：{$json['msg']}");
        }
        return $json['data'];
    };
    checkInteractionStatus(404, packetWebRequest('GET', '/redpacket.php?book_id=0'), '无效作品');
    checkInteractionStatus(404, packetWebRequest('GET', $list . '&page=send&type=unknown', $sender), '无效红包类型');
    checkInteractionStatus(302, packetWebRequest('GET', $list . '&page=types'), '访客发包进入登录流程');
    $origin = 'https://127.0.0.1:8443';
    checkInteraction(sh_club_is_login_return($origin . $list . '&page=types')
        && sh_club_is_login_return($origin . $list . '&page=send&type=recommend')
        && sh_club_is_login_return($origin . $club . '&before=65')
        && !sh_club_is_login_return('https://other.example.test' . $list)
        && !sh_club_is_login_return($origin . $list . '&other=1')
        && !sh_club_is_login_return($origin . $club . '#other'), '仅允许指定的同源红包页面作为社区登录回跳');
    checkInteractionStatus(422, packetWebRequest('GET', $club . '&before=0'), '无效分页位置');
    $post([], $send, 401);
    $post($reader, $send, 403);
    $post($sender, ['csrf' => []] + $send, 403);
    [$status, $html] = packetWebRequest('GET', $list . '&page=types', $sender);
    checkInteraction($status === 200 && substr_count($html, 'class="rp-envelope"') === 6, '六种可选红包');
    [$status, $html] = packetWebRequest('GET', $list . '&page=send&type=normal', $sender);
    checkInteraction($status === 200 && str_contains($html, '>5000</span>') && str_contains($html, '自定义文案')
        && str_contains($html, $csrf), '真实余额、寄语编辑器及登录令牌');
    $paid = $post($sender, $send);
    checkInteraction($paid['paid'] === 120 && $paid['balance'] === 4880, '发 100 金币，实付 120');
    $post($reader, ['request_id' => interactionKey(), 'csrf' => $reader['sh_club_auth']['csrf'],
        'message' => '另一位书友的红包'] + $send);
    $post($sender, ['request_id' => interactionKey(), 'book_id' => '910002', 'message' => '另一本书'] + $send);
    [$status, $html] = packetWebRequest('GET', $list, $sender);
    checkInteraction($status === 200 && str_contains($html, '读书 &lt;星港&gt; &amp; 📚') && str_contains($html, '另一位书友的红包')
        && !str_contains($html, '另一本书'), '本书包含自己和他人寄语，正确转义且不串书');
    [$status, $html] = packetWebRequest('GET', $club);
    checkInteraction($status === 200 && str_contains($html, '登录领取') && str_contains($html, '星港试读录')
        && str_contains($html, '雾岛回声') && !str_contains($html, '130-0000'), '全站公开分页，不泄露账号资料');
    foreach (['books' => '星港试读录', 'users' => '试读书友'] as $rank => $name) {
        [$status, $html] = packetWebRequest('GET', $club . '&rank=' . $rank);
        checkInteraction($status === 200 && str_contains($html, $name) && str_contains($html, '>200 金币<'), "{$rank} 榜单汇总");
    }
    $claim = ['action' => 'claim', 'csrf' => $reader['sh_club_auth']['csrf'], 'packet_id' => (string) $paid['packet_id']];
    checkInteraction($post($reader, $claim)['amount'] === 100, '领取金额');
    checkInteraction($post($sender, ['csrf' => $csrf] + $claim, 409)['state'] === 'empty', '抢完时返回已领完状态');
    checkInteraction(str_contains(packetWebRequest('GET', $club, $reader)[1], '已领取 100 金币')
        && str_contains(packetWebRequest('GET', $list, $sender)[1], '已领完'), '全站与单书按当前用户显示已领或领完');
    $share = $post($sender, ['type' => 'share', 'request_id' => interactionKey()] + $send);
    $claim['packet_id'] = (string) $share['packet_id'];
    $post($reader, $claim, 412);
    $post($reader, ['share' => '', 'request_id' => interactionKey()] + $claim, 422);
    $submission = ['share' => '喜欢故事里星港的日落。', 'request_id' => interactionKey()] + $claim;
    $earned = $post($reader, $submission);
    checkInteraction($earned['amount'] === 100 && $post($reader, $submission) === $earned
        && (int) $db->query("SELECT COUNT(*) FROM ay_club_topic t JOIN ay_club_topic_book b ON b.topic_id=t.id
            WHERE t.author_id=5002 AND t.type='recommendation' AND t.status='visible' AND b.book_id=910001")->fetchColumn() === 1,
        '公开荐书后领取；同一请求不重发帖、不重复入账');
    for ($i = 0; $i < 20; ++$i) {
        $post($sender, ['request_id' => interactionKey(), 'message' => '分页测试 ' . $i] + $send);
    }
    [$status, $html] = packetWebRequest('GET', $list, $reader);
    checkInteraction($status === 200 && substr_count($html, 'class="rpl-entry"') === 20
        && preg_match('/href="([^"]+)" rel="next"/', $html, $match) === 1, '单书列表显示下一页');
    [$status, $html] = packetWebRequest('GET', html_entity_decode($match[1]), $reader);
    checkInteraction($status === 200 && substr_count($html, 'class="rpl-entry"') === 3 && !str_contains($html, '分页测试'),
        '单书翻页不重复、不串书');
    $db->exec('UPDATE ay_red_packet SET expires_at=NOW()-INTERVAL 1 HOUR WHERE book_id=910001 AND remaining_amount>0');
    $expired = $post($reader, ['packet_id' => (string) $db->query('SELECT MAX(id) FROM ay_red_packet')->fetchColumn()] + $claim, 410);
    checkInteraction($expired['state'] === 'expired', '过期时返回独立的卡片状态');
    checkInteraction((new RedPacketModel($db))->refundExpired() === 21
        && str_contains(packetWebRequest('GET', $club . '&rank=books')[1], '>200 金币<')
        && str_contains(packetWebRequest('GET', $list)[1], '已过期'), '到期退回未领取本金，历史记录保留，榜单扣除退款');
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__ && ($argv[1] ?? '') === '--fixture') {
    ob_start();
    try {
        packetWebFixture('testPacketWeb');
    } finally {
        ob_end_flush();
    }
}
