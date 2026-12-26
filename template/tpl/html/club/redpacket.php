<?php
declare(strict_types=1);

defined('ROOT_PATH') || exit;

['book' => $book, 'items' => $items, 'rank' => $rank, 'rules' => $rules, 'error' => $error,
    'csrf' => $csrf, 'loginUrl' => $loginUrl, 'canShare' => $canShare,
    'startUrl' => $startUrl, 'nextUrl' => $nextUrl] = $data;
require ROOT_PATH . '/template/tpl/html/redpacket/list.php';
