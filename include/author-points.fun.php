<?php

// 只读取正式稿费记录。金额以分累计，最后再取整为稿费分。
function author_fee_points_data($uid = 0)
{
    global $dsql;
    $uid = max(0, (int) $uid);
    $total = $yearTotal = 0;
    $year = date('Y');
    if ($uid) {
        $rows = $dsql->all("select g.je,g.yf from ay_gf g inner join ay_content c on g.id=c.id where c.uid=$uid", 1);
        foreach ((array) $rows as $row) {
            $fen = (int) round((float) str_replace(',', '', $row['je']) * 100);
            $total += $fen;
            if (preg_match('/^\s*' . $year . '(?:年|-)/', $row['yf'])) {
                $yearTotal += $fen;
            }
        }
    }
    return array('total' => max(0, intdiv($total, 100)), 'year' => max(0, intdiv($yearTotal, 100)));
}

function author_fee_level($points, $sign)
{
    if ((int) $sign !== 3) return 0;
    foreach (array(50000 => 5, 30000 => 4, 10000 => 3, 5000 => 2) as $threshold => $level) {
        if ($points >= $threshold) return $level;
    }
    return 1;
}
