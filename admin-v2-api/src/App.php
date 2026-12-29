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
    private LegacyIdentity $identity;
    private LegacyReadModel $legacy;
    private Archive $archive;
    private AdminAccounts $accounts;
    private AuthorStatus $authorStatus;
    private BookDisplay $bookDisplay;
    private ?array $user = null;

    public function __construct(private PDO $db, private ?PDO $legacyDb = null, bool $unified = true)
    {
        $this->audit = new Audit($db);
        $this->identity = new LegacyIdentity($db, $legacyDb, $this->audit, $unified);
        $this->rbac = new Rbac($db, $this->audit, $this->identity);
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
                if ($this->identity->unified) throw new HttpException(410, '已改用统一管理员登录，请刷新页面后重试。');
                $body = $this->body();
                $data = $this->auth->login((string) ($body['userName'] ?? ''), (string) ($body['password'] ?? ''));
                $this->respond(200, '登录成功。', $data);
            }

            if ($method === 'POST' && $path === '/auth/legacy') {
                $this->respond(200, '登录成功。', $this->identity->exchange($this->rbac));
            }
            if ($method === 'GET' && $path === '/auth/options') {
                $this->respond(200, 'success', ['legacy'=>\ShanAdminHandoff::sameHost() && $this->legacyDb !== null,
                    'unified'=>$this->identity->unified]);
            }
            $this->user = $this->auth->authenticate();
            if ($method === 'GET' && $path === '/me') {
                $this->respond(200, 'success', $this->auth->profile($this->user));
            }
            if ($path === '/me/settings') {
                if ($method==='GET') $this->respond(200,'success',$this->auth->settings($this->user));
                if ($method==='POST') $this->respond(200,'已更新。',$this->auth->updateSettings($this->user,$this->body()));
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
            if ($method === 'GET' && $path === '/insights') {
                $insights = new Insights($this->db, $this->legacyDb, $this->rbac);
                $this->respond(200, 'success', $insights->overview($this->user, $_GET));
            }
            if ($method==='GET' && $path==='/insights/legacy') {
                $insights=new Insights($this->db,$this->requiredReader(),$this->rbac);
                $this->respond(200,'success',$insights->legacyCounters($this->user));
            }
            if ($method==='GET' && preg_match('~^/insights/book/([1-9][0-9]{0,9})$~D',$path,$match)) {
                $insights=new Insights($this->db,$this->requiredReader(),$this->rbac);
                $this->respond(200,'success',$insights->book($this->user,(int)$match[1],$_GET));
            }
            $operations = new ConsoleOperation($this->db, $this->rbac, $this->audit);
            if ($path === '/media') {
                $media = new MediaDesk($this->db,$this->rbac,$this->audit);
                if ($method==='GET') $this->respond(200,'success',$media->page($this->user,$_GET));
                if ($method==='POST') $this->respond(201,'已发布图片。',$media->upload($this->user,$_POST,$_FILES));
            }
            if ($method === 'GET' && $path === '/system/health') {
                $desk = new SystemDesk($this->db,$this->legacyDb,$this->rbac,$this->audit);
                $this->respond(200,'success',$desk->health($this->user));
            }
            if ($method==='POST' && $path==='/system/cache') {
                $this->operationResult(PageCache::refresh($operations,$this->user,$this->body()));
            }
            if ($method === 'POST' && preg_match('~^/system/check/([0-9a-f]{32})$~D',$path,$match)) {
                $desk = new SystemDesk($this->db,$this->legacyDb,$this->rbac,$this->audit);
                $this->respond(200,'已登记复核。',$desk->check($this->user,$match[1],$this->body()));
            }
            if ($method === 'GET' && preg_match('~^/operations/([0-9a-f]{32})$~D', $path, $match)) {
                $this->respond(200, 'success', $operations->status($this->user, $match[1]));
            }
            if (preg_match('~^/cms/(articles|pages)/(0|[1-9][0-9]{0,9})$~D',$path,$match)) {
                $desk=new CmsText($this->requiredReader(),$this->rbac,$operations);
                if ($method==='GET') $this->respond(200,'success',$desk->detail($this->user,$match[1],(int)$match[2]));
                if ($method==='POST') $this->operationResult($desk->submit($this->user,$match[1],(int)$match[2],$this->body()));
            }
            if (preg_match('~^/creative/(0|[1-9][0-9]{0,9})$~D',$path,$match)) {
                $desk=new AdCreative($this->requiredReader(),$this->rbac,$operations);
                if ($method==='GET') $this->respond(200,'success',$desk->detail($this->user,(int)$match[1]));
                if ($method==='POST') $this->operationResult($desk->save($this->user,(int)$match[1],$this->body()));
            }
            if ($method==='GET' && preg_match('~^/submissions/([1-9][0-9]{0,9})$~D',$path,$match)) {
                $result=FormRecords::page($this->requiredReader(),$this->rbac,$this->user,(int)$match[1],$_GET);
                $this->audit->append(['actor_type'=>'admin','actor_id'=>(string)$this->user['id'],'actor_roles'=>array_column($this->user['roles'],'code'),
                    'actor_label'=>$this->user['display_name'],'action'=>'cms.form.checked','object_type'=>'cms_forms','object_id'=>$match[1],
                    'description'=>'查看核准表单的非敏感字段。']);
                $this->respond(200,'success',$result);
            }
            if (preg_match('~^/catalog(?:/([a-z-]+)(?:/(0|[1-9][0-9]{0,9}))?)?$~D', $path, $match)) {
                $desk = new Catalog($this->requiredReader(),$this->rbac,$operations);
                if ($method==='GET' && !isset($match[2])) {
                    $this->respond(200,'success',isset($match[1]) ? $desk->page($this->user,$match[1],$_GET) : $desk->resources($this->user));
                }
                if ($method==='POST' && isset($match[2])) {
                    $this->operationResult($desk->submit($this->user,$match[1],(int)$match[2],$this->body()));
                }
            }
            if (preg_match('~^/wap/(0|[1-9][0-9]{0,9})$~D',$path,$match)) {
                $settings = new WapSettings($this->requiredReader(),$this->rbac,$operations);
                if ($method==='GET') $this->respond(200,'success',$settings->view($this->user,(int)$match[1]));
                if ($method==='POST') $this->operationResult($settings->submit($this->user,(int)$match[1],$this->body()));
            }
            if ($method==='GET' && preg_match('~^/members/([1-9][0-9]{0,9})/benefits$~D',$path,$match)) {
                $desk = new MemberDesk($this->requiredReader(), $this->rbac, $operations);
                $data=$desk->benefits($this->user,(int)$match[1]);
                $this->audit->append(['actor_type'=>'admin','actor_id'=>(string)$this->user['id'],'actor_roles'=>array_column($this->user['roles'],'code'),
                    'actor_label'=>$this->user['display_name'],'action'=>'member.benefits_viewed','object_type'=>'member','object_id'=>$match[1],'description'=>'查询了单个会员的权益。']);
                $this->respond(200,'success',$data);
            }
            if ($method==='POST' && $path==='/members/search') {
                $desk = new MemberDesk($this->requiredReader(), $this->rbac, $operations);
                $this->respond(200,'success',$desk->members($this->user,$this->body()));
            }
            if ($method==='POST' && $path==='/members/enrol') {
                $desk = new MemberDesk($this->requiredReader(),$this->rbac,$operations);
                $this->operationResult($desk->enrol($this->user,$this->body()));
            }
            // Exact transaction numbers are body parameters, never URL fragments or query strings.
            if ($method==='POST' && in_array($path,['/orders/search','/withdrawals/search'],true)) {
                $desk = new MemberDesk($this->requiredReader(), $this->rbac, $operations);
                $withdrawal=$path==='/withdrawals/search';
                $data=$desk->orders($this->user,$this->body(),$withdrawal);
                $this->audit->append(['actor_type'=>'admin','actor_id'=>(string)$this->user['id'],'actor_roles'=>array_column($this->user['roles'],'code'),
                    'actor_label'=>$this->user['display_name'],'action'=>$withdrawal?'withdrawal.searched':'order.searched','object_type'=>$withdrawal?'withdrawal':'order',
                    'description'=>'查询了脱敏站内记录，未触发外部查单。']);
                $this->respond(200,'success',$data);
            }
            if ($method === 'POST' && preg_match('~^/members/([1-9][0-9]{0,9})$~D', $path, $match)) {
                $desk = new MemberDesk($this->requiredReader(), $this->rbac, $operations);
                $this->operationResult($desk->change($this->user, (int)$match[1], $this->body()));
            }
            if (preg_match('~^/comments/(review|reply|report)(?:/([1-9][0-9]{0,17}))?$~D', $path, $match)) {
                $desk = new CommentDesk($this->requiredReader(), $this->rbac, $operations);
                if ($method === 'GET' && !isset($match[2])) {
                    $this->respond(200, 'success', $desk->page($this->user, $match[1], $_GET));
                }
                if ($method === 'POST' && isset($match[2])) {
                    $this->operationResult($desk->submit($this->user, $match[1], (int)$match[2], $this->body()));
                }
            }
            if (preg_match('~^/channels(?:/([1-9][0-9]{0,9}))?$~D', $path, $match)) {
                $this->rbac->requirePermission($this->user, 'channels.read');
                $desk = new Distribution($this->requiredReader(), $this->rbac, $operations);
                if ($method === 'GET' && !isset($match[1])) {
                    $this->respond(200, 'success', $desk->page($this->user, $_GET));
                }
                if ($method === 'POST' && isset($match[1])) {
                    $this->operationResult($desk->submit($this->user, (int)$match[1], $this->body()));
                }
            }
            if (preg_match('~^/royalties(?:/([1-9][0-9]{0,9}))?$~D', $path, $match)) {
                $this->rbac->requirePermission($this->user, 'royalties.read');
                $desk = new RoyaltyDesk($this->requiredReader(), $this->rbac, $operations);
                if ($method === 'GET' && !isset($match[1])) {
                    $this->respond(200, 'success', $desk->page($this->user, $_GET));
                }
                if ($method === 'GET' && isset($match[1])) {
                    $this->respond(200, 'success', $desk->detail($this->user, (int)$match[1], (string)($_GET['period'] ?? '')));
                }
                if ($method === 'POST' && isset($match[1])) {
                    $this->operationResult($desk->submit($this->user, (int)$match[1], $this->body()));
                }
            }
            if (preg_match('~^/contracts(?:/([1-9][0-9]{0,9})/(0|[1-9][0-9]{0,9})(?:/(preview|download))?)?$~D', $path, $match)) {
                $this->rbac->requirePermission($this->user, 'contracts.read');
                $desk = new ContractDesk($this->requiredReader(), $this->rbac, $operations, $this->audit);
                if ($method === 'GET' && !isset($match[1])) {
                    $this->respond(200, 'success', $desk->page($this->user, $_GET));
                }
                if ($method === 'GET' && isset($match[3])) {
                    $document = $desk->document($this->user, (int)$match[1], (int)$match[2], $match[3]);
                    if ($match[3] === 'download') {
                        book_contract_stream_file($document['file']);
                    }
                    header('X-Accel-Buffering: no');
                    $this->respond(200, 'success', $document);
                }
                if ($method === 'GET' && isset($match[1])) {
                    $this->respond(200, 'success', $desk->detail($this->user, (int)$match[1], (int)$match[2]));
                }
                if ($method === 'POST' && isset($match[1]) && !isset($match[3])) {
                    $this->operationResult($desk->submit($this->user, (int)$match[1], (int)$match[2], $this->body()));
                }
            }
            if (str_starts_with($path, '/club/')) {
                $this->rbac->requirePermission($this->user, 'club.read');
                $club = new ClubDesk($this->requiredReader(), $this->rbac, $operations);
                if ($method === 'GET' && $path === '/club/overview') {
                    $this->respond(200, 'success', $club->overview($this->user));
                }
                if ($method === 'GET' && $path === '/club/list') {
                    $this->respond(200, 'success', $club->page($this->user, $_GET));
                }
                if (preg_match('~^/club/(topic|reply|repost|repost_reply|report)/([1-9][0-9]{0,17})$~D', $path, $match)) {
                    if ($method === 'GET') {
                        $this->respond(200, 'success', $club->detail($this->user, $match[1], $match[2]));
                    }
                    if ($method === 'POST') {
                        $this->operationResult($club->submit($this->user, $match[1], $match[2], $this->body()));
                    }
                }
            }
            if ($path === '/review' || str_starts_with($path, '/review/')) {
                $this->rbac->requirePermission($this->user, 'books.read');
                $editorial = new Editorial($this->requiredReader(), $this->rbac, $operations);
                if ($method === 'GET' && $path === '/review') {
                    $this->respond(200, 'success', $editorial->queue($this->user, $_GET));
                }
                if (preg_match('~^/review/create(?:/([1-9][0-9]{0,9}))?$~D',$path,$match)) {
                    $drafts = new Manuscripts($this->requiredReader(), $this->rbac, $operations);
                    $book=(int)($match[1] ?? 0);
                    if ($method==='GET') $this->respond(200,'success',$drafts->options($this->user,$book));
                    if ($method==='POST') $this->operationResult($drafts->create($this->user,$book,$this->body()));
                }
                if ($method==='GET' && $path==='/review/categories') {
                    $this->respond(200,'success',Manuscripts::categories($this->requiredReader(),$this->user));
                }
                if (preg_match('~^/review/([1-9][0-9]{0,9})(?:/([1-9][0-9]{0,9}))?/message$~D',$path,$match)) {
                    $desk=new ReviewMessage($this->requiredReader(),$this->rbac,$operations);
                    $book=(int)$match[1];
                    $chapter=(int)($match[2] ?? 0);
                    if ($method==='GET') $this->respond(200,'success',$desk->preview($this->user,$book,$chapter));
                    if ($method==='POST') $this->operationResult($desk->send($this->user,$book,$chapter,$this->body()));
                }
                if (preg_match('~^/review/([1-9][0-9]{0,9})(?:/([1-9][0-9]{0,9}))?$~D', $path, $match)) {
                    $book = (int) $match[1];
                    $chapter = (int) ($match[2] ?? 0);
                    if ($method === 'GET') {
                        $this->respond(200, 'success', $editorial->detail($this->user, $book, $chapter));
                    }
                    if ($method === 'POST') {
                        $this->operationResult($editorial->submit($this->user, $book, $chapter, $this->body($chapter ? 786432 : 65536)));
                    }
                }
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
            if ($method==='GET' && $path==='/author-messages') {
                $desk=new AuthorDesk($this->requiredReader(),$this->rbac,$operations);
                $this->respond(200,'success',$desk->recipients($this->user,...$this->paginationAndKeyword()));
            }
            if (preg_match('~^/author-messages/([1-9][0-9]{0,9})$~D',$path,$match)) {
                $desk=new AuthorDesk($this->requiredReader(),$this->rbac,$operations);
                if ($method==='GET') $this->respond(200,'success',$desk->recipient($this->user,$match[1]));
                if ($method==='POST') $this->operationResult($desk->message($this->user,$match[1],$this->body(),true));
            }
            if (preg_match('~^/authors/([1-9][0-9]{0,9})$~D',$path,$match)) {
                $desk=new AuthorDesk($this->requiredReader(),$this->rbac,$operations);
                if ($method==='GET') $this->respond(200,'success',$desk->profile($this->user,$match[1],$_GET));
                if ($method==='POST') {
                    $input=$this->body();
                    $this->operationResult(($input['action'] ?? '')==='message'
                        ? $desk->message($this->user,$match[1],$input)
                        : $desk->approve($this->user,$match[1],$input));
                }
            }
            if ($method === 'GET' && $path === '/authors') {
                $this->rbac->requirePermission($this->user, 'authors.read');
                $page = $this->legacy->authors($this->user, ...$this->paginationAndKeyword(), filters: $_GET);
                $page['statusWriteConfigured'] = $this->authorStatus->configured();
                $canManage = $this->rbac->allows((int) $this->user['id'], 'authors.status.manage');
                $manageScope = $canManage ? $this->rbac->resourceValues($this->user, 'authors', 'authors.status.manage') : [];
                $manageIds = $manageScope === null ? null : array_fill_keys($manageScope, true);
                $messageable = $page['records']
                    ? (new AuthorDesk($this->requiredReader(), $this->rbac, $operations))->messageable($this->user, $page['records']) : [];
                foreach ($page['records'] as &$row) {
                    $row['statusManageable'] = $page['statusWriteConfigured'] && $canManage && isset($row['ucode'])
                        && ($manageIds === null || isset($manageIds[$row['ucode']]));
                    $row['messageManageable'] = isset($messageable[$row['ucode'] ?? '']);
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
                $page = $this->legacy->books($this->user, ...$this->paginationAndKeyword(), filters: $_GET);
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
                        && $allowedBy($readScope) && $allowedBy($manageScope)
                        && (!isset($this->user['_legacy']) || LegacyIdentity::fullAccess($this->user['_legacy']) || (string) ($row['ucode'] ?? '') === $this->user['legacyUcode']);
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
                $this->respond(200, 'success', $this->legacy->chapters($this->user, $match[1], ...$this->paginationAndKeyword(), status: $_GET['status'] ?? ''));
            }
            if ($method === 'GET' && preg_match('/\A\/books\/([1-9][0-9]{0,19})\/chapters\/([1-9][0-9]{0,19})\/review-preview\z/D', $path, $match)) {
                $this->rbac->requirePermission($this->user, 'books.read');
                $this->rbac->requirePermission($this->user, 'chapters.read');
                $this->rbac->requirePermission($this->user, 'chapters.review.read');
                $this->respond(200, 'success', $this->legacy->chapterReviewPreview($this->user, $match[1], $match[2]));
            }
            if ($this->identity->unified && $method === 'GET' && $path === '/legacy-rbac/meta') {
                $this->rbac->requirePermission($this->user, 'roles.read');
                $legacyRbac = new LegacyRbacDesk($this->requiredReader(), $this->identity, $this->rbac, $operations);
                $this->respond(200, 'success', $legacyRbac->meta());
            }
            if ($this->identity->unified && preg_match('~^/(accounts|roles)(?:/|$)~D', $path, $directory)) {
                $section = $directory[1];
                $this->rbac->requirePermission($this->user, $section.'.read');
                $reader = new AdminDirectory($this->requiredReader(), $this->identity, $this->rbac);
                $legacyRbac = new LegacyRbacDesk($this->requiredReader(), $this->identity, $this->rbac, $operations);
                if ($method === 'GET' && $path === '/'.$section) {
                    $page = $reader->page($section, ...$this->paginationAndKeyword());
                    $page['writeEnabled'] = ConsoleOperation::ready('LEGACY_RBAC') && $this->rbac->isSuperAdmin((int)$this->user['id']);
                    $this->respond(200, 'success', $page);
                }
                if ($method === 'GET' && $section === 'accounts' && preg_match('~^/accounts/([1-9][0-9]{0,9})$~D', $path, $match)) {
                    $this->respond(200, 'success', $legacyRbac->account($match[1]));
                }
                if ($method === 'GET' && preg_match('~^/accounts/([1-9][0-9]{0,9})/permissions$~D', $path, $match)) {
                    $this->respond(200, 'success', $reader->permissions($match[1]));
                }
                if ($method === 'GET' && $section === 'roles' && preg_match('~^/roles/([A-Za-z][A-Za-z0-9_-]{0,19})$~D', $path, $match)) {
                    $this->respond(200, 'success', $legacyRbac->role($match[1]));
                }
                if ($method === 'POST' && $path === '/accounts') {
                    $this->rbac->requirePermission($this->user, 'accounts.manage');
                    $this->operationResult($legacyRbac->createAccount($this->user, $this->body()));
                }
                if ($method === 'PUT' && preg_match('~^/accounts/([1-9][0-9]{0,9})$~D', $path, $match)) {
                    $this->rbac->requirePermission($this->user, 'accounts.manage');
                    $this->operationResult($legacyRbac->updateAccount($this->user, $match[1], $this->body()));
                }
                if ($method === 'POST' && $path === '/roles') {
                    $this->rbac->requirePermission($this->user, 'roles.manage');
                    $this->operationResult($legacyRbac->createRole($this->user, $this->body()));
                }
                if ($method === 'PUT' && preg_match('~^/roles/([A-Za-z][A-Za-z0-9_-]{0,19})$~D', $path, $match)) {
                    $this->rbac->requirePermission($this->user, 'roles.manage');
                    $this->operationResult($legacyRbac->updateRole($this->user, $match[1], $this->body()));
                }
                throw new HttpException(404, '管理员或角色接口路径不存在。');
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
                $info = $this->accounts->effectivePermissions($this->actor(), (int) $match[1]);
                $info['legacy'] = $this->identity->describe((int) $match[1], $info['permissions']);
                if ($info['legacy']) {
                    $info['permissions'] = $info['legacy']['permissions'];
                }
                $this->respond(200, 'success', $info);
            }
            if ($method === 'POST' && preg_match('/\A\/accounts\/(0|[1-9][0-9]{0,17})\/legacy-preview\z/D', $path, $match)) {
                $this->rbac->requirePermission($this->user, 'accounts.manage');
                $preview = $this->identity->preview($this->actor(), (int)$match[1], $this->body(), $this->rbac);
                unset($preview['created']);
                $this->respond(200, 'success', $preview);
            }
            if ($method === 'POST' && preg_match('/\A\/accounts\/([1-9][0-9]*)\/legacy\z/D', $path, $match)) {
                $this->rbac->requirePermission($this->user, 'accounts.manage');
                $this->respond(200, '绑定状态已更新。', $this->identity->change($this->actor(), (int) $match[1], $this->body(), $this->rbac));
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
                    $role['linkedMode'] = $this->rbac->linkedMode((int) $role['id']);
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
                    error_log('admin-v2 denied audit unavailable: ' . get_class($auditError) . ' ' . $requestId);
                }
            }
            $this->respond($e->status, $e->getMessage(), null);
        } catch (Throwable $e) {
            error_log('admin-v2 request failed: ' . get_class($e) . ' ' . $e->getCode() . ' ' . $requestId);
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
        header('Access-Control-Allow-Headers: Authorization, Content-Type, X-Request-ID, X-Console-Area');
        header('Access-Control-Allow-Methods: GET, POST, PUT, OPTIONS');
        header('Access-Control-Max-Age: 600');
    }

    private function body(int $limit = 65536): array
    {
        $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($length > $limit) {
            throw new HttpException(413, '请求内容超过允许大小。');
        }
        $raw = file_get_contents('php://input', false, null, 0, $limit + 1) ?: '';
        if (strlen($raw) > $limit) {
            throw new HttpException(413, '请求内容超过允许大小。');
        }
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
        $word = $_GET['keyword'] ?? '';
        if (!is_string($word) || !mb_check_encoding($word,'UTF-8')) throw new HttpException(422,'请填写有效的查询关键词。');
        $keyword = mb_substr(trim($word), 0, 100, 'UTF-8');
        return [$current, $size, $keyword];
    }

    private function dashboard(): array
    {
        $data = ['authors' => null, 'books' => null, 'auditsToday' => null, 'auditIntegrity' => 'read-only'];
        if ($this->rbac->allows((int)$this->user['id'],'system.read')) {
            $data['attention'] = SystemDesk::attention($this->db);
        }
        if ($this->rbac->allows((int) $this->user['id'], 'authors.read')) {
            $authors = $this->legacy->authors($this->user, 1, 1, '');
            $data['authors'] = $authors['connected'] ? $authors['total'] : null;
        }
        if ($this->rbac->allows((int) $this->user['id'], 'books.read')) {
            $books = $this->legacy->books($this->user, 1, 1, '');
            $data['books'] = $books['connected'] ? $books['total'] : null;
        }
        if ($this->rbac->allows((int) $this->user['id'], 'audit.read')) {
            $params = [];
            try {
                $scope = (new AuditView($this->rbac,$this->legacyDb,$this->user))->where($params);
                $data['auditsToday'] = (int) ConsoleOperation::query($this->db,
                    'SELECT COUNT(*) FROM ay_v2_audit_events WHERE occurred_at >= DATE(UTC_TIMESTAMP() + INTERVAL 8 HOUR) - INTERVAL 8 HOUR AND ' . $scope,
                    $params)->fetchColumn();
            } catch (HttpException $e) {
                if ($e->status !== 422) throw $e;
            }
        }
        return $data;
    }

    private function auditPage(): array
    {
        foreach (['actor' => 100, 'role' => 64, 'book' => 100, 'chapter' => 19, 'author' => 100,
            'action' => 100, 'source' => 100, 'result' => 100, 'from' => 64, 'to' => 64, 'q' => 100,
            'request' => 32, 'operation' => 32] as $key => $length) {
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
        $params = ['from_at' => $from->format('Y-m-d H:i:s.u'), 'to_at' => $to->format('Y-m-d H:i:s.u')];
        $view = new AuditView($this->rbac,$this->legacyDb,$this->user);
        $conditions[] = $view->where($params,trim($_GET['book'] ?? ''));
        if (trim($_GET['request'] ?? '') !== '') {
            $conditions[] = 'request_id=:req';
            $params['req'] = trim($_GET['request']);
        }
        if (trim($_GET['operation'] ?? '') !== '') {
            if (!$view->fields || !preg_match('/^[a-f0-9]{32}$/D',trim($_GET['operation']))) {
                throw new HttpException(422,'需摘要权限及完整操作号。');
            }
            $conditions[] = 'operation_key=:operation';
            $params['operation'] = trim($_GET['operation']);
        }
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
                } elseif ($view->super) {
                    $conditions[] = $labelColumn . ' LIKE :' . $key . " ESCAPE '!'";
                    $params[$key] = self::prefixPattern($value);
                } else {
                    throw new HttpException(422,'脱敏审计仅支持按编号搜索人员和作品。');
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
            if (!$view->super) throw new HttpException(422,'脱敏审计不支持按名称筛选。');
            $conditions[] = "(object_label LIKE :q1 ESCAPE '!' OR book_label LIKE :q2 ESCAPE '!' OR author_label LIKE :q3 ESCAPE '!')";
            $params['q1'] = self::prefixPattern($keyword);
            $params['q2'] = self::prefixPattern($keyword);
            $params['q3'] = self::prefixPattern($keyword);
        }
        $where = implode(' AND ', $conditions);
        $count = $this->db->prepare('SELECT COUNT(*) FROM ay_v2_audit_events WHERE ' . $where);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $sql = 'SELECT '.$view->columns().' FROM ay_v2_audit_events WHERE ' . $where . ' ORDER BY occurred_at DESC, id DESC LIMIT :limit OFFSET :offset';
        $query = $this->db->prepare($sql);
        foreach ($params as $key => $value) {
            $query->bindValue(':' . $key, $value, PDO::PARAM_STR);
        }
        $query->bindValue(':limit', $size, PDO::PARAM_INT);
        $query->bindValue(':offset', ($current - 1) * $size, PDO::PARAM_INT);
        $query->execute();
        $records = (new AuditActors($this->db, $this->legacyDb, $this->rbac, $this->user))->labelPage($query->fetchAll());
        foreach ($records as &$record) {
            $record['occurred_at'] = $this->isoTime((string) $record['occurred_at']);
            $record = $view->project($record);
        }
        unset($record);
        return [
            'records' => $records, 'current' => $current, 'size' => $size, 'total' => $total,
            'site' => $view->site, 'fields' => $view->fields,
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
        require_once dirname(__DIR__, 2) . '/include/channel-audit.php';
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
        $endpoint = $filters['endpoint'];
        if ($endpoint !== '') {
            if (!in_array($endpoint, \ChannelAudit::ROUTES, true)) {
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
            $sql = "SELECT id, event_id, occurred_at, actor_type, actor_id, object_id, book_id, result, detail_json, ip_address, request_id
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
                    'channel_verified' => $record['actor_type'] === 'channel' && ($detail['channel_verified'] ?? false) === true,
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
                    'reason' => in_array($detail['reason'] ?? null, \ChannelAudit::REASONS, true) ? $detail['reason'] : '',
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
            $actions=array_values(array_filter(['authors.status.manage','authors.message'],fn(string $p):bool=>$this->rbac->allows($userId,$p)));
            $add('/admin/authors', 'AdminAuthors', '/admin/authors', '作者管理', 'ri:user-star-line', 'authors.read', $actions);
        }
        if ($this->identity->unified && $this->rbac->allows($userId, 'authors.message')) {
            $add('/admin/author-messages', 'AdminAuthorMessages', '/admin/author-messages', '作者站内信', 'ri:mail-send-line', 'authors.message');
        }
        if ($this->rbac->allows($userId, 'books.read')) {
            $actions = $this->rbac->allows($userId, BookDisplay::PERMISSION) ? [BookDisplay::PERMISSION] : [];
            $add('/admin/books', 'AdminBooks', '/admin/books', '作品管理', 'ri:book-2-line', 'books.read', $actions);
            if ($this->rbac->allows($userId, 'chapters.read') || $this->rbac->allows($userId, 'books.review')) {
                $add('/admin/review', 'AdminReview', '/admin/review', '审稿工作台', 'ri:edit-box-line', 'books.read');
            }
        }
        if ($this->rbac->allows($userId, 'club.read')) {
            $add('/admin/club', 'AdminClub', '/admin/club', '书友圈', 'ri:discuss-line', 'club.read');
        }
        if ($this->rbac->allows($userId, 'comments.read') && $this->rbac->allows($userId, 'books.read')) {
            $add('/admin/comments', 'AdminComments', '/admin/comments', '评论与段评举报', 'ri:chat-quote-line', 'comments.read');
        }
        if ($this->rbac->allows($userId, 'members.read')) {
            $add('/admin/members', 'AdminMembers', '/admin/members', '普通会员', 'ri:group-line', 'members.read');
        }
        if ($this->rbac->allows($userId, 'orders.read') || $this->rbac->allows($userId,'withdrawals.read')) {
            $add('/admin/orders', 'AdminOrders', '/admin/orders', '充值与提现', 'ri:receipt-line', 'orders.read');
        }
        if ($this->rbac->allows($userId, 'books.read')) {
            foreach ([['contracts','AdminContracts','作品签约','ri:file-text-line'],
                ['channels','AdminChannels','渠道授权','ri:share-box-line'],
                ['royalties','AdminRoyalties','稿费结算','ri:money-cny-box-line']] as [$slug,$key,$title,$icon]) {
                if ($this->rbac->allows($userId, $slug.'.read')) {
                    $add('/admin/'.$slug, $key, '/admin/'.$slug, $title, $icon, $slug.'.read');
                }
            }
        }
        if ($this->legacyDb && $this->user) {
            $catalog = new Catalog($this->legacyDb,$this->rbac,new ConsoleOperation($this->db,$this->rbac,$this->audit));
            $groups = array_column($catalog->resources($this->user),'group');
            foreach ([['website','AdminWebsite','网站与搜索','ri:global-line',['site']],
                ['catalog','AdminCatalog','栏目与内容','ri:folder-2-line',['catalog','schema']],
                ['assets','AdminAssets','运营资源','ri:stack-line',['assets','orders','system']],
                ['releases','AdminReleases','App 版本','ri:smartphone-line',['app']]] as [$slug,$key,$title,$icon,$types]) {
                if (array_intersect($types,$groups)) $add('/admin/'.$slug,$key,'/admin/'.$slug,$title,$icon,$types[0].'.read');
            }
        }
        if ($this->identity->unified) {
            if ($this->rbac->allows($userId, 'accounts.read')) {
                $add('/admin/accounts','AdminAccounts','/admin/accounts','管理员','ri:admin-line','accounts.read');
            }
            if ($this->rbac->allows($userId, 'roles.read')) {
                $add('/admin/roles','AdminRoles','/admin/roles','角色与权限','ri:user-settings-line','roles.read');
            }
        } elseif ($this->rbac->isSuperAdmin($userId) && $this->rbac->allows($userId, 'accounts.read')) {
            $add('/admin/accounts', 'AdminAccounts', '/admin/accounts', '后台账号管理', 'ri:admin-line', 'accounts.read', ['accounts.manage']);
        }
        if (!$this->identity->unified && $this->rbac->isSuperAdmin($userId) && $this->rbac->allows($userId, 'roles.read')) {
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
        if ($this->rbac->allows($userId,'system.read')) {
            $add('/admin/system','AdminSystem','/admin/system','运行与复核','ri:heart-pulse-line','system.read');
        }
        if ($this->rbac->allows($userId,'media.read')) {
            $add('/admin/media','AdminMedia','/admin/media','图片素材','ri:image-line','media.read');
        }
        return $menus;
    }

    private function requiredReader(): PDO
    {
        return $this->legacyDb ?? throw new HttpException(503, '请配置旧站业务只读连接。');
    }

    private function operationResult(array $result): never
    {
        $ok = $result['state'] === 'success';
        $this->respond($ok ? 200 : 202, $ok ? '已提交。' : '结果待复核，请勿重复提交。', $result);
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
