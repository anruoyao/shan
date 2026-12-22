<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\home\model\ClubException;
use app\home\model\ClubModel;
use core\basic\Controller;

require_once ROOT_PATH . '/include/club.fun.php';

final class ClubModerationController extends Controller
{
    private const string ENTRY = '/admin.php?p=/ClubModeration/index';
    private const array TABS = ['reports' => '举报队列', 'topics' => '主题管理', 'replies' => '回复管理', 'logs' => '操作日志'];
    private const array REPORT_STATUSES = ['open' => '待处理', 'resolved' => '已处理', 'dismissed' => '已驳回', 'all' => '全部'];
    private const array CONTENT_STATUSES = ['all' => '全部', 'visible' => '可见', 'hidden' => '已隐藏', 'deleted' => '作者已删除'];
    private const array TARGETS = ['topic' => '主题', 'reply' => '回复'];
    private const array ACTIONS = [
        'resolve' => '标记已处理', 'dismiss' => '驳回举报', 'hide' => '隐藏内容', 'restore' => '恢复内容',
        'pin' => '置顶帖子', 'unpin' => '取消置顶', 'feature' => '加精帖子', 'unfeature' => '取消精华',
    ];

    public function index(): void
    {
        header('Cache-Control: private, no-store');
        header('Content-Type: text/html; charset=UTF-8');

        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        $view = $this->baseView();
        $filters = null;
        $selector = [];
        try {
            $model = sh_club_model();
            $adminId = $this->authorize($model);
            if ($method !== 'GET' && $method !== 'POST') {
                header('Allow: GET, POST');
                throw new ClubException('不支持该请求方式。', 405);
            }
            if ($method === 'POST') {
                $this->checkForm();
                $view['reason'] = $this->reasonDraft($_POST['reason'] ?? null);
            }
            if (!$model->ready()) {
                throw new ClubException('书友圈数据表尚未准备就绪，请先执行数据库升级。', 503);
            }
            $filters = $this->filters($_GET);
            $selector = $this->detailSelector($filters['tab'], $_GET);
            if ($method === 'POST') {
                try {
                    $this->submit($model, $adminId, $filters, $selector);
                } catch (ClubException $e) {
                    if ($e->getCode() === 403) {
                        throw $e;
                    }
                    // 处置失败后读取当前状态，不再次提交旧版本，也不丢弃理由。
                    $view['error'] = $e->getMessage();
                    http_response_code($e->getCode());
                }
            } elseif (($_GET['done'] ?? null) === '1') {
                $view['notice'] = '处置已提交，可在操作日志核对记录。';
            }

            $view = $this->loadView($model, $view, $filters, $selector);
        } catch (ClubException $e) {
            $view['error'] = $e->getMessage();
            http_response_code($e->getCode());
            if ($filters !== null) {
                $view['backUrl'] = $this->url($filters);
            }
        } catch (\Throwable $e) {
            // 不把 SQL、正文、理由或底层异常细节带入页面或日志。
            error_log('[club] moderation request failed: ' . $e::class);
            $view['error'] = '书友圈管理暂不可用，请稍后重试。';
            http_response_code(503);
            if ($filters !== null) {
                $view['backUrl'] = $this->url($filters);
            }
        }

        $this->assign('clubModeration', $view);
        $this->display('member/club/index.html');
    }

    private function authorize(ClubModel $model): int
    {
        // 框架在路由到本控制器前已执行 AdminController 的登录及权限检查。
        // 从主库按现有角色模型再次核对启用账号及独立 URL 权限，不采用旧 Session levels。
        $adminId = $this->positiveInt(session('id'));
        $ucode = $this->positiveInt(session('ucode'));
        $sid = session('sid');
        if ($adminId === null || $ucode === null || session('M') !== 'admin' || !is_string($sid)
            || !hash_equals(encrypt_string(session_id() . $adminId), $sid)) {
            header('Location: /admin.php?p=/Index/index', true, 302);
            exit;
        }
        if (!$model->adminHasModerationPermission($adminId, $ucode)) {
            throw new ClubException('当前后台账号不可用或没有书友圈治理权限。', 403);
        }
        return $adminId;
    }

    private function checkForm(): void
    {
        $expected = session('formcheck');
        $submitted = $_POST['formcheck'] ?? null;
        if (!is_string($expected) || $expected === '' || !is_string($submitted) || $submitted === ''
            || !hash_equals($expected, $submitted)) {
            throw new ClubException('表单提交校验失败，请刷新后重试。', 403);
        }
    }

