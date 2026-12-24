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
    private ?array $user = null;

    public function __construct(private PDO $db, ?PDO $legacyDb = null)
    {
        $this->audit = new Audit($db);
        $this->rbac = new Rbac($db, $this->audit);
        $this->auth = new Auth($db, $this->audit, $this->rbac);
        $this->legacy = new LegacyReadModel($legacyDb, $this->rbac);
        $this->archive = new Archive($db);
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
            if ($method === 'GET' && $path === '/archives') {
                $this->rbac->requirePermission($this->user, 'audit.archive.read');
                $rows = $this->db->query(
                    'SELECT id, period_start, period_end, event_count, file_name, sha256, created_at
                     FROM ay_v2_audit_archives ORDER BY period_end DESC LIMIT 100'
                )->fetchAll();
                $this->respond(200, 'success', $rows);
            }
            if ($method === 'GET' && preg_match('/\A\/archives\/([1-9][0-9]*)\/download\z/D', $path, $match)) {
                $this->rbac->requirePermission($this->user, 'audit.archive.read');
                $file = $this->archive->fileForDownload((int) $match[1]);
                header('Content-Type: application/gzip');
                header('Content-Disposition: attachment; filename="' . $file['file_name'] . '"');
                header('Content-Length: ' . (string) $file['size']);
                header('X-Archive-SHA256: ' . $file['sha256']);
                $this->audit->append([
                    'actor_type' => 'admin', 'actor_id' => (string) $this->user['id'], 'actor_label' => $this->user['display_name'],
                    'actor_roles' => array_column($this->user['roles'], 'code'), 'action' => 'audit.archive.downloaded',
                    'object_type' => 'audit_archive', 'object_id' => (string) $match[1], 'object_label' => $file['file_name'],
                    'source' => 'admin_v2', 'result' => 'success', 'description' => '管理员下载了一份已校验的历史审计归档。',
                    'detail' => ['sha256' => $file['sha256']],
                ]);
                fpassthru($file['handle']);
                fclose($file['handle']);
                exit;
            }
            if ($method === 'GET' && $path === '/authors') {
                $this->rbac->requirePermission($this->user, 'authors.read');
                $this->respond(200, 'success', $this->legacy->authors($this->user, ...$this->paginationAndKeyword()));
            }
            if ($method === 'GET' && $path === '/books') {
                $this->rbac->requirePermission($this->user, 'books.read');
                $this->respond(200, 'success', $this->legacy->books($this->user, ...$this->paginationAndKeyword()));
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
                        'object_type' => 'api_route', 'object_label' => (string) ($_SERVER['REQUEST_URI'] ?? ''),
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
            $data['auditsToday'] = (int) $this->db->query(
                'SELECT COUNT(*) FROM ay_v2_audit_events WHERE occurred_at >= UTC_DATE()'
            )->fetchColumn();
        }
        return $data;
    }

    private function auditPage(): array
    {
        $current = max(1, min(100000, (int) ($_GET['current'] ?? 1)));
        $size = max(1, min(100, (int) ($_GET['size'] ?? 20)));
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $minimum = $now->modify('-3 months');
        $from = $this->dateBound((string) ($_GET['from'] ?? ''), $minimum);
        $to = $this->dateBound((string) ($_GET['to'] ?? ''), $now);
        if ($from > $to) {
            throw new HttpException(422, '开始时间不能晚于结束时间。');
        }
        $conditions = ['occurred_at >= :from_at', 'occurred_at <= :to_at'];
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
        $count = $this->db->prepare('SELECT COUNT(*) FROM ay_v2_audit_events WHERE ' . $where);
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

    private function dateBound(string $value, DateTimeImmutable $fallback): DateTimeImmutable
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
        $minimum = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('-3 months');
        $maximum = new DateTimeImmutable('now', new DateTimeZone('UTC'));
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
            $add('/admin/authors', 'AdminAuthors', '/admin/authors', '作者管理', 'ri:user-star-line', 'authors.read');
        }
        if ($this->rbac->allows($userId, 'books.read')) {
            $add('/admin/books', 'AdminBooks', '/admin/books', '作品管理', 'ri:book-2-line', 'books.read');
        }
        if ($this->rbac->isSuperAdmin($userId) && $this->rbac->allows($userId, 'roles.read')) {
            $add('/admin/roles', 'AdminRoles', '/admin/roles', '角色与权限', 'ri:user-settings-line', 'roles.read', ['roles.manage']);
        }
        if ($this->rbac->allows($userId, 'audit.read')) {
            $add('/admin/audit', 'AdminAudit', '/admin/audit', '全站操作审计', 'ri:shield-check-line', 'audit.read');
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
