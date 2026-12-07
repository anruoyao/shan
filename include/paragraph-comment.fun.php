<?php

// idx 为 INT UNSIGNED，最高位标记删除，保留原段落序号、时间和回复关联。
const SH_PARAGRAPH_COMMENT_DELETED_BIT = 2147483648;

function sh_paragraph_comment_visible_sql($alias = '')
{
    $prefix = $alias === '' ? '' : $alias . '.';
    return $prefix . 'idx < ' . SH_PARAGRAPH_COMMENT_DELETED_BIT
        . " and {$prefix}update_time >= '1000-01-01'";
}
