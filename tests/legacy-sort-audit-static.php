<?php
namespace core\basic {
    class Controller {}
    class Config {}
    class Model {}
}

namespace {
    // 只用内存假结果验证旧后台作品/章节审计快照；不连真实数据库或读取配置。
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }
    define('ROOT_PATH', dirname(__DIR__));
    require_once ROOT_PATH . '/apps/admin/controller/system/SortController.php';

    function legacy_sort_audit_check($condition, $message)
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    class LegacySortAuditFixtureResult
    {
        private $row;

        public function __construct($row)
        {
            $this->row = $row;
        }

        public function fetch_assoc()
        {
            $row = $this->row;
            $this->row = null;
            return $row;
        }

        public function free()
        {
        }
    }

    class LegacySortAuditFixtureDb
    {
        public $calls = array();
        public $fail = false;

        public function query($sql, $connection, $database, $throwOnError)
        {
            $this->calls[] = array($sql, $connection, $database, $throwOnError);
            if ($this->fail) {
                throw new RuntimeException('fixture database failure');
            }
            if (strpos($sql, 'from ay_article') !== false) {
                return new LegacySortAuditFixtureResult(array(
                    'book_id' => 42,
                    'xid' => 901,
                    'xtitle' => '章节标题',
                    'status' => 2,
                    'content' => '<p>章节正文摘要测试</p>',
                    'author_id' => 77,
                    'book_title' => '作品标题'
                ));
            }
            return new LegacySortAuditFixtureResult(array(
                'id' => 42,
                'uid' => 77,
                'title' => '作品标题',
                'author' => '作者名',
                'status' => 1,
                'scode' => 3,
                'filename' => 'work-42',
                'content' => '<p>作品正文摘要测试</p>'
            ));
        }
    }

    $db = new LegacySortAuditFixtureDb();
    $book = \app\admin\controller\system\sort_admin_audit_snapshot($db, 'book', 42);
    legacy_sort_audit_check($book['read_status'] === 'available', '作品快照读取状态错误。');
    legacy_sort_audit_check($book['snapshot']['book_id'] === '42', '作品 ID 未保留。');
    legacy_sort_audit_check($book['snapshot']['author_id'] === '77', '作品 uid 未映射到 author_id。');
    legacy_sort_audit_check($book['snapshot']['status'] === 1, '作品状态未保留。');
    legacy_sort_audit_check($book['snapshot']['body_summary']['sha256'] === hash('sha256', '<p>作品正文摘要测试</p>'), '作品正文摘要哈希错误。');
    legacy_sort_audit_check(!array_key_exists('content', $book['snapshot']), '快照不应保存完整正文。');
    legacy_sort_audit_check($db->calls[0][1] === 'master' && $db->calls[0][3] === true, '快照未通过主库显式可捕获读取。');

    $chapter = \app\admin\controller\system\sort_admin_audit_snapshot($db, 'chapter', 901);
    legacy_sort_audit_check($chapter['snapshot']['book_id'] === '42', '章节未保留所属作品 ID。');
    legacy_sort_audit_check($chapter['snapshot']['author_id'] === '77', '章节未保留所属作品 uid。');
    legacy_sort_audit_check($chapter['snapshot']['chapter_id'] === '901', '章节 ID 未保留。');
    legacy_sort_audit_check(!array_key_exists('content', $chapter['snapshot']), '章节快照不应保存完整正文。');

    $db->fail = true;
    $failed = \app\admin\controller\system\sort_admin_audit_snapshot($db, 'book', 42);
    legacy_sort_audit_check($failed['read_status'] === 'failed' && $failed['snapshot'] === null, '快照读取失败未明确标注。');

    $source = file_get_contents(ROOT_PATH . '/apps/admin/controller/system/SortController.php');
    foreach (array(
        'book.created', 'book.updated', 'book.deleted', 'book.status_changed',
        'chapter.created', 'chapter.updated', 'chapter.deleted', 'chapter.approved', 'chapter.withdrawn'
    ) as $action) {
        legacy_sort_audit_check(strpos($source, "'" . $action . "'") !== false, '缺少审计动作：' . $action);
    }

    echo "legacy sort audit static checks passed\n";
}
