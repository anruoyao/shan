<?php
if(!isset($dsql)){
	define('IS_INDEX',true);
	define('URL_BIND','pbcode');
	define('PB_FILE',$_SERVER['SCRIPT_FILENAME']);
	require_once('core/start.php');
}
require_once __DIR__.'/include/chapter-publish-job.php';
$published=sh_chapter_run_publish_job(new ShChapterPublishJobDatabase(),get_datetime());
echo $published?'成功发布：'.implode(',',$published):'暂无内容';
