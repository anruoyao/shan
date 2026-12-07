<?php

function sh_paragraph_report_reasons()
{
    return array(
        'spam' => '广告或垃圾信息',
        'abuse' => '辱骂或骚扰',
        'inappropriate' => '不当内容',
        'spoiler' => '剧透',
        'other' => '其他'
    );
}

function sh_paragraph_report_ready($dsql, $connection = 'slave')
{
    $result = $dsql->query("select 1 from information_schema.TABLES
        where TABLE_SCHEMA=database() and TABLE_NAME='ay_member_xidcmt_report' and TABLE_TYPE='BASE TABLE'", $connection);
    $ready = (bool) $result->fetch_row();
    $result->free();
    return $ready;
}