    private function filters(array $query): array
    {
        $tab = $this->choice($query['tab'] ?? 'reports', self::TABS, '请选择正确的管理分类。');
        $statuses = $this->statuses($tab);
        $status = $this->choice($query['status'] ?? ($tab === 'reports' ? 'open' : 'all'), $statuses, '请选择正确的状态。');
        $targetType = $query['target_type'] ?? '';
        if ($targetType !== '') {
            $targetType = $this->choice($targetType, self::TARGETS, '请选择正确的对象类型。');
            if (($tab === 'topics' && $targetType !== 'topic') || ($tab === 'replies' && $targetType !== 'reply')) {
                throw new ClubException('对象类型与当前管理分类不一致。', 422);
            }
        }
        $page = $this->positiveInt($query['page'] ?? 1);
        if ($page === null || $page > intdiv(PHP_INT_MAX, 100)) {
            throw new ClubException('页码无效。', 422);
        }
        return [
            'tab' => $tab,
            'status' => $status,
            'target_type' => $targetType === '' ? null : $targetType,
            'target_id' => $this->optionalId($query['target_id'] ?? null, '目标 ID'),
            'page' => $page,
        ];
    }

    private function statuses(string $tab): array
    {
        return match ($tab) {
            'reports' => self::REPORT_STATUSES,
            'logs' => ['all' => '全部'],
            default => self::CONTENT_STATUSES,
        };
    }

    private function detailSelector(string $tab, array $query): array
    {
        $reportId = $this->optionalId($query['report_id'] ?? null, '举报 ID');
        $detailId = $this->optionalId($query['detail_id'] ?? null, '内容 ID');
        if ($reportId !== null && $tab === 'reports' && $detailId === null) {
            return ['report_id' => $reportId];
        }
        if ($detailId !== null && in_array($tab, ['topics', 'replies'], true) && $reportId === null) {
            return ['detail_id' => $detailId];
        }
        if ($reportId !== null || $detailId !== null) {
            throw new ClubException('详情与当前管理分类不一致。', 422);
        }
        return [];
    }

    private function submit(ClubModel $model, int $adminId, array &$filters, array &$selector): never
    {
        $returnFilters = $filters;
        $action = $this->choice($_POST['action'] ?? null, self::ACTIONS, '请选择正确的处置动作。');
        $type = $this->choice($_POST['target_type'] ?? null, self::TARGETS, '请选择正确的处置对象。');
        $targetId = $this->requiredId($_POST['target_id'] ?? null, '目标 ID');
        $reportId = $this->optionalId($_POST['report_id'] ?? null, '举报 ID');
        if (!$selector) {
            // 直接 POST 无详情参数时，按实际处置对象生成便于重试的详情。
            $tab = $reportId !== null ? 'reports' : ($type === 'topic' ? 'topics' : 'replies');
            if ($filters['tab'] !== $tab) {
                $filters = $this->filters(['tab' => $tab]);
            }
            $selector = $reportId !== null ? ['report_id' => $reportId] : ['detail_id' => $targetId];
        } elseif (($selector['report_id'] ?? null) !== $reportId
            || (isset($selector['detail_id']) && ($selector['detail_id'] !== $targetId
                || $type !== ($filters['tab'] === 'topics' ? 'topic' : 'reply')))) {
            throw new ClubException('处置对象与当前详情不一致，请刷新后重试。', 422);
        }
        if (in_array($action, ['resolve', 'dismiss'], true) && $reportId === null) {
            throw new ClubException('该处置动作需要举报编号。', 422);
        }
        if ($action === 'restore' && $reportId !== null) {
            throw new ClubException('请从内容管理恢复内容。', 422);
        }
        $version = in_array($action, ['hide', 'restore', 'pin', 'unpin', 'feature', 'unfeature'], true)
            ? $this->requiredId($_POST['version'] ?? null, '内容版本')
            : null;
        $reason = $_POST['reason'] ?? null;
        if (!is_string($reason) || strlen($reason) > 800 || !mb_check_encoding($reason, 'UTF-8')
            || preg_match('/[^\s\p{Z}\x{200B}\x{FEFF}]/u', $reason) !== 1 || mb_strlen($reason, 'UTF-8') > 200) {
            throw new ClubException('请填写 1～200 字的处理理由。', 422);
        }
        $model->moderate($adminId, $action, $type, $targetId, $version, $reportId, $reason);
        header('Location: ' . $this->url($returnFilters + ['done' => '1']), true, 303);
        exit;
    }

