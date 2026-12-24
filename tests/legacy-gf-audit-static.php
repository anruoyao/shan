<?php
namespace core\basic {
    class Controller {}
    class Config {}
    class Model {}
}

namespace {
    use function app\admin\controller\system\sort_admin_audit_gf_amount;
    use function app\admin\controller\system\sort_admin_audit_gf_gross_amount;
    use function app\admin\controller\system\sort_admin_audit_gf_fen_amount;
    use function app\admin\controller\system\sort_admin_audit_gf_snapshot;
    use function app\admin\controller\system\sort_admin_audit_gf_event;
    use function app\admin\controller\system\sort_admin_audit_gf_confirmed;
    use function app\admin\controller\system\sort_admin_audit_gf_qd_matches;
    use function app\admin\controller\system\sort_admin_audit_flag_value;

    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }
    define('ROOT_PATH', dirname(__DIR__));
    function escape_string($value) { return addslashes((string) $value); }
    require_once ROOT_PATH . '/include/gf/monthly.php';
    require_once ROOT_PATH . '/apps/admin/controller/system/SortController.php';

    function legacy_gf_audit_check($condition, $message)
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    class LegacyGfAuditFixtureResult
    {
        private $row;
        public function __construct($row) { $this->row = $row; }
        public function fetch_assoc() { $row = $this->row; $this->row = null; return $row; }
        public function free() {}
    }

    class LegacyGfAuditFixtureDb
    {
        public $calls = array();
        public $row;
        public function __construct($row) { $this->row = $row; }
        public function query($sql, $connection, $database, $throwOnError)
        {
            $this->calls[] = array($sql, $connection, $database, $throwOnError);
            return new LegacyGfAuditFixtureResult($this->row);
        }
    }

    legacy_gf_audit_check(sort_admin_audit_gf_amount('1,234.50') === '1234.50', 'legacy 金额应规范化并移除千分位。');
    legacy_gf_audit_check(sort_admin_audit_gf_amount('not-a-money-value') === null, '任意文本不得进入稿费快照。');
    legacy_gf_audit_check(sort_admin_audit_gf_amount('12.345') === null, '超过两位小数的金额应被拒绝。');
    legacy_gf_audit_check(sort_admin_audit_gf_fen_amount('12345') === '123.45', '分单位应正确转为金额。');
    legacy_gf_audit_check(sort_admin_audit_gf_gross_amount('999.25000000') === '999.25000000', '月度收入快照应保留至多八位小数。');
    legacy_gf_audit_check(sort_admin_audit_gf_gross_amount('999.250000001') === null, '超精度月度收入应被拒绝。');

    $monthlyDb = new LegacyGfAuditFixtureDb(array(
        'idx' => 8,
        'book_id' => 42,
        'author_uid' => 77,
        'period' => '2026-11',
        'gross_rmb' => '999.25000000',
        'dy_calculated_fen' => 10125,
        'dy_fen' => 11000,
        'qd_fen' => null,
        'dy_manual' => 0,
        'qd_manual' => 0,
        'channel_enabled' => 1,
        'formula_version' => 'site-revenue-v2',
        'update_time' => '2026-11-15 13:00:00'
    ));
    $monthly = sort_admin_audit_gf_snapshot($monthlyDb, 'monthly', 42, '2026-11');
    legacy_gf_audit_check($monthly['read_status'] === 'available', '月度快照应可读取。');
    legacy_gf_audit_check($monthly['snapshot']['book_id'] === '42' && $monthly['snapshot']['author_id'] === '77', '月度快照应保留作品和作者 ID。');
    legacy_gf_audit_check($monthly['snapshot']['gross_rmb'] === '999.25000000', '月度快照应保留规范化金额。');
    legacy_gf_audit_check($monthly['snapshot']['dy'] === '110.00' && $monthly['snapshot']['qd'] === null, '月度稿费和 NULL 渠道金额应正确表示。');
    legacy_gf_audit_check($monthlyDb->calls[0][1] === 'master' && $monthlyDb->calls[0][3] === true, '月度快照必须走主库可捕获读取。');
    legacy_gf_audit_check(strpos($monthlyDb->calls[0][0], 'c.uid=s.author_uid') !== false, '手工更新只读当前归属作者的记录。');
    $allOwners = sort_admin_audit_gf_snapshot($monthlyDb, 'monthly', 42, '2026-11', true);
    legacy_gf_audit_check($allOwners['snapshot'][8] === $monthly['snapshot'] && strpos($monthlyDb->calls[1][0], 'c.uid=s.author_uid') === false, '重算必须按记录编号比对，包括历史归属作者。');
    $same = $monthly;
    $same['snapshot']['update_time'] = '2026-11-15 13:01:00';
    legacy_gf_audit_check(!sort_admin_audit_gf_confirmed('royalty.monthly.manual_saved', $monthly, $same), '仅更新时间变化不算改稿费。');
    $manual = $same;
    $manual['snapshot']['dy_manual'] = 1;
    legacy_gf_audit_check(sort_admin_audit_gf_confirmed('royalty.monthly.manual_saved', $monthly, $manual), '金额相同但改为手工须记录。');
    $wrongOwner = $manual;
    $wrongOwner['snapshot']['author_id'] = '78';
    legacy_gf_audit_check(!sort_admin_audit_gf_confirmed('royalty.monthly.manual_saved', $monthly, $wrongOwner), '不得拼接两个作者的前后快照。');
    $channelSaved = $monthly;
    $channelSaved['snapshot']['qd'] = '0.00';
    $channelSaved['snapshot']['qd_manual'] = 1;
    legacy_gf_audit_check(sort_admin_audit_gf_qd_matches($channelSaved, 0) && !sort_admin_audit_gf_qd_matches($channelSaved, null), '账单 0 元和清空待填写不能视为相同。');
    legacy_gf_audit_check(sort_admin_audit_gf_confirmed('royalty.monthly.channel_bill_saved', $monthly, $channelSaved), '批量写入 0 元亦须检测到账单变化。');
    legacy_gf_audit_check(!sort_admin_audit_gf_confirmed('royalty.monthly.channel_bill_saved', $channelSaved, $channelSaved), '一致的目标值不证明这次保存成功。');
    legacy_gf_audit_check(sort_admin_audit_flag_value('zt', ',3,2,3,') === array('2','3') && sort_admin_audit_flag_value('zt', ',2,secret,') === null, '专题快照只接受规范化 ID，不保存任意文本。');

    $legacyDb = new LegacyGfAuditFixtureDb(array(
        'idx' => 17,
        'id' => 42,
        'author_uid' => 77,
        'yf' => '2026-10',
        'je' => '1,234.50',
        'dy' => '100.00',
        'qd' => '200.25',
        'mc' => 'fixture-secret-not-for-audit',
        'pt' => 'fixture-private-provider'
    ));
    $legacy = sort_admin_audit_gf_snapshot($legacyDb, 'legacy', 42, 17);
    legacy_gf_audit_check($legacy['read_status'] === 'available', '传统 ay_gf 快照应可读取。');
    legacy_gf_audit_check($legacy['snapshot']['record_id'] === '17' && $legacy['snapshot']['period'] === '2026-10', '传统稿费快照应保留记录 ID 和月份。');
    legacy_gf_audit_check($legacy['snapshot']['je'] === '1234.50' && $legacy['snapshot']['qd'] === '200.25', '传统快照应只含规范化金额。');
    legacy_gf_audit_check(strpos($legacyDb->calls[0][0], 'g.author_uid') !== false && strpos($legacyDb->calls[0][0], 'g.mc') === false && strpos($legacyDb->calls[0][0], 'g.pt') === false, '历史归属来自稿费行，查询不得读取备注类字段。');
    $missing = array('read_status' => 'missing', 'snapshot' => null);
    $failed = array('read_status' => 'failed', 'snapshot' => null);
    legacy_gf_audit_check(sort_admin_audit_gf_confirmed('royalty.legacy.deleted', $legacy, $missing, 1), '受影响且证实消失才是已删。');
    legacy_gf_audit_check(!sort_admin_audit_gf_confirmed('royalty.legacy.deleted', $legacy, $failed, 1) && !sort_admin_audit_gf_confirmed('royalty.legacy.deleted', $legacy, $legacy, 1), '查询失败或仍存在不能写成功删除。');
    legacy_gf_audit_check(!sort_admin_audit_gf_confirmed('royalty.legacy.updated', $failed, $legacy, 1) && !sort_admin_audit_gf_confirmed('royalty.legacy.updated', $legacy, $legacy, 0), '编辑前读不到或零影响行不能写成功。');

    $event = sort_admin_audit_gf_event(
        'royalty.legacy.updated', 'legacy', 42, '17',
        $legacy,
        array('read_status' => 'available', 'snapshot' => array('record_id' => '17', 'book_id' => '42', 'author_id' => '77', 'period' => '2026-10', 'je' => '1234.50', 'dy' => '100.00', 'qd' => '250.00')),
        '后台修改作品历史稿费记录。'
    );
    legacy_gf_audit_check($event['book_id'] === '42' && $event['author_id'] === '77', '事件应能按作品和作者查询。');
    legacy_gf_audit_check($event['before']['qd'] === '200.25' && $event['after']['qd'] === '250.00', '事件应保留修改前后金额。');
    $encoded = json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    legacy_gf_audit_check(strpos($encoded, 'password') === false && strpos($encoded, 'secret') === false, '稿费审计事件不应包含凭据字段。');

    $source = file_get_contents(ROOT_PATH . '/apps/admin/controller/system/SortController.php');
    foreach (array(
        'royalty.monthly.recalculated',
        'royalty.monthly.manual_saved',
        'royalty.monthly.channel_bill_saved',
        'royalty.monthly.manual_reset',
        'royalty.legacy.added',
        'royalty.legacy.updated',
        'royalty.legacy.deleted',
        'book.top_changed',
        'book.recommendation_changed',
        'book.headline_changed',
        'book.topic_membership_changed'
    ) as $action) {
        legacy_gf_audit_check(strpos($source, "'" . $action . "'") !== false, '缺少稿费审计动作：' . $action);
    }
    // Channel distribution handlers are intentionally outside this audit-only task.
    legacy_gf_audit_check(strpos($source, 'public function sq()') !== false && strpos($source, 'public function duo()') !== false, '受保护的渠道分发方法不应被删除或重命名。');

    echo "legacy gf audit static checks passed\n";
}
