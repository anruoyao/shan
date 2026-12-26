<?php
declare(strict_types=1);

namespace app\home\model;

use PDO;

require_once dirname(__DIR__, 3) . '/include/public-profile.fun.php';

/** 只读视图：全站和单书使用同一套可见性、领取状态和分页规则。 */
final class RedPacketFeed
{
    private const PAGE_SIZE = 20;

    public function __construct(private readonly PDO $db)
    {
    }

    public function book(int $bookId): array
    {
        $query = $this->db->prepare('SELECT id,title,scode FROM ay_content WHERE id=? AND status=1');
        $query->execute([$bookId]);
        $row = $query->fetch();
        if (!$row) {
            throw new RedPacketException('作品不存在或已下架。', 404);
        }
        return ['id' => $bookId, 'title' => sh_public_review_text($row['title']),
            'url' => self::bookUrl($bookId, (int) $row['scode'])];
    }

    public function balance(array $viewer): int
    {
        $query = $this->db->prepare('SELECT jinbi FROM ay_member WHERE id=? AND ucode=? AND status=1');
        $query->execute([$viewer['id'], (string) $viewer['ucode']]);
        return (int) $query->fetchColumn();
    }

    public function shareBook(int $packetId): array
    {
        $query = $this->db->prepare("SELECT book_id FROM ay_red_packet WHERE id=? AND type='share'");
        $query->execute([$packetId]);
        return $this->book((int) $query->fetchColumn());
    }

    /** @return array{items:array,next:?int} */
    public function page(int $ucode, ?int $bookId, ?int $before): array
    {
        $sql = 'SELECT p.id,p.book_id,p.type,p.message,p.total_count,p.total_amount,p.remaining_count,p.created_at,
                c.title AS book_title,c.ico,c.scode,m.headpic,' . sh_public_nickname_sql('m') . ' AS nickname,
                r.amount AS claimed_amount,
                CASE WHEN r.amount IS NOT NULL THEN \'claimed\'
                     WHEN p.refunded_at IS NOT NULL THEN \'expired\'
                     WHEN p.remaining_count=0 THEN \'empty\'
                     WHEN p.expires_at<=CURRENT_TIMESTAMP(6) THEN \'expired\' ELSE \'open\' END AS state
            FROM ay_red_packet p JOIN ay_content c ON c.id=p.book_id AND c.status=1
            LEFT JOIN ay_member m ON m.ucode=CAST(p.ucode AS CHAR CHARACTER SET ascii) AND m.status=1
            LEFT JOIN ay_red_packet_claim r ON r.packet_id=p.id AND r.ucode=? WHERE 1=1';
        $params = [$ucode];
        if ($bookId !== null) {
            $sql .= ' AND p.book_id=?';
            $params[] = $bookId;
        }
        if ($before !== null) {
            $sql .= ' AND p.id<?';
            $params[] = $before;
        }
        $query = $this->db->prepare($sql . ' ORDER BY p.id DESC LIMIT ' . (self::PAGE_SIZE + 1));
        $query->execute($params);
        $items = $query->fetchAll();
        $next = null;
        if (count($items) > self::PAGE_SIZE) {
            array_pop($items);
            $next = (int) end($items)['id'];
        }
        foreach ($items as &$item) {
            $item['nickname'] = sh_public_nickname($item['nickname']);
            $item['avatar'] = sh_club_image_url((string) $item['headpic']);
            $item['cover'] = sh_club_image_url((string) $item['ico']);
            $item['book_title'] = sh_public_review_text($item['book_title']);
            $item['book_url'] = self::bookUrl((int) $item['book_id'], (int) $item['scode']);
        }
        return ['items' => $items, 'next' => $next];
    }

    /** 已退款本金不计入榜单。先按主键聚合，再取书名、头像等公开展示字段。 */
    public function ranking(string $rank): array
    {
        $books = $rank === 'books';
        $group = $books ? 'p.book_id' : 'p.ucode';
        $names = $books ? 'b.title AS name,b.ico AS image' : sh_public_nickname_sql('m') . ' AS name,m.headpic AS image';
        $join = $books ? 'ay_content b ON b.id=totals.id' : 'ay_member m ON m.ucode=CAST(totals.id AS CHAR CHARACTER SET ascii) AND m.status=1';
        $query = $this->db->query("SELECT totals.*, $names FROM (
                SELECT $group AS id, SUM(p.total_amount-p.refunded_amount) AS amount, COUNT(*) AS count
                FROM ay_red_packet p JOIN ay_content c ON c.id=p.book_id AND c.status=1
                GROUP BY $group HAVING amount>0
            ) totals JOIN $join ORDER BY totals.amount DESC,totals.id LIMIT 50");
        $items = $query->fetchAll();
        foreach ($items as &$item) {
            $item['name'] = $books ? sh_public_review_text($item['name']) : sh_public_nickname($item['name']);
            $item['image'] = sh_club_image_url((string) $item['image']);
            $item['url'] = $books ? '/redpacket.php?book_id=' . (int) $item['id'] : sh_club_profile_url((int) $item['id']);
        }
        return $items;
    }

    private static function bookUrl(int $id, int $scode): string
    {
        if (function_exists('is_mobile') && !is_mobile()) {
            return sh_club_book_url($id, $scode);
        }
        return rtrim(wapbase('all'), '/') . '/?pbcode/contents/' . $scode . '/' . $id . '.html';
    }
}
