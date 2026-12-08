<?php

// idx 为 INT UNSIGNED，最高位标记删除，保留原段落序号、时间和回复关联。
const SH_PARAGRAPH_COMMENT_DELETED_BIT = 2147483648;

function sh_paragraph_comment_visible_sql($alias = '')
{
    $prefix = $alias === '' ? '' : $alias . '.';
    return $prefix . 'idx < ' . SH_PARAGRAPH_COMMENT_DELETED_BIT
        . " and {$prefix}update_time >= '1000-01-01'";
}

function sh_recent_own_paragraph_comments($dsql, $bookId, $memberCode)
{
    $bookId = (int) $bookId;
    $memberCode = (int) $memberCode;
    if (!$bookId || !$memberCode) {
        return array();
    }
    $visible = sh_paragraph_comment_visible_sql('c');
    return (array) $dsql->all("select c.xid, c.idx, c.comment, ay_article.xtitle
        from ay_member_xidcmt c join ay_article on ay_article.xid=c.xid
        where c.uid=$memberCode and ay_article.id=$bookId and ay_article.status=1 and $visible
        order by c.id desc limit 5", 1);
}

// PC 阅读器使用正文标记定位段落，无缝换章时也保留每段所属章节。
function sh_pc_paragraph_comment_markers($content, $xid, $dsql)
{
    if (strpos($content, '<p>') === false) {
        return $content;
    }
    $xid = (int) $xid;
    $visible = sh_paragraph_comment_visible_sql();
    $counts = array();
    foreach ((array) $dsql->all("select idx, count(*) as total from ay_member_xidcmt where xid=$xid and $visible group by idx", 1) as $row) {
        $counts[$row['idx']] = (int) $row['total'];
    }
    $index = 0;
    return preg_replace_callback('/<p>/', function () use ($xid, $counts, &$index) {
        $index++;
        $count = $counts[$index] ?? 0;
        return '<p data-comment-chapter="' . $xid . '" data-comment-paragraph="' . $index . '" data-comment-count="' . $count . '">';
    }, $content);
}
