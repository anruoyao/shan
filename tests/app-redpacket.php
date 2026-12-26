<?php
declare(strict_types=1);

// php tests/club-app.php --redpacket : isolated club-app fixture + score_tickets,
// reader_tips and red_packets migrations. Never load production credentials.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function testAppPackets(PDO $db, string $root, Closure $call, string $sender, string $reader): void
{
    checkInteraction(!$db->query('SELECT 1 FROM ay_red_packet LIMIT 1')->fetchColumn(), 'fresh packet ledger');
    $db->exec('CREATE TABLE IF NOT EXISTS ay_member_stow (uid INT, id INT, PRIMARY KEY(uid,id)) ENGINE=InnoDB');
    $db->exec('UPDATE ay_member SET jinbi=10000 WHERE id=5021');
    $send = ['book_id' => 910001, 'type' => 'normal', 'amount' => 101, 'count' => 1,
        'message' => '寄语 <山海> 📚', 'request_id' => interactionKey()];
    $call('redpacket/send', code: 405);
    $call('redpacket/feed', $send, code: 405);
    $call('redpacket/send', $send + ['token' => $sender], code: 401, query: ['token' => $sender]);
    $call('redpacket/claim', ['packet_id' => 1], code: 401);
    $call('redpacket/send', ['count' => true] + $send, $sender, 422);
    $call('redpacket/send', ['amount' => 49] + $send, $sender, 422);
    $call('redpacket/send', ['amount' => 1000000] + $send, $sender, 409);
    $call('redpacket/feed', code: 422, query: ['before' => 0]);
    $call('redpacket/feed', code: 404, query: ['book_id' => 9]);
    $call('redpacket/rank', code: 422, query: ['rank' => 'bad']);
    clubAppSettings($root, mode: 'pilot');
    $call('redpacket/feed', code: 404);
    $call('redpacket/rank', code: 404, query: ['rank' => 'books']);
    checkInteraction(!$call('redpacket/feed', query: ['book_id' => 910001])['can_share'],
        'non-public club hides discovery, leaves individual book available without sharing');
    clubAppSettings($root);
    $receipt = $call('redpacket/send', $send, $sender);
    checkInteraction($receipt['paid'] === 122 && $receipt['fee'] === 21 && $receipt['balance'] === 9878
        && $call('redpacket/send', $send, $sender) === $receipt, 'integer fee, payment, retry without another debit');
    $call('redpacket/send', ['message' => '更换寄语'] + $send, $sender, 409);
    $item = $call('redpacket/feed')['items'][0];
    checkInteraction($item['nickname'] === '书友' && $item['message'] === $send['message'] && $item['state'] === 'open'
        && !isset($item['headpic']) && !isset($item['request_id']) && $item['total_count'] === 1,
        'guest feed returns display fields only and preserves the wish');
    $claim = ['packet_id' => $receipt['packet_id']];
    $paid = $call('redpacket/claim', $claim, $reader);
    checkInteraction($paid === ['amount' => 101, 'balance' => 101] && $call('redpacket/claim', $claim, $reader) === $paid
        && $call('redpacket/claim', $claim, $sender, 409)['state'] === 'empty'
        && $call('redpacket/feed', auth: $reader, query: ['book_id' => 910001])['items'][0]['claimed_amount'] === 101
        && $call('redpacket/feed')['items'][0]['state'] === 'empty', 'claim is personal and idempotent');
    $issue = static fn (string $type, int $amount = 100): array => ['packet_id' => $call('redpacket/send',
        ['type' => $type, 'amount' => $amount, 'request_id' => interactionKey()] + $send, $sender)['packet_id']];
    $share = $issue('share');
    $call('redpacket/claim', $share, $reader, 412);
    $post = $share + ['share' => '推荐这本书的星港故事', 'request_id' => interactionKey()];
    clubAppSettings($root, writeEnabled: false);
    $call('redpacket/claim', $post, $reader, 503);
    $call('redpacket/send', ['type' => 'share'] + $send, $sender, 503);
    checkInteraction(!$call('redpacket/feed')['can_share'], 'read-only club blocks new recommendation posts');
    clubAppSettings($root);
    $call('redpacket/claim', ['share' => ''] + $post, $reader, 422);
    $result = $call('redpacket/claim', $post, $reader);
    checkInteraction($result['amount'] === 100 && $call('redpacket/claim', $post, $reader) === $result
        && (int) $db->query("SELECT COUNT(*) FROM ay_club_topic WHERE author_id=5022 AND type='recommendation'")->fetchColumn() === 1,
        'share only after explicit approval, never posts twice');
    $db->exec('INSERT INTO ay_score_ticket_member(ucode,tickets_recommend,updated_at) VALUES (99022,2,NOW())');
    foreach (['recommend' => 100, 'urge' => 500] as $type => $amount) {
        $vote = $issue($type, $amount);
        $call('redpacket/claim', $vote, $reader, 428);
        $call('redpacket/claim', $vote + ['vote' => 'false'], $reader, 422);
        $call('redpacket/claim', $vote + ['vote' => true], $reader);
        $call('redpacket/claim', $vote + ['vote' => true], $reader);
    }
    checkInteraction((int) $db->query('SELECT tickets_recommend FROM ay_score_ticket_member WHERE ucode=99022')->fetchColumn() === 0,
        'exactly one recommendation ticket per vote packet');
    $fav = $issue('favorite');
    $call('redpacket/claim', $fav, $reader, 403);
    $db->exec('INSERT INTO ay_member_stow VALUES (99022,910001)');
    $call('redpacket/claim', $fav, $reader);
    $fan = $issue('fan');
    $call('redpacket/claim', $fan, $reader, 403);
    $db->prepare('INSERT INTO ay_reader_tip_event(ucode,request_id,payload_hash,book_id,author_uid,coins,coin_rate,gross_fen,author_fen,created_at)
        VALUES (99022,?,?,910001,99003,10,1,10,5,NOW())')->execute([interactionKey(), str_repeat('0', 64)]);
    checkInteraction($call('redpacket/claim', $fan, $reader)['amount'] === 100, 'tip on the same book qualifies a fan');
    foreach (['books' => 910001, 'users' => 99021] as $rank => $id) {
        $first = $call('redpacket/rank', query: ['rank' => $rank])['items'][0];
        checkInteraction($first['id'] === $id && $first['amount'] === 1001 && $first['count'] === 6, "{$rank} ranking");
    }
    $expired = $issue('normal');
    $db->prepare('UPDATE ay_red_packet SET expires_at=NOW()-INTERVAL 1 HOUR WHERE id=?')->execute([$expired['packet_id']]);
    checkInteraction($call('redpacket/claim', $expired, $reader, 410)['state'] === 'expired', 'expiry has a distinct state');
    for ($n = 0; $n < 14; $n++) {
        $issue('normal');
    }
    $first = $call('redpacket/feed', query: ['book_id' => 910001]);
    $last = $call('redpacket/feed', query: ['book_id' => 910001, 'before' => $first['next']]);
    checkInteraction(count($first['items']) === 20 && count($last['items']) === 1 && $last['next'] === null
        && $last['items'][0]['id'] === $receipt['packet_id'], 'single-book cursor pagination');
}
