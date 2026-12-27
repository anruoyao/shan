<?php
declare(strict_types=1);

require_once __DIR__.'/admin-commit-audit.fun.php';

/** Metadata-only acknowledgements from the original controllers. Never import SQL,
 * form fields, legacy log strings, URLs, or values of flags into the event. */
function sh_admin_desk_events(string $action, array $ids): array
{
    static $allowed = [
        'site' => ['updated'], 'settings' => ['submitted','search_saved'],
        'category' => ['created','updated','deleted','enabled','disabled','recommendations_saved'],
        'topic' => ['created','updated','deleted','sorted','enabled','disabled'],
        'placement' => ['created','updated','deleted','enabled','disabled','cleared'],
        'promotion' => ['created','updated','deleted','enabled','disabled'],
        'link' => ['created','updated','deleted','sorted'],
        'slide' => ['created','updated','deleted','sorted'],
        'app_release' => ['created','updated','deleted','enabled','disabled'],
        'distribution' => ['replaced','granted','revoked'],
    ];
    [$kind, $verb] = array_pad(explode('.', $action, 2), 2, '');
    if (!in_array($verb, $allowed[$kind] ?? [], true)) return [];
    $events = [];
    foreach ($ids as $id) {
        if ((!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]{0,18}$/D', (string)$id)) continue;
        $events[] = [
            'action'=>'legacy.'.$action, 'object_type'=>$kind, 'object_id'=>(string)$id,
            'book_id'=>$kind === 'distribution' ? (string)$id : '',
            'description'=>$verb === 'submitted' ? '旧后台参数处理已返回，不代表每项均有改动。' : '旧后台主操作返回成功，未采集表单内容或关联数据。',
        ];
    }
    return $events;
}

/** Call immediately after a successful INSERT (null ID), a changed row, or the
 * corresponding success branch. This hook owns neither the primary transaction nor its response. */
function sh_admin_desk_receipt($driver, string $action, $ids): void
{
    if ($ids === []) return;
    try {
        if ($ids === null) $ids = $driver->insertId();
        if (!sh_legacy_admin_write_committed($driver)) throw new RuntimeException();
        require_once __DIR__.'/admin-audit.fun.php';
        $ids = is_array($ids) ? $ids : [$ids];
        foreach (array_chunk($ids, 50) as $chunk) {
            $events = sh_admin_desk_events($action, $chunk);
            if ($events && !sh_admin_audit_append_batch($events, false)) throw new RuntimeException();
            if (count($chunk) !== count($events)) error_log('旧后台运营回执存在无法确认的目标。');
        }
    } catch (Throwable $ignored) {
        error_log('旧后台运营操作审计未确认。');
    }
}
