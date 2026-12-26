<?php
/**
 * App 原生客户端 API 入口（Flutter）
 *
 * 说明：
 * 1. 本目录为新增文件，不修改 api/list.php、api/book.php、api/chapter.php、
 *    api/article.php 及 api/hy/* 等渠道分发接口。
 * 2. 访问示例：/api/v1/index.php?r=home
 * 3. 统一返回 {code, msg, data}，code=0 表示成功。
 */
if (!isset($dsql)) {
    define('IS_INDEX', true);
    define('URL_BIND', 'pbcode');
    define('PB_FILE', $_SERVER['SCRIPT_FILENAME']);
    require_once(dirname(__DIR__, 2) . '/core/start.php');
}

require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/app/auth.php';
require_once __DIR__ . '/app/content.php';
require_once __DIR__ . '/app/book_reviews.php';
require_once __DIR__ . '/app/club.php';
require_once __DIR__ . '/app/redpacket.php';
require_once __DIR__ . '/app/member_profile.php';
require_once __DIR__ . '/app/public_profile.php';
require_once __DIR__ . '/app/author.php';
require_once __DIR__ . '/app/author_drafts.php';
require_once __DIR__ . '/app/author_insights.php';
require_once __DIR__ . '/app/messages.php';
require_once __DIR__ . '/app/paragraph_comments.php';
require_once __DIR__ . '/app/user.php';
require_once __DIR__ . '/app/reading-progress.php';
require_once __DIR__ . '/app/score-tickets.php';
require_once __DIR__ . '/app/pay.php';
require_once __DIR__ . '/app/update.php';

app_api_dispatch();
