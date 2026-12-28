<?php
namespace app\admin\controller\system;

use core\basic\Controller;

require_once ROOT_PATH . '/include/member/include/book-contract.fun.php';
require_once ROOT_PATH . '/include/member/include/admin-audit.fun.php';

class BookContractController extends Controller
{
    public function index()
    {
        global $dsql;
        $ucode = (int) session('ucode');
        if (!session('sid') || !$ucode) {
            location(url('/admin/Index/index'));
        }

        if (!$dsql->isExist("select 1 from information_schema.TABLES
            where TABLE_SCHEMA=database() and TABLE_NAME='ay_book_contract' and TABLE_TYPE='BASE TABLE'")) {
            header('Cache-Control: no-store');
            if (isset($_GET['download'])) {
                http_response_code(404);
                exit('合同不存在或无权访问');
            }
            http_response_code(503);
            $this->display('system/bookcontract-unavailable.html');
            return;
        }

        $type = isset($_GET['type']) ? (string) $_GET['type'] : 'signed';
        if (!in_array($type, array('signed', 'apply', 'unsigned', 'missing'), true)) {
            $type = 'signed';
        }
        $keyword = isset($_GET['key']) && is_string($_GET['key']) ? trim(strip_tags($_GET['key'])) : '';
        $keyword = preg_replace('/[\x00-\x1F\x7F]/u', '', $keyword);
        $keyword = mb_substr(is_string($keyword) ? $keyword : '', 0, 100, 'UTF-8');
        $keywordSql = addslashes($keyword);
        $titleFilter = $keyword !== '' ? " AND c.title LIKE '%$keywordSql%'" : '';
        $csrf = $this->csrfToken();
        $formcheck = (string) session('formcheck');
        $fullEditor = sh_admin_has_full_access();

        if (isset($_GET['download'])) {
            $contractId = isset($_GET['contract_id']) ? (int) $_GET['contract_id'] : 0;
            $record = $contractId ? $this->getRecord($contractId) : array();
            if (!$record || !in_array((string) $record['status'], array('signed', 'cancelled'), true) || !$this->canAccess($record, $ucode)) {
                http_response_code(404);
                exit('合同不存在或无权访问');
            }
            book_contract_stream_file((string) $record['contract_file']);
        }

        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $submittedToken = $_POST['book_contract_csrf'] ?? '';
            if (!is_string($submittedToken) || !hash_equals($csrf, $submittedToken)) {
                error('请求验证失败，请刷新页面后重试！', -1, 3);
            }
            $action = post('contract_action');
            $contractId = (int) post('contract_id', 'int');
            $bookId = (int) post('book_id', 'int');
            $auditRecord = $contractId > 0 ? $this->getRecord($contractId) : array();
            if ($action === 'start') {
                $result = book_contract_start($bookId, 'editor', $ucode, $fullEditor);
            } elseif ($action === 'approve') {
                $result = book_contract_agree($contractId, 'editor', $ucode, $fullEditor);
            } elseif ($action === 'reject') {
                $result = book_contract_reject($contractId, 'editor', $ucode, $fullEditor);
            } elseif ($action === 'cancel') {
                $result = book_contract_cancel($contractId, $ucode, $fullEditor);
            } elseif ($action === 'manual') {
                $record = $auditRecord;
                if (!$record || (string) $record['source'] !== 'legacy' || !$this->canAccess($record, $ucode)) {
                    $result = array('ok' => false, 'message' => '无权补充这份历史合同资料');
                } else {
                    $result = book_contract_update_legacy_fields($contractId, array(
                        'author_name' => $_POST['manual_author_name'] ?? '',
                        'pen_name' => $_POST['manual_pen_name'] ?? '',
                        'mobile' => $_POST['manual_mobile'] ?? '',
                        'qq' => $_POST['manual_qq'] ?? '',
                        'username' => $_POST['manual_username'] ?? ''
                    ));
                }
            } else {
                $result = array('ok' => false, 'message' => '操作无效');
            }
            $backType = isset($_POST['type']) ? (string) $_POST['type'] : $type;
            if (!in_array($backType, array('signed', 'apply', 'unsigned', 'missing'), true)) {
                $backType = 'signed';
            }
            $backKeyword = isset($_POST['key']) && is_string($_POST['key']) ? trim(strip_tags($_POST['key'])) : $keyword;
            $backKeyword = mb_substr($backKeyword, 0, 100, 'UTF-8');
            $backUrl = '?p=/BookContract/index&type=' . rawurlencode($backType)
                . ($backKeyword !== '' ? '&key=' . rawurlencode($backKeyword) : '');
            if (empty($result['ok'])) {
                error($result['message'] ?? '操作失败', $backUrl, 3);
            }
            if ($action === 'start') {
                $auditRecord = $this->getRecord((int) ($result['id'] ?? 0));
            }
            $contractActions = array(
                'start' => array('contract.requested_by_editor', '责编发起作品签约申请。', 'pending_author'),
                'approve' => array('contract.approved_by_editor', '责编确认作品签约申请。', !empty($result['signed']) ? 'signed' : 'pending_editor'),
                'reject' => array('contract.rejected_by_editor', '责编拒绝作品签约申请。', (string) ($result['status'] ?? '')),
                'cancel' => array('contract.cancelled_by_admin', '管理员取消作品签约状态。', (string) ($result['status'] ?? '')),
                'manual' => array('contract.legacy_profile_updated', '管理员补充历史合同资料并重新生成合同。', null),
            );
            if (isset($contractActions[$action])) {
                [$auditAction, $auditDescription, $auditStatus] = $contractActions[$action];
                $auditContractId = $action === 'start' ? (int) ($result['id'] ?? 0) : $contractId;
                $auditBookId = (int) ($auditRecord['book_id'] ?? ($action === 'start' ? $bookId : 0));
                $auditAuthorId = (int) ($auditRecord['author_uid'] ?? 0);
                if ($auditContractId > 0 && $auditBookId > 0) {
                    $auditEvent = array(
                        'action' => $auditAction,
                        'object_type' => 'book_contract',
                        'object_id' => (string) $auditContractId,
                        'object_label' => '作品签约记录',
                        'author_id' => $auditAuthorId > 0 ? (string) $auditAuthorId : '',
                        'book_id' => (string) $auditBookId,
                        'description' => $auditDescription,
                        'detail' => array('signed' => !empty($result['signed']), 'regenerated' => $action === 'manual'),
                    );
                    if ($action !== 'manual') {
                        $auditEvent['after'] = array('status' => $auditStatus);
                    }
                    \sh_admin_audit_append($auditEvent);
                }
            }
            $message = $action === 'start'
                ? '已向作者发起该作品签约，等待作者确认。'
                : ($action === 'manual'
                    ? '历史合同红字资料已补充，合同已重新生成。'
                    : (!empty($result['signed']) ? '双方已确认，合同已自动生成。' : '操作成功。'));
            success($message, $backUrl, 3);
        }

        $page = max(1, (int) (isset($_GET['page']) ? $_GET['page'] : 1));
        $pageSize = 50;
        $scope = $fullEditor ? '' : " AND (c.ucode=$ucode OR c.ucode=0)";
        if ($type === 'unsigned') {
            $where = "c.status=1 AND c.uid>4 $scope AND NOT EXISTS (SELECT 1 FROM ay_book_contract bc WHERE bc.book_id=c.id AND bc.status IN ('pending_editor','pending_author','signed')) $titleFilter";
            $countRow = $dsql->one("select count(*) as total from ay_content c where $where", 1);
            $total = (int) ($countRow['total'] ?? 0);
            $page = min($page, max(1, (int) ceil($total / $pageSize)));
            $offset = ($page - 1) * $pageSize;
            $rows = $dsql->all("select c.id as book_id,c.title,c.uid as author_uid,c.ucode as editor_ucode,c.create_time as created_at,m.username,m.nickname from ay_content c left join ay_member m on m.ucode=c.uid where $where order by c.id desc limit $offset,$pageSize", 1);
        } elseif ($type === 'missing') {
            $where = "bc.source='legacy' AND bc.status IN ('signed','cancelled') $scope $titleFilter";
            $allRows = (array) $dsql->all("select bc.id as contract_id,bc.book_id,bc.author_uid,bc.editor_ucode,bc.initiator_type,bc.status,bc.source,bc.created_at,bc.contract_no,bc.contract_file,bc.contract_data,c.title,c.ucode as book_editor,m.username,m.nickname from ay_book_contract bc inner join ay_content c on c.id=bc.book_id left join ay_member m on m.ucode=bc.author_uid where $where order by bc.id desc", 1);
            $matchingRows = array();
            foreach ($allRows as $row) {
                $snapshot = book_contract_decode_snapshot($row['contract_data'] ?? '');
                if (!empty($snapshot['missing_fields'])) {
                    $matchingRows[] = $row;
                }
            }
            $total = count($matchingRows);
            $page = min($page, max(1, (int) ceil($total / $pageSize)));
            $offset = ($page - 1) * $pageSize;
            $rows = array_slice($matchingRows, $offset, $pageSize);
            $countRow = array('total' => $total);
        } else {
            $statusFilter = $type === 'apply'
                ? "bc.status IN ('pending_editor','pending_author')"
                : "bc.status IN ('signed','cancelled')";
            $where = "$statusFilter $scope $titleFilter";
            $countRow = $dsql->one("select count(*) as total from ay_book_contract bc inner join ay_content c on c.id=bc.book_id where $where", 1);
            $total = (int) ($countRow['total'] ?? 0);
            $page = min($page, max(1, (int) ceil($total / $pageSize)));
            $offset = ($page - 1) * $pageSize;
            $rows = $dsql->all("select bc.id as contract_id,bc.book_id,bc.author_uid,bc.editor_ucode,bc.initiator_type,bc.status,bc.source,bc.created_at,bc.contract_no,bc.contract_file,bc.contract_data,c.title,c.ucode as book_editor,m.username,m.nickname from ay_book_contract bc inner join ay_content c on c.id=bc.book_id left join ay_member m on m.ucode=bc.author_uid where $where order by bc.id desc limit $offset,$pageSize", 1);
        }
        $total = (int) ($countRow['total'] ?? 0);
        $tabCounts = $this->tabCounts($ucode);
        $previewDate = date('Y-m-d');
        $this->assign('contract_type', $type);
        $this->assign('contract_keyword', $keyword);
        $this->assign('contract_tabs', $this->tabs($type, $tabCounts, $keyword));
        $this->assign('contract_rows', $this->renderRows((array) $rows, $type, $ucode, $csrf, $keyword, $formcheck, $previewDate));
        $this->assign('contract_pager', $this->pager($type, $page, (int) ceil($total / $pageSize), $keyword));
        $this->assign('contract_total', $total);
        $this->assign('contract_csrf', htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'));
        $this->assign('contract_admin', $fullEditor);
        $this->assign('contract_preview_html', $this->previewHtml(isset($_GET['preview_id']) ? (int) $_GET['preview_id'] : 0, $ucode, $previewDate));
        $this->assign('contract_manual_form', $this->manualForm(isset($_GET['manual_id']) ? (int) $_GET['manual_id'] : 0, $ucode, $csrf, $type, $keyword, $formcheck));
        $this->display('system/bookcontract.html');
    }

    private function csrfToken()
    {
        $token = session('book_contract_admin_csrf');
        if (!is_string($token) || strlen($token) < 32) {
            $token = bin2hex(random_bytes(32));
            session('book_contract_admin_csrf', $token);
        }
        return $token;
    }

    private function getRecord($contractId)
    {
        global $dsql;
        $contractId = (int) $contractId;
        return $dsql->one("select bc.*,c.ucode as book_editor from ay_book_contract bc inner join ay_content c on c.id=bc.book_id where bc.id=$contractId limit 1", 1);
    }

    private function canAccess($record, $ucode)
    {
        return sh_admin_has_full_access()
            || (int) ($record['book_editor'] ?? 0) === (int) $ucode
            || (int) ($record['book_editor'] ?? 0) === 0
            || (int) ($record['editor_ucode'] ?? 0) === (int) $ucode;
    }

    private function tabCounts($ucode)
    {
        global $dsql;
        $ucode = (int) $ucode;
        $scope = sh_admin_has_full_access() ? '' : " AND (c.ucode=$ucode OR c.ucode=0)";
        $signed = $dsql->one("select count(*) as total from ay_book_contract bc inner join ay_content c on c.id=bc.book_id where bc.status IN ('signed','cancelled') $scope", 1);
        $apply = $dsql->one("select count(*) as total from ay_book_contract bc inner join ay_content c on c.id=bc.book_id where bc.status IN ('pending_editor','pending_author') $scope", 1);
        $unsigned = $dsql->one("select count(*) as total from ay_content c where c.status=1 and c.uid>4 $scope and not exists (select 1 from ay_book_contract bc where bc.book_id=c.id and bc.status IN ('pending_editor','pending_author','signed'))", 1);
        $legacyRows = (array) $dsql->all("select bc.contract_data from ay_book_contract bc inner join ay_content c on c.id=bc.book_id where bc.source='legacy' and bc.status IN ('signed','cancelled') $scope", 1);
        $missing = 0;
        foreach ($legacyRows as $row) {
            $snapshot = book_contract_decode_snapshot($row['contract_data'] ?? '');
            if (!empty($snapshot['missing_fields'])) {
                $missing++;
            }
        }
        $unreviewed = $dsql->one("select count(*) as total from ay_content c where c.status=2 and c.uid>4 $scope", 1);
        $chapters = $dsql->one("select count(*) as total from ay_article a inner join ay_content c on c.id=a.id where a.status=2 $scope", 1);
        return array(
            'signed' => (int) ($signed['total'] ?? 0),
            'apply' => (int) ($apply['total'] ?? 0),
            'unsigned' => (int) ($unsigned['total'] ?? 0),
            'missing' => $missing,
            'unreviewed' => (int) ($unreviewed['total'] ?? 0),
            'chapters' => (int) ($chapters['total'] ?? 0)
        );
    }

    private function tabs($active, $counts, $keyword)
    {
        $querySuffix = $keyword !== '' ? '&key=' . rawurlencode($keyword) : '';
        $items = array(
            'signed' => array('签约', '?p=/BookContract/index&type=signed' . $querySuffix),
            'apply' => array('申请签约', '?p=/BookContract/index&type=apply' . $querySuffix),
            'unsigned' => array('未签约', '?p=/BookContract/index&type=unsigned' . $querySuffix),
            'missing' => array('缺少信息', '?p=/BookContract/index&type=missing' . $querySuffix),
            'unreviewed' => array('未审核', '?p=/Sort/index/mode/5' . $querySuffix),
            'chapters' => array('待审章节', '?p=/Sort/index/mode/6' . $querySuffix)
        );
        $html = '';
        foreach ($items as $key => $item) {
            $selected = $active === $key || ($key === 'unreviewed' && $active === 'unreviewed') || ($key === 'chapters' && $active === 'chapters');
            $class = $selected ? ' class="layui-this"' : '';
            $count = isset($counts[$key]) ? ' <span class="layui-badge layui-bg-gray">' . (int) $counts[$key] . '</span>' : '';
            $html .= '<li' . $class . '><a href="' . htmlspecialchars($item[1], ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($item[0], ENT_QUOTES, 'UTF-8') . $count . '</a></li>';
        }
        return $html;
    }

    private function renderRows($rows, $type, $ucode, $csrf, $keyword, $formcheck, $previewDate)
    {
        $html = '';
        $querySuffix = $keyword !== '' ? '&amp;key=' . rawurlencode($keyword) : '';
        foreach ($rows as $row) {
            $bookId = (int) ($row['book_id'] ?? 0);
            $contractId = (int) ($row['contract_id'] ?? 0);
            $title = htmlspecialchars((string) ($row['title'] ?? ''), ENT_QUOTES, 'UTF-8');
            $titleLink = '<a class="book-contract-title" href="?p=/Sort/index/id/' . $bookId . '" title="查看章节列表">' . $title . '</a>';
            $author = htmlspecialchars((string) (($row['nickname'] ?? '') ?: ($row['username'] ?? '作者')), ENT_QUOTES, 'UTF-8');
            $status = (string) ($row['status'] ?? '');
            $date = htmlspecialchars((string) ($row['created_at'] ?? ''), ENT_QUOTES, 'UTF-8');
            $contractNo = (string) ($row['contract_no'] ?? '');
            $isPreviewNumber = $type === 'apply' && $contractNo === '';
            if ($isPreviewNumber) {
                $contractNo = $this->previewNumber($row, $previewDate);
            }
            $numberHtml = htmlspecialchars($contractNo === '' ? '—' : $contractNo, ENT_QUOTES, 'UTF-8');
            $numberHtml = str_replace('-', '-<wbr>', $numberHtml);
            if ($isPreviewNumber) {
                $numberHtml .= '<small class="book-contract-number-note">预览</small>';
            }
            $snapshot = $type === 'unsigned' ? array() : book_contract_decode_snapshot($row['contract_data'] ?? '');
            $actions = '';
            if ($type === 'unsigned') {
                $actions .= $this->postButton('start', 0, $bookId, '发起签约', $type, $csrf, 'layui-btn-normal', $keyword, $formcheck);
            } else {
                $actions .= '<a class="layui-btn layui-btn-xs layui-btn-primary" href="?p=/BookContract/index&amp;type=' . rawurlencode($type) . '&amp;preview_id=' . $contractId . $querySuffix . '">合同预览</a>';
                if ($status === 'pending_editor') {
                    $actions .= $this->postButton('approve', $contractId, 0, '确认签约', $type, $csrf, 'layui-btn-normal', $keyword, $formcheck);
                    $actions .= $this->postButton('reject', $contractId, 0, '拒绝申请', $type, $csrf, 'layui-btn-danger', $keyword, $formcheck);
                } elseif ($status === 'signed' && sh_admin_has_full_access()) {
                    $actions .= $this->postButton('cancel', $contractId, 0, '取消签约状态', $type, $csrf, 'layui-btn-danger', $keyword, $formcheck);
                }
                if (in_array($status, array('signed', 'cancelled'), true) && !empty($row['contract_file'])) {
                    $actions .= '<a class="layui-btn layui-btn-xs" href="?p=/BookContract/index&amp;type=' . rawurlencode($type) . '&amp;download=1&amp;contract_id=' . $contractId . $querySuffix . '">下载合同</a>';
                }
                if ((string) ($row['source'] ?? '') === 'legacy' && !empty($snapshot['missing_fields'])) {
                    $actions .= '<a class="layui-btn layui-btn-xs layui-btn-primary" href="?p=/BookContract/index&amp;type=' . rawurlencode($type) . '&amp;manual_id=' . $contractId . $querySuffix . '#manual-fields">补填红字资料</a>';
                }
            }
            if ($type === 'apply' || $type === 'unsigned') {
                $actions .= '<a class="layui-btn layui-btn-xs layui-btn-primary" href="?p=/Sort/edit/id/' . $bookId . '">编辑信息</a>';
            }
            $statusText = $type === 'unsigned' ? '未签约' : $this->statusLabel($status);
            $missingCell = $type === 'missing'
                ? '<td>' . htmlspecialchars(implode('、', (array) ($snapshot['missing_fields'] ?? array())) ?: '—', ENT_QUOTES, 'UTF-8') . '</td>'
                : '';
            $html .= '<tr><td>' . $bookId . '</td><td>' . $titleLink . '</td><td>' . $author
                . '</td><td>' . htmlspecialchars($statusText, ENT_QUOTES, 'UTF-8') . '</td>' . $missingCell
                . '<td class="book-contract-number">' . $numberHtml . '</td><td>' . $date . '</td>'
                . '<td class="book-contract-actions-cell"><div class="book-contract-actions">' . $actions . '</div></td></tr>';
        }
        if ($html === '') {
            $html = '<tr><td colspan="' . ($type === 'missing' ? '8' : '7') . '" style="text-align:center;color:#999;padding:28px">暂无记录</td></tr>';
        }
        return $html;
    }

    private function postButton($action, $contractId, $bookId, $label, $type, $csrf, $class, $keyword, $formcheck)
    {
        $confirm = in_array($action, array('reject', 'cancel'), true)
            ? ' onclick="return confirm(\'' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '？\')"'
            : '';
        return '<form method="post" action="?p=/BookContract/index&amp;type=' . rawurlencode($type) . '">'
            . '<input type="hidden" name="book_contract_csrf" value="' . htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') . '">'
            . '<input type="hidden" name="formcheck" value="' . htmlspecialchars($formcheck, ENT_QUOTES, 'UTF-8') . '">'
            . '<input type="hidden" name="contract_action" value="' . htmlspecialchars($action, ENT_QUOTES, 'UTF-8') . '">'
            . '<input type="hidden" name="contract_id" value="' . (int) $contractId . '">'
            . '<input type="hidden" name="book_id" value="' . (int) $bookId . '">'
            . '<input type="hidden" name="type" value="' . htmlspecialchars($type, ENT_QUOTES, 'UTF-8') . '">'
            . '<input type="hidden" name="key" value="' . htmlspecialchars($keyword, ENT_QUOTES, 'UTF-8') . '">'
            . '<button type="submit" class="layui-btn layui-btn-xs ' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '"' . $confirm . '>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</button>'
            . '</form>';
    }

    private function statusLabel($status)
    {
        $labels = array(
            'pending_editor' => '等待编辑确认',
            'pending_author' => '等待作者确认',
            'signed' => '已签约',
            'cancelled' => '已取消',
            'rejected' => '未通过'
        );
        return $labels[$status] ?? '处理中';
    }

    private function pager($type, $page, $pages, $keyword)
    {
        if ($pages < 2) {
            return '';
        }
        $html = '<div class="book-contract-pager">';
        $start = max(1, $page - 3);
        $end = min($pages, $page + 3);
        if ($start > 1) {
            $html .= '<a href="?p=/BookContract/index&type=' . rawurlencode($type) . '&page=1' . ($keyword !== '' ? '&key=' . rawurlencode($keyword) : '') . '">1</a>';
        }
        for ($i = $start; $i <= $end; $i++) {
            $class = $i === $page ? ' class="active"' : '';
            $html .= '<a' . $class . ' href="?p=/BookContract/index&type=' . rawurlencode($type) . '&page=' . $i . ($keyword !== '' ? '&key=' . rawurlencode($keyword) : '') . '">' . $i . '</a>';
        }
        if ($end < $pages) {
            $html .= '<a href="?p=/BookContract/index&type=' . rawurlencode($type) . '&page=' . $pages . ($keyword !== '' ? '&key=' . rawurlencode($keyword) : '') . '">' . $pages . '</a>';
        }
        return $html . '</div>';
    }

    private function previewNumber($record, $date)
    {
        $contractNo = (string) ($record['contract_no'] ?? '');
        return $contractNo === '' ? (int) $record['book_id'] . '-' . str_replace('-', '', $date) : $contractNo;
    }

    private function previewHtml($contractId, $ucode, $previewDate)
    {
        if (!$contractId) {
            return '';
        }
        $record = $this->getRecord($contractId);
        if (!$record || !$this->canAccess($record, $ucode)) {
            return '';
        }
        if (!empty($record['contract_data'])) {
            $snapshot = book_contract_decode_snapshot($record['contract_data']);
        } else {
            $book = book_contract_book((int) $record['book_id']);
            $profile = book_contract_profile((int) $record['author_uid']);
            $snapshot = book_contract_snapshot(
                $book,
                $profile,
                $this->previewNumber($record, $previewDate),
                $previewDate,
                false
            );
        }
        return book_contract_preview_html($snapshot);
    }

    private function manualForm($contractId, $ucode, $csrf, $type, $keyword, $formcheck)
    {
        if (!$contractId) {
            return '';
        }
        $record = $this->getRecord($contractId);
        if (!$record || (string) $record['source'] !== 'legacy' || !$this->canAccess($record, $ucode)) {
            return '';
        }
        $snapshot = book_contract_decode_snapshot($record['contract_data'] ?? '');
        $profile = book_contract_profile((int) $record['author_uid']);
        $fields = array(
            'author_name' => array('作者真实姓名', $snapshot['author_name'] ?? ($profile['xingming'] ?? '')),
            'pen_name' => array('作者笔名', $snapshot['pen_name'] ?? ($profile['nickname'] ?? '')),
            'mobile' => array('手机号', $snapshot['mobile'] ?? ($profile['usermobile'] ?? '')),
            'qq' => array('QQ号', $snapshot['qq'] ?? ($profile['qq'] ?? '')),
            'username' => array('作者账号名', $snapshot['username'] ?? ($profile['username'] ?? ''))
        );
        $formType = $type === 'missing' ? 'missing' : 'signed';
        $html = '<section id="manual-fields" class="book-contract-manual"><h2>历史合同红字资料补填</h2>'
            . '<p>签约日期、合同编号、作品名称和作品 ID 由系统生成。请核实并补全作者资料；保存后会重新生成该历史合同。</p>'
            . '<form method="post" action="?p=/BookContract/index&type=' . $formType . '">'
            . '<input type="hidden" name="book_contract_csrf" value="' . htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') . '">'
            . '<input type="hidden" name="formcheck" value="' . htmlspecialchars($formcheck, ENT_QUOTES, 'UTF-8') . '">'
            . '<input type="hidden" name="contract_action" value="manual">'
            . '<input type="hidden" name="contract_id" value="' . (int) $contractId . '">'
            . '<input type="hidden" name="type" value="' . $formType . '">'
            . '<input type="hidden" name="key" value="' . htmlspecialchars($keyword, ENT_QUOTES, 'UTF-8') . '">'
            . '<div class="book-contract-manual-grid">';
        foreach ($fields as $name => $field) {
            $value = (string) $field[1];
            if ($value === '【请人工填写】') {
                $value = '';
            }
            $html .= '<label><span>' . htmlspecialchars($field[0], ENT_QUOTES, 'UTF-8') . '</span>'
                . '<input class="layui-input" type="text" name="manual_' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '" value="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '" maxlength="255" required></label>';
        }
        return $html . '</div><button type="submit" class="layui-btn layui-btn-normal">保存并重新生成合同</button></form></section>';
    }
}