    private function loadView(ClubModel $model, array $view, array $filters, array $selector): array
    {
        $tab = $filters['tab'];
        $view['filters'] = $filters;
        $view['statuses'] = $this->statuses($tab);
        $view['backUrl'] = $this->url($filters);
        $view['resetUrl'] = $this->url(['tab' => $tab]);
        if ($selector) {
            $view['detail'] = $this->loadDetail($model, $filters, $selector);
            return $view;
        }

        $list = $model->moderationList($tab, $filters['status'], $filters['page'], $filters['target_type'], $filters['target_id']);
        foreach ($list['items'] as $row) {
            if ($tab === 'reports') {
                $row['detail_url'] = $this->url($filters + ['report_id' => $row['id']]);
            } elseif ($tab === 'topics' || $tab === 'replies') {
                $row['detail_url'] = $this->url($filters + ['detail_id' => $row['id']]);
            } else {
                $row['detail_url'] = $this->contentUrl((string) $row['target_type'], (int) $row['target_id']);
            }
            $view['items'][] = $row;
        }
        if ($filters['page'] > 1) {
            $view['prevUrl'] = $this->url(array_replace($filters, ['page' => $filters['page'] - 1]));
        }
        if ($list['hasMore']) {
            $view['nextUrl'] = $this->url(array_replace($filters, ['page' => $filters['page'] + 1]));
        }
        return $view;
    }

    private function loadDetail(ClubModel $model, array $filters, array $selector): array
    {
        $report = null;
        $reportId = $selector['report_id'] ?? null;
        if ($reportId !== null) {
            $report = $model->reportDetails($reportId);
            if ($report === null) {
                throw new ClubException('举报记录不存在。', 404);
            }
            $type = (string) $report['target_type'];
            $id = (int) $report['target_id'];
        } else {
            $type = $filters['tab'] === 'topics' ? 'topic' : 'reply';
            $id = $selector['detail_id'];
        }
        $target = $model->moderationTarget($type, $id);
        if ($target === null && $report === null) {
            throw new ClubException('内容记录不存在。', 404);
        }
        $status = $target['status'] ?? null;
        $actions = [];
        if ($report !== null) {
            if ($report['status'] === 'open' && $target !== null) {
                $actions = ['resolve', 'dismiss'];
                if ($status === 'visible') {
                    $actions[] = 'hide';
                }
            }
        } elseif ($status === 'visible') {
            $actions[] = 'hide';
            if ($type === 'topic') {
                $actions[] = (int) ($target['is_pinned'] ?? 0) === 1 ? 'unpin' : 'pin';
                $actions[] = (int) ($target['is_featured'] ?? 0) === 1 ? 'unfeature' : 'feature';
            }
        } elseif ($status === 'hidden' && ($type === 'topic' || ($target['topic_status'] ?? null) === 'visible')) {
            $actions[] = 'restore';
        }
        return [
            'type' => $type,
            'id' => $id,
            'report' => $report,
            'target' => $target,
            'actions' => $actions,
            'formUrl' => $this->url($filters + $selector),
            'historyUrl' => $this->url(['tab' => 'logs', 'target_type' => $type, 'target_id' => $id]),
            'contentUrl' => $report !== null && $target !== null ? $this->contentUrl($type, $id) : null,
            'topicUrl' => $type === 'reply' && !empty($target['topic_id'])
                ? $this->contentUrl('topic', (int) $target['topic_id']) : null,
        ];
    }

    private function baseView(): array
    {
        return [
            'filters' => null, 'statuses' => [], 'items' => [], 'detail' => null,
            'backUrl' => self::ENTRY, 'resetUrl' => self::ENTRY, 'prevUrl' => null, 'nextUrl' => null,
            'error' => '', 'notice' => '', 'reason' => '', 'tabs' => self::TABS,
            'reportStatuses' => self::REPORT_STATUSES, 'contentStatuses' => self::CONTENT_STATUSES,
            'targets' => self::TARGETS, 'actions' => self::ACTIONS, 'entry' => self::ENTRY,
            'reportReasons' => ClubModel::REPORT_REASONS,
        ];
    }

    private function url(array $query): string
    {
        return self::ENTRY . ($query ? '&' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
    }

    private function contentUrl(string $type, int $id): string
    {
        return $this->url(['tab' => $type === 'topic' ? 'topics' : 'replies', 'detail_id' => $id]);
    }

    private function positiveInt(mixed $value): ?int
    {
        $number = sh_club_positive_id($value);
        return $number > 0 ? $number : null;
    }

    private function requiredId(mixed $value, string $field): int
    {
        return $this->positiveInt($value) ?? throw new ClubException($field . '无效。', 422);
    }

    private function optionalId(mixed $value, string $field): ?int
    {
        return $value === null || $value === '' ? null : $this->requiredId($value, $field);
    }

    private function choice(mixed $value, array $choices, string $message): string
    {
        if (!is_string($value) || !isset($choices[$value])) {
            throw new ClubException($message, 422);
        }
        return $value;
    }

    private function reasonDraft(mixed $value): string
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8') ? mb_substr($value, 0, 200, 'UTF-8') : '';
    }
}
