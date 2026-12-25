<?php
declare(strict_types=1);

namespace Shan\AdminV2;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

final class App
{
    private Audit $audit;
    private Rbac $rbac;
    private Auth $auth;
    private LegacyReadModel $legacy;
    private Archive $archive;
    private AdminAccounts $accounts;
    private AuthorStatus $authorStatus;
    private BookDisplay $bookDisplay;
    private ?array $user = null;

    public function __construct(private PDO $db, ?PDO $legacyDb = null)
    {
        $this->audit = new Audit($db);
        $this->rbac = new Rbac($db, $this->audit);
        $this->auth = new Auth($db, $this->audit, $this->rbac);
        $this->legacy = new LegacyReadModel($legacyDb, $this->rbac);
        $this->archive = new Archive($db);
        $this->accounts = new AdminAccounts($db, $this->rbac, $this->audit);
        $this->authorStatus = new AuthorStatus($db, $this->rbac, $this->audit);
        $this->bookDisplay = new BookDisplay($db, $this->rbac, $this->audit);
    }

    public function run(): never
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        $requestId = (string) ($_SERVER['HTTP_X_REQUEST_ID'] ?? '');
        if (!preg_match('/\A[a-zA-Z0-9_-]{8,32}\z/D', $requestId)) {
            $requestId = bin2hex(random_bytes(16));
        }
        $_SERVER['HTTP_X_REQUEST_ID'] = $requestId;
        header('X-Request-ID: ' . $requestId);

