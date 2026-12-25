<?php
if(!isset($dsql)){
	define('IS_INDEX',true);
	define('URL_BIND','pbcode');
	define('PB_FILE',$_SERVER['SCRIPT_FILENAME']);
	require_once('core/start.php');
}
require_once __DIR__.'/include/chapter-publish-job.php';
$job = new ShChapterPublishJobDatabase();
$published = sh_chapter_run_publish_job($job, get_datetime());
$autocommit = $published && $job->publicationWritesWereAutocommitted();
unset($job); // Preserve the legacy connection's destructor/commit boundary before output.
if ($published) {
    require_once __DIR__.'/include/chapter-publish-audit.php';
    sh_chapter_audit_publications($published, $autocommit);
}
echo $published?'成功发布：'.implode(',',$published):'暂无内容';
