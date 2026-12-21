<?php

function sh_purchase_full_coverage_sql(int $uid, int $id): string
{
    return "select case when min(coalesce(max_xid,0))=0 then 0 else max(max_xid) end as max_xid
        from ay_member_buy where uid=$uid and id=$id and xid=0";
}

function sh_purchase_chapter_where(int $uid, int $id, int $xid): string
{
    return "uid=$uid and id=$id and (xid=$xid or (xid=0 and (coalesce(max_xid,0)=0 or max_xid>=$xid)))";
}

// Calculate both the cost and the coverage watermark from one public chapter snapshot.
function sh_purchase_full_quote_sql(int $uid, int $id, int $free, int $covered): string
{
    $firstPaid = "select xid from ay_article where status=1 and id=$id order by xid asc limit $free,1";
    return "select max(a.xid) as max_xid, count(case when a.xid>$covered and a.xid>=($firstPaid)
        and not exists (select 1 from ay_member_buy b where b.uid=$uid and b.id=$id and b.xid=a.xid)
        then 1 end) as c from ay_article a where a.id=$id and a.status=1";
}

function sh_purchase_content(int $uid, string $dy, int $id, int $xid, bool $app = false): array
{
    global $dsql, $chapter_jb, $free_chapter, $vip_all;

    if ($uid <= 0 || $id <= 0 || $xid < 0 || !in_array($dy, array('jb', 'jf'), true)) {
        return array('status' => 'unavailable');
    }
    $row = static function (string $sql) use ($dsql) {
        return $dsql->query($sql, 'master', null, true)->fetch_assoc();
    };
    $write = static function (string $sql) use ($dsql) {
        return $dsql->amd($sql, null, true);
    };
    // All monetary purchase entry points share the primary connection's lock.
    // Include the database name so multiple sites on one server don't block each other.
    $lockName = "concat('shbook:buy:',sha1(concat(database(),':',$uid)))";
    $locked = $transaction = $refund = false;

    try {
        $locked = (int) $row("select get_lock($lockName,5) as acquired")['acquired'] === 1;
        if (!$locked) {
            return array('status' => 'retry');
        }
        $member = $row("select score,jinbi from ay_member where status=1 and ucode=$uid limit 1");
        if (!$member) {
            return array('status' => 'unavailable');
        }
        $receipt = array('balance' => (int) $member['jinbi'], 'score_balance' => (int) $member['score']);
        $book = $row("select title,jifen,gid,uid from ay_content where status=1 and id=$id limit 1");
        if (!$book) {
            return array('status' => 'missing_book');
        }

        $guard = "and exists (select 1 from ay_content where id=$id and status=1)";
        $free = max(0, (int) $free_chapter);
        if ($xid) {
            require_once __DIR__.'/chapter-publish.fun.php';
            $visibility = $app ? 'status=1' : 'status<>0 and '.sh_chapter_not_awaiting_publication_sql();
            $chapterWhere = "xid=$xid and id=$id and $visibility";
            if (!$row("select xid from ay_article where $chapterWhere limit 1")) {
                return array('status' => 'missing_chapter');
            }
            // Recheck visibility in the debit, not just in the preflight query.
            $guard .= " and exists (select 1 from ay_article where $chapterWhere)";
        }
        $paid = $app ? ((int) $book['gid'] > 0 || (string) $vip_all !== '') : ($book['gid'] || $vip_all);
        if (!$paid) {
            return $receipt + array('status' => 'free_book');
        }
        $maxXid = 0;
        if ($xid) {
            if ($row('select idx from ay_member_buy where '.sh_purchase_chapter_where($uid, $id, $xid).' limit 1')) {
                return $receipt + array('status' => 'already');
            }
            if ($app && (int) $row("select count(*) as c from ay_article where status=1 and id=$id and xid<=$xid")['c'] <= $free) {
                return $receipt + array('status' => 'free_chapter');
            }
            $count = 1;
        } else {
            $last = $row(sh_purchase_full_coverage_sql($uid, $id));
            $covered = (int) ($last['max_xid'] ?? 0);
            if (isset($last['max_xid']) && !$covered) {
                return $receipt + array('status' => 'already');
            }
            $quote = $row(sh_purchase_full_quote_sql($uid, $id, $free, $covered));
            $count = (int) $quote['c'];
            $maxXid = (int) $quote['max_xid'];
            if (!$count) {
                return $receipt + array('status' => 'already');
            }
        }

        $engines = $row("select count(*) as c from information_schema.tables where table_schema=database()
            and table_name in ('ay_member','ay_member_buy') and engine='InnoDB'");
        $atomic = (int) $engines['c'] === 2;
        if (($app && !$atomic) || (int) $row('select @@autocommit as enabled')['enabled'] !== 1) {
            return array('status' => 'retry');
        }

        $coinQuote = $count * (int) $chapter_jb;
        $bookScore = (int) $book['jifen'];
        $column = $dy === 'jb' ? 'jinbi' : 'score';
        $cost = $dy === 'jb' ? $coinQuote : $bookScore;
        if ($cost <= 0 || !is_int($cost) || $cost > (int) $member[$column]) {
            return $receipt + array('status' => 'insufficient', 'jinbi_cost' => $coinQuote);
        }
        if ($atomic) {
            $dsql->query('START TRANSACTION', 'master', null, true);
            $transaction = true;
        }
        if ($write("update ay_member set $column=$column-$cost where ucode=$uid and status=1 and $column>=$cost $guard limit 1") !== 1) {
            return $receipt + array('status' => 'insufficient', 'jinbi_cost' => $coinQuote);
        }
        $refund = !$atomic;
        $time = get_datetime();
        $lx = $dy === 'jb' ? 1 : 0;
        if ($write("insert into ay_member_buy (uid,id,xid,jz,lx,create_time,max_xid) values ($uid,$id,$xid,$cost,$lx,'$time',$maxXid)") !== 1) {
            return array('status' => 'retry');
        }
        $refund = false;
        $buyIdx = $dsql->insertId();
        if ($transaction) {
            $dsql->query('COMMIT', 'master', null, true);
            $transaction = false;
        }

        // Post-purchase bookkeeping cannot turn a committed purchase into a failure.
        $receipt[$dy === 'jb' ? 'balance' : 'score_balance'] -= $cost;
        try {
            if ($lx) {
                sh_purchase_credit_author($dsql, $write, $buyIdx, $id, $uid, (int) $book['uid'], $cost, $time);
                $firstPaid = !$xid || (int) ($row("select xid from ay_article where status=1 and id=$id order by xid asc limit $free,1")['xid'] ?? 0) === $xid;
                $write("update ay_content set num_dy=num_dy+$count" . ($firstPaid ? ',num_dy_first=num_dy_first+1' : '') . " where id=$id limit 1");
            }
            $fresh = $row("select score,jinbi from ay_member where ucode=$uid limit 1");
            $receipt = array('balance' => (int) $fresh['jinbi'], 'score_balance' => (int) $fresh['score']);
        } catch (Throwable $error) {
            error_log("订阅购买后续记录失败，流水编号：$buyIdx，错误码：" . $error->getCode());
        }
        return $receipt + array('status' => 'purchased', 'title' => $book['title'], 'time' => $time,
            'coin_quote' => $coinQuote, 'book_score' => $bookScore,
            'jinbi_cost' => $lx ? $cost : 0, 'score_cost' => $lx ? 0 : $cost);
    } catch (Throwable $error) {
        error_log('订阅处理失败，错误码：' . $error->getCode());
        return array('status' => 'retry');
    } finally {
        try {
            if ($transaction) {
                $dsql->query('ROLLBACK', 'master', null, true);
            } elseif ($refund && $write("update ay_member set $column=$column+$cost where ucode=$uid limit 1") !== 1) {
                throw new RuntimeException('Legacy subscription refund changed no rows');
            }
        } catch (Throwable $error) {
            error_log("订阅回退失败，用户：$uid，作品：$id，章节：$xid，错误码：" . $error->getCode());
        } finally {
            if ($locked) {
                try {
                    $row("select release_lock($lockName)");
                } catch (Throwable $error) {
                    error_log('释放订阅锁失败，错误码：' . $error->getCode());
                }
            }
        }
    }
}

function sh_purchase_credit_author($dsql, callable $write, int $buyIdx, int $id, int $uid, int $author, int $cost, string $time): void
{
    global $vip_to_author, $rmb2jinbi;

    if (!$author) {
        return;
    }
    $coins = max(0, (int) ceil($cost * (float) rtrim((string) $vip_to_author, '%') / 100));
    if ($coins) {
        $write("update ay_member set jinbi=jinbi+$coins where ucode=$author limit 1");
    }
    require_once __DIR__.'/gf/monthly.php';
    gf_monthly_record_subscription($dsql, $buyIdx, $id, $author, $cost, $rmb2jinbi, $time, $uid);
}