        try {
            $this->cors();
            $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
            if ($method === 'OPTIONS') {
                http_response_code(204);
                exit;
            }
            $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
            $prefix = '/api/v2/admin';
            if (!str_starts_with($path, $prefix)) {
                throw new HttpException(404, '接口不存在。');
            }
            $path = '/' . trim(substr($path, strlen($prefix)), '/');
            if ($path === '//') {
                $path = '/';
            }
            if ($method === 'POST' && $path === '/auth/login') {
                $body = $this->body();
                $data = $this->auth->login((string) ($body['userName'] ?? ''), (string) ($body['password'] ?? ''));
                $this->respond(200, '登录成功。', $data);
            }

            $this->user = $this->auth->authenticate();
            if ($method === 'GET' && $path === '/me') {
                $this->respond(200, 'success', $this->auth->profile($this->user));
            }
            if ($method === 'POST' && $path === '/auth/logout') {
                $this->auth->logout($this->user);
                $this->respond(200, '已安全退出。', ['loggedOut' => true]);
            }
            if ($method === 'GET' && $path === '/menus') {
                $this->respond(200, 'success', $this->menus((int) $this->user['id']));
            }
            if ($method === 'GET' && $path === '/dashboard') {
                $this->rbac->requirePermission($this->user, 'dashboard.read');
                $this->respond(200, 'success', $this->dashboard());
            }
            if ($method === 'GET' && $path === '/audit') {
                $this->rbac->requirePermission($this->user, 'audit.read');
                $this->respond(200, 'success', $this->auditPage());
            }
            if ($method === 'GET' && $path === '/channel-audit') {
                $this->rbac->requirePermission($this->user, 'audit.channel.read');
                $this->respond(200, 'success', $this->channelAuditPage());
            }
            if ($method === 'GET' && $path === '/archives') {
                $this->rbac->requirePermission($this->user, 'audit.archive.read');
                $rows = $this->db->query(
                    'SELECT id, period_start, period_end, event_count, file_name, sha256, created_at
                     FROM ay_v2_audit_archives ORDER BY period_end DESC, id DESC LIMIT 100'
                )->fetchAll();
                foreach ($rows as &$row) {
                    $row['id'] = (int) $row['id'];
                    $row['event_count'] = (int) $row['event_count'];
                    foreach (['period_start', 'period_end', 'created_at'] as $field) {
                        $row[$field] = $this->isoTime((string) $row[$field]);
                    }
                }
                unset($row);
                $this->respond(200, 'success', $rows);
            }
            if ($method === 'GET' && preg_match('/\A\/archives\/([1-9][0-9]*)\/download\z/D', $path, $match)) {
                $this->rbac->requirePermission($this->user, 'audit.archive.read');
                if (!$this->rbac->isSuperAdmin((int) $this->user['id'])) {
                    throw new HttpException(403, '包含完整审计事件的归档只允许超级管理员下载。');
                }
                $file = $this->archive->fileForDownload((int) $match[1]);
                $this->audit->append([
                    'actor_type' => 'admin', 'actor_id' => (string) $this->user['id'], 'actor_label' => $this->user['display_name'],
                    'actor_roles' => array_column($this->user['roles'], 'code'), 'action' => 'audit.archive.downloaded',
                    'object_type' => 'audit_archive', 'object_id' => (string) $match[1], 'object_label' => $file['file_name'],
                    'source' => 'admin_v2', 'result' => 'success', 'description' => '管理员下载了一份已校验的历史审计归档。',
                    'detail' => ['sha256' => $file['sha256']],
                ]);
                header('Content-Type: application/gzip');
                header('Content-Disposition: attachment; filename="' . $file['file_name'] . '"');
                header('Content-Length: ' . (string) $file['size']);
                header('X-Archive-SHA256: ' . $file['sha256']);
                fpassthru($file['handle']);
                fclose($file['handle']);
                exit;
            }
            if ($method === 'GET' && $path === '/authors') {
                $this->rbac->requirePermission($this->user, 'authors.read');
                $page = $this->legacy->authors($this->user, ...$this->paginationAndKeyword());
                $page['statusWriteConfigured'] = $this->authorStatus->configured();
                $canManage = $this->rbac->allows((int) $this->user['id'], 'authors.status.manage');
                $manageScope = $canManage ? $this->rbac->resourceValues($this->user, 'authors', 'authors.status.manage') : [];
                $manageIds = $manageScope === null ? null : array_fill_keys($manageScope, true);
                foreach ($page['records'] as &$row) {
                    $row['statusManageable'] = $page['statusWriteConfigured'] && $canManage && isset($row['ucode'])
                        && ($manageIds === null || isset($manageIds[$row['ucode']]));
                }
                unset($row);
                $this->respond(200, 'success', $page);
            }
            if ($method === 'PUT' && preg_match('/\A\/authors\/([1-9][0-9]{0,18})\/status\z/D', $path, $match)) {
                $this->rbac->requirePermission($this->user, 'authors.read');
                $this->rbac->requirePermission($this->user, 'authors.status.manage');
                $result = $this->authorStatus->change($this->user, $match[1], $this->body());
                $status = in_array($result['state'], ['pending', 'uncertain'], true) ? 202 : 200;
                $this->respond($status, $result['message'], $result);
            }
            if ($method === 'GET' && preg_match('/\A\/authors\/([1-9][0-9]{0,18})\/status-operations\/([a-f0-9]{32})\z/D', $path, $match)) {
                $this->rbac->requirePermission($this->user, 'authors.read');
                $this->rbac->requirePermission($this->user, 'authors.status.manage');
                $this->respond(200, 'success', $this->authorStatus->inspect($this->user, $match[1], $match[2]));
            }
            if ($method === 'POST' && preg_match('/\A\/authors\/([1-9][0-9]{0,18})\/status-operations\/([a-f0-9]{32})\/reconcile\z/D', $path, $match)) {
                $this->rbac->requirePermission($this->user, 'authors.read');
                $this->rbac->requirePermission($this->user, 'authors.status.manage');
                $result = $this->authorStatus->reconcile($this->user, $match[1], $match[2]);
                $status = in_array($result['state'], ['pending', 'uncertain'], true) ? 202 : 200;
                $this->respond($status, $result['message'], $result);
            }
            if ($method === 'GET' && $path === '/books') {
                $this->rbac->requirePermission($this->user, 'books.read');
                $page = $this->legacy->books($this->user, ...$this->paginationAndKeyword());
                $canManage = $this->rbac->allows((int) $this->user['id'], BookDisplay::PERMISSION);
                $page['displayWriteConfigured'] = $canManage && $this->bookDisplay->configured();
                $readScope = $page['displayWriteConfigured'] ? $this->rbac->resourceScope($this->user, 'books', 'books.read') : null;
                $manageScope = $page['displayWriteConfigured'] ? $this->rbac->resourceScope($this->user, 'books', BookDisplay::PERMISSION) : null;
                foreach ($page['records'] as &$row) {
                    $id = (string) $row['id'];
                    $owner = (string) ($row['uid'] ?? '');
                    $allowedBy = static fn (?array $scope): bool => $scope === null
                        || in_array($id, $scope['ids'], true) || in_array($owner, $scope['bookOwners'], true);
                    $row['displayManageable'] = $page['displayWriteConfigured'] && (string) (int) $id === $id && (int) $id > 0
                        && $allowedBy($readScope) && $allowedBy($manageScope);
                }
                unset($row);
                $this->respond(200, 'success', $page);
            }
            if (in_array($method, ['GET', 'PUT'], true) && preg_match('/\A\/books\/([1-9][0-9]{0,18})\/display\z/D', $path, $match)) {
                $this->rbac->requirePermission($this->user, 'books.read');
                $this->rbac->requirePermission($this->user, BookDisplay::PERMISSION);
                if ($method === 'GET') {
                    $this->respond(200, 'success', $this->bookDisplay->settings($this->user, $match[1]));
                }
                $result = $this->bookDisplay->change($this->user, $match[1], $this->body());
                $this->respond(in_array($result['state'], ['pending', 'uncertain'], true) ? 202 : 200, $result['message'], $result);
            }
            if ($method === 'GET' && preg_match('/\A\/books\/([1-9][0-9]{0,18})\/display-operations\/([a-f0-9]{32})\z/D', $path, $match)) {
                $this->rbac->requirePermission($this->user, 'books.read');
                $this->rbac->requirePermission($this->user, BookDisplay::PERMISSION);
                $this->respond(200, 'success', $this->bookDisplay->inspect($this->user, $match[1], $match[2]));
            }
            if ($method === 'POST' && preg_match('/\A\/books\/([1-9][0-9]{0,18})\/display-operations\/([a-f0-9]{32})\/reconcile\z/D', $path, $match)) {
                $this->rbac->requirePermission($this->user, 'books.read');
                $this->rbac->requirePermission($this->user, BookDisplay::PERMISSION);
                $result = $this->bookDisplay->reconcile($this->user, $match[1], $match[2]);
                $this->respond(in_array($result['state'], ['pending', 'uncertain'], true) ? 202 : 200, $result['message'], $result);
            }
            if ($method === 'GET' && preg_match('/\A\/books\/([1-9][0-9]{0,19})\/chapters\z/D', $path, $match)) {
                $this->rbac->requirePermission($this->user, 'books.read');
                $this->rbac->requirePermission($this->user, 'chapters.read');
                $this->respond(200, 'success', $this->legacy->chapters($this->user, $match[1], ...$this->paginationAndKeyword()));
            }
            if ($method === 'GET' && preg_match('/\A\/books\/([1-9][0-9]{0,19})\/chapters\/([1-9][0-9]{0,19})\/review-preview\z/D', $path, $match)) {
                $this->rbac->requirePermission($this->user, 'books.read');
                $this->rbac->requirePermission($this->user, 'chapters.read');
                $this->rbac->requirePermission($this->user, 'chapters.review.read');
                $this->respond(200, 'success', $this->legacy->chapterReviewPreview($this->user, $match[1], $match[2]));
            }
            if ($method === 'GET' && $path === '/accounts') {
                $this->rbac->requirePermission($this->user, 'accounts.read');
                $this->respond(200, 'success', $this->accounts->list($this->actor(), ...$this->paginationAndKeyword()));
            }
            if ($method === 'POST' && $path === '/accounts') {
                $this->rbac->requirePermission($this->user, 'accounts.manage');
                $this->respond(201, '后台账号已创建。', $this->accounts->create($this->actor(), $this->body()));
            }
            if ($method === 'GET' && preg_match('/\A\/accounts\/([1-9][0-9]*)\/permissions\z/D', $path, $match)) {
                $this->rbac->requirePermission($this->user, 'accounts.read');
                $this->respond(200, 'success', $this->accounts->effectivePermissions($this->actor(), (int) $match[1]));
            }
            if ($method === 'PUT' && preg_match('/\A\/accounts\/([1-9][0-9]*)\z/D', $path, $match)) {
                $this->rbac->requirePermission($this->user, 'accounts.manage');
                $this->respond(200, '后台账号已更新。', $this->accounts->update($this->actor(), (int) $match[1], $this->body()));
            }
            if ($method === 'POST' && preg_match('/\A\/accounts\/([1-9][0-9]*)\/tokens\/revoke\z/D', $path, $match)) {
                $this->rbac->requirePermission($this->user, 'accounts.manage');
                $this->respond(200, '该账号的有效登录令牌已撤销。', $this->accounts->revokeTokens($this->actor(), (int) $match[1]));
            }
            if ($method === 'GET' && $path === '/roles') {
                $this->rbac->requirePermission($this->user, 'roles.read');
                $roles = $this->db->query(
                    'SELECT id, code, name, description, data_scope, active, created_at, updated_at
                     FROM ay_v2_roles ORDER BY code'
                )->fetchAll();
                $permissions = $this->rbac->availablePermissions();
                $byRole = [];
                foreach ($this->db->query('SELECT role_id, permission_code FROM ay_v2_role_permissions ORDER BY permission_code')->fetchAll() as $item) {
                    $byRole[(int) $item['role_id']][] = $item['permission_code'];
                }
                foreach ($roles as &$role) {
                    $role['permissions'] = $byRole[(int) $role['id']] ?? [];
                    $role['scopes'] = $this->rbac->scopeValuesForRole((int) $role['id']);
                }
                unset($role);
                $this->respond(200, 'success', ['roles' => $roles, 'permissions' => $permissions]);
            }
            if ($method === 'POST' && $path === '/roles') {
                $this->rbac->requirePermission($this->user, 'roles.manage');
                $this->respond(200, '角色已创建。', $this->rbac->createRole($this->actor(), $this->body()));
            }
            if ($method === 'PUT' && preg_match('/\A\/roles\/([1-9][0-9]*)\z/D', $path, $match)) {
                $this->rbac->requirePermission($this->user, 'roles.manage');
                $this->respond(200, '角色权限已更新。', $this->rbac->updateRole($this->actor(), (int) $match[1], $this->body()));
            }

            if (in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                throw new HttpException(404, '接口不存在。');
            }
            throw new HttpException(405, '不支持此 HTTP 方法。');
        } catch (HttpException $e) {
            if ($e->status === 403 && $this->user) {
                try {
                    $this->audit->append([
                        'actor_type' => 'admin', 'actor_id' => (string) $this->user['id'], 'actor_label' => $this->user['display_name'],
                        'actor_roles' => array_column($this->user['roles'], 'code'), 'action' => 'access.denied',
                        'object_type' => 'api_route',
                        // Query strings can contain search terms or personal data; audit only the route path.
                        'object_label' => (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: ''),
                        'source' => 'admin_v2', 'result' => 'denied', 'description' => '管理员尝试访问无权使用的管理功能。',
                    ]);
                } catch (Throwable $auditError) {
                    error_log('admin-v2 audit write failed for denied request: ' . $auditError->getMessage());
                }
            }
            $this->respond($e->status, $e->getMessage(), null);
        } catch (Throwable $e) {
            error_log('admin-v2 request failed: ' . get_class($e) . ': ' . $e->getMessage());
            $this->respond(500, '后台服务暂时不可用，请稍后重试。', null);
        }
    }

    private function cors(): void
    {
        $origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
        if ($origin === '') {
            return;
        }
        $allowed = array_filter(array_map('trim', explode(',', (string) (getenv('ADMIN_V2_ALLOWED_ORIGINS') ?: ''))));
        if (!in_array($origin, $allowed, true)) {
            throw new HttpException(403, '此来源未获管理 API 访问许可。');
        }
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
        header('Access-Control-Allow-Headers: Authorization, Content-Type, X-Request-ID');
        header('Access-Control-Allow-Methods: GET, POST, PUT, OPTIONS');
        header('Access-Control-Max-Age: 600');
    }

    private function body(): array
    {
        $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($length > 65536) {
            throw new HttpException(413, '请求内容超过允许大小。');
        }
        $raw = file_get_contents('php://input') ?: '';
        if ($raw === '') {
            return [];
        }
        try {
            $value = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpException(400, '请求 JSON 格式无效。');
        }
        if (!is_array($value)) {
            throw new HttpException(400, '请求 JSON 必须是对象。');
        }
        return $value;
    }

    private function paginationAndKeyword(): array
    {
        $current = max(1, min(100000, (int) ($_GET['current'] ?? 1)));
        $size = max(1, min(100, (int) ($_GET['size'] ?? 20)));
        $keyword = mb_substr(trim((string) ($_GET['keyword'] ?? '')), 0, 100, 'UTF-8');
        return [$current, $size, $keyword];
    }

    private function dashboard(): array
    {
        $data = ['authors' => null, 'books' => null, 'auditsToday' => null, 'auditIntegrity' => 'read-only'];
        if ($this->rbac->allows((int) $this->user['id'], 'authors.read')) {
            $authors = $this->legacy->authors($this->user, 1, 1, '');
            $data['authors'] = $authors['connected'] ? $authors['total'] : null;
        }
        if ($this->rbac->allows((int) $this->user['id'], 'books.read')) {
            $books = $this->legacy->books($this->user, 1, 1, '');
            $data['books'] = $books['connected'] ? $books['total'] : null;
        }
        if ($this->rbac->allows((int) $this->user['id'], 'audit.read')) {
            $channelCondition = $this->rbac->isSuperAdmin((int) $this->user['id'])
                ? ' AND channel_class IN (0, 1, 2)'
                : ' AND channel_class = 0';
            $data['auditsToday'] = (int) $this->db->query(
                'SELECT COUNT(*) FROM ay_v2_audit_events WHERE occurred_at >= UTC_DATE()' . $channelCondition
            )->fetchColumn();
        }
        return $data;
    }

    private function auditPage(): array
    {
        foreach (['actor' => 100, 'role' => 64, 'book' => 100, 'chapter' => 19, 'author' => 100,
            'action' => 100, 'source' => 100, 'result' => 100, 'from' => 64, 'to' => 64, 'q' => 100] as $key => $length) {
            $value = $_GET[$key] ?? '';
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $length) {
                throw new HttpException(422, '审计筛选值无效。');
            }
        }
        $current = max(1, min(100000, (int) ($_GET['current'] ?? 1)));
        $size = max(1, min(100, (int) ($_GET['size'] ?? 20)));
        [$minimum, $now] = $this->onlineWindow();
        $from = $this->dateBound((string) ($_GET['from'] ?? ''), $minimum, $minimum, $now);
        $to = $this->dateBound((string) ($_GET['to'] ?? ''), $now, $minimum, $now);
        if ($from > $to) {
            throw new HttpException(422, '开始时间不能晚于结束时间。');
        }
        $conditions = ['occurred_at >= :from_at', 'occurred_at <= :to_at'];
        $isSuperAdmin = $this->rbac->isSuperAdmin((int) $this->user['id']);
        if (!$isSuperAdmin) {
            $conditions[] = 'channel_class = 0';
        }
        $params = ['from_at' => $from->format('Y-m-d H:i:s.u'), 'to_at' => $to->format('Y-m-d H:i:s.u')];
        $filters = [
            'actor' => ['actor_id', 'actor_label'],
            'book' => ['book_id', 'book_label'],
            'author' => ['author_id', 'author_label'],
        ];
        foreach ($filters as $key => [$idColumn, $labelColumn]) {
            $value = mb_substr(trim((string) ($_GET[$key] ?? '')), 0, 100, 'UTF-8');
            if ($value !== '') {
                if (ctype_digit($value)) {
                    $conditions[] = $idColumn . ' = :' . $key;
                    $params[$key] = $value;
                } else {
                    $conditions[] = $labelColumn . ' LIKE :' . $key . " ESCAPE '!'";
                    $params[$key] = self::prefixPattern($value);
                }
            }
        }
        $role = trim((string) ($_GET['role'] ?? ''));
        if ($role !== '') {
            $conditions[] = 'JSON_CONTAINS(actor_roles, :role_json) = 1';
            $params['role_json'] = json_encode($role, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        $chapter = trim((string) ($_GET['chapter'] ?? ''));
        if ($chapter !== '') {
            if (!preg_match('/\A[1-9][0-9]{0,18}\z/D', $chapter)) {
                throw new HttpException(422, '章节编号筛选值无效。');
            }
            $conditions[] = "object_type = 'chapter' AND object_id = :chapter";
            $params['chapter'] = $chapter;
        }
        foreach (['action', 'source', 'result'] as $key) {
            $value = mb_substr(trim((string) ($_GET[$key] ?? '')), 0, 100, 'UTF-8');
            if ($value !== '') {
                $conditions[] = $key . ($key === 'action' ? " LIKE :{$key} ESCAPE '!'" : ' = :' . $key);
                $params[$key] = $key === 'action' ? self::prefixPattern($value) : $value;
            }
        }
        $keyword = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100, 'UTF-8');
        if ($keyword !== '') {
            $conditions[] = "(object_label LIKE :q1 ESCAPE '!' OR book_label LIKE :q2 ESCAPE '!' OR author_label LIKE :q3 ESCAPE '!')";
            $params['q1'] = self::prefixPattern($keyword);
            $params['q2'] = self::prefixPattern($keyword);
            $params['q3'] = self::prefixPattern($keyword);
        }
        $where = implode(' AND ', $conditions);
        // Enumerating every class lets the broad count use the covering index.
        $countWhere = $isSuperAdmin ? $where . ' AND channel_class IN (0, 1, 2)' : $where;
        $count = $this->db->prepare('SELECT COUNT(*) FROM ay_v2_audit_events WHERE ' . $countWhere);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $sql = 'SELECT id, event_id, occurred_at, actor_type, actor_id, actor_label, actor_roles, action,
                       object_type, object_id, object_label, author_id, author_label, book_id, book_label,
                       source, result, description, before_json, after_json, detail_json, ip_address, user_agent, request_id
                FROM ay_v2_audit_events WHERE ' . $where . ' ORDER BY occurred_at DESC, id DESC LIMIT :limit OFFSET :offset';
        $query = $this->db->prepare($sql);
        foreach ($params as $key => $value) {
            $query->bindValue(':' . $key, $value, PDO::PARAM_STR);
        }
        $query->bindValue(':limit', $size, PDO::PARAM_INT);
        $query->bindValue(':offset', ($current - 1) * $size, PDO::PARAM_INT);
        $query->execute();
        $records = $query->fetchAll();
        foreach ($records as &$record) {
            $record['occurred_at'] = $this->isoTime((string) $record['occurred_at']);
            foreach (['actor_roles', 'before_json', 'after_json', 'detail_json'] as $field) {
                $record[$field] = json_decode((string) $record[$field], true) ?? [];
            }
        }
        unset($record);
        return [
            'records' => $records, 'current' => $current, 'size' => $size, 'total' => $total,
            'from' => $this->isoTime($from->format('Y-m-d H:i:s.u')),
            'to' => $this->isoTime($to->format('Y-m-d H:i:s.u')),
        ];
    }

    /**
     * Narrow projection for the partner API capture. This is intentionally
     * super-admin only: channel IPs are operational/security data and the
     * existing resource scope model does not define a safe channel scope.
     */
    private function channelAuditPage(): array
    {
        if (!$this->rbac->isSuperAdmin((int) $this->user['id'])) {
            throw new HttpException(403, '渠道接口审计只允许超级管理员查看。');
        }
        $filters = [];
        foreach (['endpoint' => 80, 'channel' => 3, 'ip' => 45, 'book' => 19, 'result' => 8, 'kind' => 10, 'q' => 100, 'from' => 64, 'to' => 64] as $key => $length) {
            $value = $_GET[$key] ?? '';
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $length) {
                throw new HttpException(422, '渠道审计筛选值无效。');
            }
            $filters[$key] = trim($value);
        }
        $current = max(1, min(100000, (int) ($_GET['current'] ?? 1)));
        $size = max(1, min(100, (int) ($_GET['size'] ?? 20)));
        [$minimum, $now] = $this->onlineWindow();
        $from = $this->dateBound($filters['from'], $minimum, $minimum, $now);
        $to = $this->dateBound($filters['to'], $now, $minimum, $now);
        if ($from > $to) {
            throw new HttpException(422, '开始时间不能晚于结束时间。');
        }
        $conditions = [
            'channel_class = 1',
            'occurred_at >= :from_at',
            'occurred_at <= :to_at',
        ];
        $params = [
            'from_at' => $from->format('Y-m-d H:i:s.u'),
            'to_at' => $to->format('Y-m-d H:i:s.u'),
        ];
        $routes = [
            'api/list.php', 'api/book.php', 'api/chapter.php', 'api/article.php',
            'api/hy/getBookList.php', 'api/hy/getBookInfo.php',
            'api/hy/getChapterList.php', 'api/hy/getChapterInfo.php',
        ];
        $endpoint = $filters['endpoint'];
        if ($endpoint !== '') {
            if (!in_array($endpoint, $routes, true)) {
                throw new HttpException(422, '渠道接口筛选值无效。');
            }
            $conditions[] = 'object_id = :endpoint';
            $params['endpoint'] = $endpoint;
        }
        $channel = $filters['channel'];
        if ($channel !== '') {
            if (!preg_match('/\A[1-9][0-9]{0,2}\z/D', $channel)) {
                throw new HttpException(422, '渠道编号筛选值无效。');
            }
            $conditions[] = 'actor_id = :channel';
            $params['channel'] = $channel;
        }
        if ($filters['kind'] === '' && ($endpoint !== '' || $channel !== '')) {
            // Without a kind filter, these equivalent markers preserve selective
            // object/actor plans. Kind filters use the covering composite index.
            $conditions[] = "action = 'channel.api.request'";
            $conditions[] = "source = 'channel_api'";
            $conditions[] = "object_type = 'channel_api'";
        }
        $ip = $filters['ip'];
        if ($ip !== '') {
            if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                throw new HttpException(422, '来源 IP 筛选值无效。');
            }
            $conditions[] = 'ip_address = :ip';
            $params['ip'] = (string) inet_ntop(inet_pton($ip));
        }
        $book = $filters['book'];
        if ($book !== '') {
            if (!preg_match('/\A[1-9][0-9]{0,18}\z/D', $book)) {
                throw new HttpException(422, '作品编号筛选值无效。');
            }
            $conditions[] = 'book_id = :book';
            $params['book'] = $book;
        }
        $result = $filters['result'];
        if ($result !== '') {
            if (!in_array($result, ['success', 'failed'], true)) {
                throw new HttpException(422, '渠道响应结果筛选值无效。');
            }
            $conditions[] = 'result = :result';
            $params['result'] = $result;
        }
        $kind = $filters['kind'];
        if ($kind !== '') {
            if (!in_array($kind, ['success', 'empty', 'error', 'non_json', 'unknown'], true)) {
                throw new HttpException(422, '响应摘要类型筛选值无效。');
            }
            $conditions[] = 'channel_response_kind = :kind';
            $params['kind'] = $kind;
        }
        $keyword = $filters['q'];
        if ($keyword !== '') {
            $conditions[] = '(object_id LIKE :q ESCAPE \'!\' OR actor_id LIKE :q_actor ESCAPE \'!\' OR ip_address LIKE :q_ip ESCAPE \'!\')';
            $params['q'] = self::prefixPattern($keyword);
            $params['q_actor'] = self::prefixPattern($keyword);
            $params['q_ip'] = self::prefixPattern($keyword);
        }
        $where = implode(' AND ', $conditions);
        $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->db->beginTransaction();
        try {
            // One bounded aggregation supplies every total. The shared snapshot
            // keeps the graph and rows consistent during concurrent appends.
            $summary = ['total' => 0, 'success' => 0, 'failed' => 0, 'daily' => []];
            $dailyQuery = $this->db->prepare(
                "SELECT DATE(occurred_at) AS day, COUNT(*) AS total,
                        SUM(result = 'success') AS success, SUM(result = 'failed') AS failed
                 FROM ay_v2_audit_events WHERE $where GROUP BY DATE(occurred_at) ORDER BY day ASC"
            );
            $dailyQuery->execute($params);
            foreach ($dailyQuery->fetchAll() as $row) {
                $summary['total'] += (int) $row['total'];
                $summary['success'] += (int) $row['success'];
                $summary['failed'] += (int) $row['failed'];
                $summary['daily'][] = ['day' => (string) $row['day'], 'count' => (int) $row['total']];
            }
            $sql = "SELECT id, event_id, occurred_at, actor_id, object_id, book_id, result, detail_json, ip_address, request_id
                    FROM ay_v2_audit_events WHERE $where
                    ORDER BY occurred_at DESC, id DESC LIMIT :limit OFFSET :offset";
            $query = $this->db->prepare($sql);
            foreach ($params as $key => $value) {
                $query->bindValue(':' . $key, $value, PDO::PARAM_STR);
            }
            $query->bindValue(':limit', $size, PDO::PARAM_INT);
            $query->bindValue(':offset', ($current - 1) * $size, PDO::PARAM_INT);
            $query->execute();
            $records = [];
            foreach ($query->fetchAll() as $record) {
                $detail = json_decode((string) $record['detail_json'], true);
                if (!is_array($detail)) {
                    $detail = [];
                }
                $records[] = [
                    'id' => (int) $record['id'],
                    'event_id' => (string) $record['event_id'],
                    'occurred_at' => $this->isoTime((string) $record['occurred_at']),
                    'channel_id' => (string) ($detail['channel_id'] ?? $record['actor_id']),
                    'channel_verified' => !empty($detail['channel_verified']),
                    'endpoint' => (string) $record['object_id'],
                    'book_id' => (string) $record['book_id'],
                    'item_count' => isset($detail['item_count']) ? max(0, (int) $detail['item_count']) : null,
                    'item_ids' => array_values(array_slice(array_filter(
                        is_array($detail['item_ids'] ?? null) ? $detail['item_ids'] : [],
                        static fn(mixed $id): bool => is_string($id) && preg_match('/\A[1-9][0-9]{0,18}\z/D', $id) === 1
                    ), 0, 50)),
                    'result' => (string) $record['result'],
                    'http_status' => (int) ($detail['http_status'] ?? 0),
                    'content_type' => mb_substr((string) ($detail['content_type'] ?? ''), 0, 120, 'UTF-8'),
                    'app_code' => (string) ($detail['app_code'] ?? ''),
                    'response_kind' => (string) ($detail['response_kind'] ?? 'unknown'),
                    'response_shape' => (string) ($detail['response_shape'] ?? 'unknown'),
                    'bytes' => max(0, (int) ($detail['bytes'] ?? 0)),
                    'digest' => preg_replace('/[^a-f0-9]/i', '', (string) ($detail['digest'] ?? '')),
                    'digest_algorithm' => (string) ($detail['digest_algorithm'] ?? ''),
                    'duration_ms' => max(0, (int) ($detail['duration_ms'] ?? 0)),
                    'ip_address' => (string) $record['ip_address'],
                    'request_id' => (string) $record['request_id'],
                ];
            }
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
        $total = $summary['total'];
        return [
            'records' => $records, 'current' => $current, 'size' => $size, 'total' => $total,
            'from' => $this->isoTime($from->format('Y-m-d H:i:s.u')),
            'to' => $this->isoTime($to->format('Y-m-d H:i:s.u')),
            'summary' => $summary,
        ];
    }

    private function onlineWindow(): array
    {
        $window = $this->db->query(
            'SELECT UTC_TIMESTAMP(6) AS now_at, DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 3 MONTH) AS minimum_at'
        )->fetch();
        $zone = new DateTimeZone('UTC');
        return [new DateTimeImmutable($window['minimum_at'], $zone), new DateTimeImmutable($window['now_at'], $zone)];
    }

    private function dateBound(string $value, DateTimeImmutable $fallback, DateTimeImmutable $minimum, DateTimeImmutable $maximum): DateTimeImmutable
    {
        if (trim($value) === '') {
            return $fallback;
        }
        try {
            $date = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (\Exception) {
            throw new HttpException(422, '时间筛选格式无效。');
        }
        $date = $date->setTimezone(new DateTimeZone('UTC'));
        if ($date < $minimum) {
            return $minimum;
        }
        return $date > $maximum ? $maximum : $date;
    }

    private function isoTime(string $value): string
    {
        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    private function menus(int $userId): array
    {
        $menus = [];
        $add = static function (string $path, string $name, string $component, string $title, string $icon, string $permission, array $auth = []) use (&$menus): void {
            $meta = ['title' => $title, 'icon' => $icon, 'keepAlive' => true];
            if ($auth) {
                $meta['authList'] = array_map(static fn(string $code): array => ['title' => $code, 'authMark' => $code], $auth);
            }
            $menus[] = ['path' => $path, 'name' => $name, 'component' => $component, 'meta' => $meta];
        };
        if ($this->rbac->allows($userId, 'dashboard.read')) {
            $add('/admin/dashboard', 'AdminDashboard', '/admin/dashboard', '管理总览', 'ri:home-smile-2-line', 'dashboard.read');
        }
        if ($this->rbac->allows($userId, 'authors.read')) {
            $add('/admin/authors', 'AdminAuthors', '/admin/authors', '作者管理', 'ri:user-star-line', 'authors.read', ['authors.status.manage']);
        }
        if ($this->rbac->allows($userId, 'books.read')) {
            $actions = $this->rbac->allows($userId, BookDisplay::PERMISSION) ? [BookDisplay::PERMISSION] : [];
            $add('/admin/books', 'AdminBooks', '/admin/books', '作品管理', 'ri:book-2-line', 'books.read', $actions);
        }
        if ($this->rbac->isSuperAdmin($userId) && $this->rbac->allows($userId, 'accounts.read')) {
            $add('/admin/accounts', 'AdminAccounts', '/admin/accounts', '后台账号管理', 'ri:admin-line', 'accounts.read', ['accounts.manage']);
        }
        if ($this->rbac->isSuperAdmin($userId) && $this->rbac->allows($userId, 'roles.read')) {
            $add('/admin/roles', 'AdminRoles', '/admin/roles', '角色与权限', 'ri:user-settings-line', 'roles.read', ['roles.manage']);
        }
        if ($this->rbac->allows($userId, 'audit.read')) {
            $add('/admin/audit', 'AdminAudit', '/admin/audit', '操作审计', 'ri:shield-check-line', 'audit.read');
        }
        if ($this->rbac->isSuperAdmin($userId) && $this->rbac->allows($userId, 'audit.channel.read')) {
            $add('/admin/channel-audit', 'AdminChannelAudit', '/admin/channel-audit', '渠道接口审计', 'ri:radar-line', 'audit.channel.read');
        }
        if ($this->rbac->allows($userId, 'audit.archive.read')) {
            $add('/admin/archives', 'AdminArchives', '/admin/archives', '历史审计归档', 'ri:archive-line', 'audit.archive.read');
        }
        return $menus;
    }

    private function actor(): array
    {
        return [
            'id' => (int) $this->user['id'], 'display_name' => (string) $this->user['display_name'],
            'roles' => array_column($this->user['roles'], 'code'),
        ];
    }

    private static function prefixPattern(string $value): string
    {
        return strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    }

    private function respond(int $status, string $message, mixed $data): never
    {
        http_response_code($status);
        echo json_encode(['code' => $status, 'msg' => $message, 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
}
