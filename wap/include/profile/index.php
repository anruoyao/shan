<?php
require_once dirname(__DIR__) . '/reader-ui.fun.php';
$sh_reader_type = $path[2] ?? 'user';
$sh_reader_id = $path[3] ?? 0;
$sh_reader_profile = sh_reader_profile($sh_reader_type, $sh_reader_id);
$template = 'profile.html';
require dirname(__DIR__, 2) . '/template/profile.html';
