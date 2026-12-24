<?php
/** Account-synchronised drafts for new author chapters. */
defined('IS_INDEX') || exit('Forbidden');

function app_api_author_drafts_table_ready(): bool
{
    static $ready;
    if ($ready === true) return true;
    $table = app_api_author_one("select TABLE_NAME from information_schema.TABLES
        where TABLE_SCHEMA=DATABASE() and TABLE_NAME='ay_author_chapter_draft' limit 1");
    $key = app_api_author_one("select COLUMN_NAME from information_schema.COLUMNS
        where TABLE_SCHEMA=DATABASE() and TABLE_NAME='ay_author_chapter_draft' and COLUMN_NAME='create_key' limit 1");
    $revision = app_api_author_one("select COLUMN_NAME from information_schema.COLUMNS
        where TABLE_SCHEMA=DATABASE() and TABLE_NAME='ay_author_chapter_draft' and COLUMN_NAME='revision' limit 1");
    $bodyFormat = app_api_author_one("select COLUMN_NAME from information_schema.COLUMNS
        where TABLE_SCHEMA=DATABASE() and TABLE_NAME='ay_author_chapter_draft' and COLUMN_NAME='body_format' limit 1");
    $legacyRevision = app_api_author_one("select COLUMN_NAME from information_schema.COLUMNS
        where TABLE_SCHEMA=DATABASE() and TABLE_NAME='ay_author_draft' and COLUMN_NAME='revision' limit 1");
    $ready = PHP_INT_SIZE >= 8 && $table && $key && $revision && $bodyFormat && $legacyRevision;
    return $ready;
}

function app_api_author_drafts_require_ready(): void
{
    if (!app_api_author_drafts_table_ready()) {
        app_api_author_error(503, '云端草稿功能尚未升级，请稍后重试');
    }
}

function app_api_author_draft_create_key($raw): string
{
    if (!is_string($raw) || preg_match('/\A[a-f0-9]{32}\z/D', $raw) !== 1) {
        app_api_author_error(400, '草稿标识格式有误');
    }
    return $raw;
}

function app_api_author_legacy_draft_key(int $uid, int $bookId, int $draftId): string
{
    return md5('legacy-author-draft:' . $uid . ':' . $bookId . ':' . $draftId);
}

function app_api_author_draft_revision($raw, bool $optional = false): ?int
{
    if ($raw === null && $optional) return null;
    if (is_int($raw) && $raw >= 0) return $raw;
    if (!is_string($raw) || preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $raw) !== 1
        || strlen($raw) > 18) {
        app_api_author_error(400, '草稿版本号格式有误');
    }
    return (int) $raw;
}

function app_api_author_draft_row($row): array
{
    $updatedAt = (string) ($row['updated_at'] ?? '');
    $timestamp = $updatedAt !== '' ? strtotime($updatedAt) : false;
    $content = (string) ($row['content'] ?? '');
    if ((int) ($row['body_format'] ?? 0) === 0) {
        // Browser drafts can contain legacy editor HTML. App drafts are marked
        // plain text so literal angle-bracket prose round-trips unchanged.
        $content = author_chapter_editor_text(author_chapter_editor_html($content));
    }
    return array(
        'id' => (int) ($row['id'] ?? 0),
        'account_id' => (int) ($row['uid'] ?? 0),
        'book_id' => (int) ($row['book_id'] ?? 0),
        'create_key' => (string) ($row['create_key'] ?? ''),
        'title' => app_api_author_display_text($row['title'] ?? ''),
        'content' => $content,
        'author_say' => app_api_author_display_text($row['author_say'] ?? ''),
        'picker_muted' => (int) ($row['picker_muted'] ?? 0) === 1,
        'revision' => (int) ($row['revision'] ?? 0),
        'updated_at' => $updatedAt,
        'updated_at_ms' => $timestamp === false ? 0 : $timestamp * 1000,
    );
}

function app_api_author_draft_find_by_key($uid, $bookId, string $key, bool $lock = false): array
{
    $sqlKey = author_sql_text($key);
    return app_api_author_one("select id,uid,book_id,create_key,title,content,author_say,picker_muted,revision,body_format,updated_at
        from ay_author_chapter_draft where uid=$uid and book_id=$bookId and create_key=$sqlKey limit 1" . ($lock ? ' for update' : ''));
}

function app_api_author_legacy_draft_find($uid, $bookId, string $key, bool $lock = false): array
{
    $sqlKey = author_sql_text($key);
    return app_api_author_one("select id,uid,book_id,md5(concat('legacy-author-draft:',uid,':',book_id,':',id)) as create_key,
        title,content,author_say,picker_muted,revision,0 as body_format,updated_at,created_at
        from ay_author_draft where uid=$uid and book_id=$bookId and xid=0
        and md5(concat('legacy-author-draft:',uid,':',book_id,':',id))=$sqlKey limit 1" . ($lock ? ' for update' : ''));
}

function app_api_author_drafts_list($uid, $user): array
{
    app_api_author_drafts_require_ready();
    $bookId = app_api_author_id(app_api_input('book_id'), '作品ID');
    app_api_author_owned_book($uid, $bookId);
    $afterId = app_api_author_id(app_api_input('after_id') ?? 0, '草稿游标', true);
    $includeMutedRaw = app_api_input('include_muted');
    $includeMuted = in_array($includeMutedRaw, array(1, '1', true), true);
    $mutedFilter = $includeMuted ? '' : ' and picker_muted=0';
    $result = app_api_author_query("select id,uid,book_id,create_key,title,content,author_say,picker_muted,revision,body_format,updated_at from (
        select id,uid,book_id,md5(concat('legacy-author-draft:',uid,':',book_id,':',id)) as create_key,
            title,content,author_say,picker_muted,revision,0 as body_format,updated_at
        from ay_author_draft where uid=$uid and book_id=$bookId and xid=0
        union all
        select id,uid,book_id,create_key,title,content,author_say,picker_muted,revision,body_format,updated_at
        from ay_author_chapter_draft where uid=$uid and book_id=$bookId
    ) author_drafts where id>$afterId$mutedFilter order by id asc limit 51");
    $drafts = array();
    $hasMore = false;
    $nextAfterId = 0;
    while ($row = $result->fetch_assoc()) {
        if (count($drafts) === 50) {
            $hasMore = true;
            break;
        }
        $drafts[] = app_api_author_draft_row($row);
        $nextAfterId = (int) ($row['id'] ?? 0);
    }
    $result->free();
    return array(
        'account_id' => (int) $uid,
        'book_id' => $bookId,
        'drafts' => $drafts,
        'has_more' => $hasMore,
        'next_after_id' => $hasMore ? $nextAfterId : 0,
    );
}

function app_api_author_draft_matches_revision($uid, $bookId, string $key, int $expectedRevision): bool
{
    $current = app_api_author_draft_find_by_key($uid, $bookId, $key, true);
    if ($current) return (int) ($current['revision'] ?? 0) === $expectedRevision;
    $legacy = app_api_author_legacy_draft_find($uid, $bookId, $key, true);
    if ($legacy) return (int) ($legacy['revision'] ?? 0) === $expectedRevision;
    return $expectedRevision === 0;
}

function app_api_author_draft_version(array $current, array $legacy): int
{
    if ($current) return (int) ($current['revision'] ?? 0);
    if ($legacy) return (int) ($legacy['revision'] ?? 0);
    return 0;
}

/** Keep draft prose/title out of immutable audit payloads. */
function app_api_author_draft_audit_snapshot(array $draft, string $storage): array
{
    $summary = static function ($value): array {
        $text = (string) $value;
        return array('bytes' => strlen($text), 'sha256' => hash('sha256', $text));
    };
    return array(
        'draft_id' => (int) ($draft['id'] ?? 0),
        'storage' => $storage,
        'revision' => (int) ($draft['revision'] ?? 0),
        'picker_muted' => (int) ($draft['picker_muted'] ?? 0) === 1,
        'title' => $summary($draft['title'] ?? ''),
        'content' => $summary($draft['content'] ?? ''),
        'author_say' => $summary($draft['author_say'] ?? ''),
    );
}

function app_api_author_draft_audit_event(string $action, int $bookId, string $key, array $before, array $after, string $description): array
{
    return array(
        'action' => $action,
        'object_type' => 'chapter_draft',
        'object_id' => $key,
        'object_label' => '作品 #' . $bookId . ' 的章节草稿',
        'book_id' => (string) $bookId,
        'book_label' => '作品 #' . $bookId,
        'description' => $description,
        'before' => $before ?: null,
        'after' => $after ?: null,
    );
}

function app_api_author_drafts_mutate($uid, $user): array
{
    global $dsql;
    app_api_author_drafts_require_ready();
    $body = app_api_body();
    $action = $body['action'] ?? null;
    if (!is_string($action) || !in_array($action, array('save', 'mute', 'delete'), true)) {
        app_api_author_error(400, '草稿操作无效');
    }
    $bookId = app_api_author_id($body['book_id'] ?? null, '作品ID');
    app_api_author_can_write($uid);
    // Locking the owned book serializes create-key upserts for this work.
    $book = app_api_author_owned_book($uid, $bookId, true);
    $key = app_api_author_draft_create_key($body['create_key'] ?? null);
    $bookLabel = app_api_author_display_text($book['title'] ?? '');

    if ($action === 'delete') {
        $draft = app_api_author_draft_find_by_key($uid, $bookId, $key, true);
        $storage = $draft ? 'app_cloud' : 'legacy_web';
        if (!$draft) $draft = app_api_author_legacy_draft_find($uid, $bookId, $key, true);
        if (!$draft) {
            return array('account_id' => (int) $uid, 'book_id' => $bookId, 'create_key' => $key, 'deleted' => false);
        }
        $before = app_api_author_draft_audit_snapshot($draft, $storage);
        $keySql = author_sql_text($key);
        if ($storage === 'app_cloud') {
            $deleted = $dsql->amd("delete from ay_author_chapter_draft where uid=$uid and book_id=$bookId and create_key=$keySql and revision=" . (int) $draft['revision'] . " limit 1", null, true);
        } else {
            $legacyId = (int) $draft['id'];
            $deleted = $dsql->amd("delete from ay_author_draft where uid=$uid and book_id=$bookId and xid=0 and id=$legacyId limit 1", null, true);
        }
        if ($deleted) {
            $GLOBALS['app_api_author_audit_events'][] = app_api_author_draft_audit_event(
                'author.draft.deleted', $bookId, $key, $before, array(), '作者删除了一份章节草稿。'
            );
        }
        return array('account_id' => (int) $uid, 'book_id' => $bookId, 'create_key' => $key, 'deleted' => (bool) $deleted);
    }

    $current = app_api_author_draft_find_by_key($uid, $bookId, $key, true);
    if ($action === 'mute') {
        $legacy = $current ? array() : app_api_author_legacy_draft_find($uid, $bookId, $key, true);
        if (!$current && !$legacy) app_api_author_error(404, '草稿不存在或无权访问');
        $mutedRaw = $body['muted'] ?? null;
        if (!in_array($mutedRaw, array(0, 1, '0', '1', false, true), true)) {
            app_api_author_error(400, '提醒设置格式有误');
        }
        $muted = in_array($mutedRaw, array(1, '1', true), true) ? 1 : 0;
        $before = app_api_author_draft_audit_snapshot($current ?: $legacy, $current ? 'app_cloud' : 'legacy_web');
        $keySql = author_sql_text($key);
        if ($current) {
            $dsql->amd("update ay_author_chapter_draft set picker_muted=$muted,revision=revision+1
                where uid=$uid and book_id=$bookId and create_key=$keySql limit 1", null, true);
        } else {
            $legacyId = (int) $legacy['id'];
            $title = author_sql_text((string) $legacy['title']);
            $content = author_sql_text((string) $legacy['content']);
            $say = author_sql_text((string) $legacy['author_say']);
            $updatedAt = author_sql_text((string) $legacy['updated_at']);
            $createdAt = author_sql_text((string) $legacy['created_at']);
            $revision = (int) $legacy['revision'] + 1;
            if (!$dsql->amd("insert into ay_author_chapter_draft (uid,book_id,create_key,title,content,author_say,picker_muted,body_format,revision,updated_at,created_at)
                values ($uid,$bookId,$keySql,$title,$content,$say,$muted,0,$revision,$updatedAt,$createdAt)", null, true)
                || !$dsql->amd("delete from ay_author_draft where uid=$uid and book_id=$bookId and xid=0 and id=$legacyId limit 1", null, true)) {
                app_api_author_error(500, '草稿升级失败，请重试');
            }
        }
        $saved = app_api_author_draft_find_by_key($uid, $bookId, $key);
        if (!$saved) app_api_author_error(500, '草稿提醒设置失败，请重试');
        $GLOBALS['app_api_author_audit_events'][] = app_api_author_draft_audit_event(
            'author.draft.reminder_changed', $bookId, $key, $before,
            app_api_author_draft_audit_snapshot($saved, 'app_cloud'), '作者修改了章节草稿提醒设置。'
        );
        return array('account_id' => (int) $uid, 'book_id' => $bookId, 'draft' => app_api_author_draft_row($saved));
    }

    if (!array_key_exists('expected_revision', $body)) {
        app_api_author_error(400, '缺少草稿版本号');
    }
    $expectedRevision = app_api_author_draft_revision($body['expected_revision']);
    $legacy = $current ? array() : app_api_author_legacy_draft_find($uid, $bookId, $key, true);
    $actualRevision = app_api_author_draft_version($current, $legacy);
    $before = $current
        ? app_api_author_draft_audit_snapshot($current, 'app_cloud')
        : ($legacy ? app_api_author_draft_audit_snapshot($legacy, 'legacy_web') : array());
    $title = app_api_author_string($body['title'] ?? null, '章节标题', 255);
    $content = app_api_author_string($body['content'] ?? null, '章节正文', 50000, true, true);
    $say = app_api_author_string($body['author_say'] ?? '', '作者的话', 500, false, true);
    $sqlTitle = author_sql_text(strip_tags($title));
    $sqlContent = author_sql_text($content);
    $sqlSay = author_sql_text(strip_tags($say));
    $now = get_datetime();
    $keySql = author_sql_text($key);
    $mutedRaw = $body['muted'] ?? 0;
    if (!in_array($mutedRaw, array(0, 1, '0', '1', false, true), true)) {
        app_api_author_error(400, '提醒设置格式有误');
    }
    $muted = in_array($mutedRaw, array(1, '1', true), true) ? 1 : 0;
    if ($current && $expectedRevision === max(0, $actualRevision - 1)
        && (int) ($current['body_format'] ?? 0) === 1
        && (string) ($current['title'] ?? '') === strip_tags($title)
        && (string) ($current['content'] ?? '') === $content
        && (string) ($current['author_say'] ?? '') === strip_tags($say)
        && (int) ($current['picker_muted'] ?? 0) === $muted) {
        // A lost response after initial create can safely retry with revision 0.
        return array('account_id' => (int) $uid, 'book_id' => $bookId, 'draft' => app_api_author_draft_row($current));
    }
    if ($expectedRevision !== $actualRevision) {
        app_api_author_error(409, ($current || $legacy) ? '云端草稿已在另一设备更新，请先同步后再保存' : '云端草稿已被删除，请先同步草稿箱');
    }
    if ($legacy) {
        if ($expectedRevision !== $actualRevision) {
            app_api_author_error(409, '云端草稿已更新，请同步后再保存');
        }
        $legacyId = (int) $legacy['id'];
        $revision = $actualRevision + 1;
        $createdAt = author_sql_text((string) $legacy['created_at']);
        if (!$dsql->amd("insert into ay_author_chapter_draft (uid,book_id,create_key,title,content,author_say,picker_muted,body_format,revision,updated_at,created_at)
            values ($uid,$bookId,$keySql,$sqlTitle,$sqlContent,$sqlSay,$muted,1,$revision,'$now',$createdAt)", null, true)
            || !$dsql->amd("delete from ay_author_draft where uid=$uid and book_id=$bookId and xid=0 and id=$legacyId limit 1", null, true)) {
            app_api_author_error(500, '草稿升级失败，请重试');
        }
        $saved = app_api_author_draft_find_by_key($uid, $bookId, $key);
        if (!$saved || (int) $saved['revision'] !== $revision) {
            app_api_author_error(409, '云端草稿已更新，请同步后再保存');
        }
    } elseif ($current) {
        $revision = $actualRevision + 1;
        $dsql->amd("update ay_author_chapter_draft set title=$sqlTitle,content=$sqlContent,author_say=$sqlSay,
            body_format=1,revision=$revision,updated_at='$now' where uid=$uid and book_id=$bookId and create_key=$keySql and revision=$actualRevision limit 1", null, true);
        $saved = app_api_author_draft_find_by_key($uid, $bookId, $key);
        if (!$saved || (int) $saved['revision'] !== $revision) {
            app_api_author_error(409, '云端草稿已更新，请同步后再保存');
        }
    } else {
        $dsql->amd("insert into ay_author_chapter_draft (uid,book_id,create_key,title,content,author_say,picker_muted,body_format,revision,updated_at,created_at)
            values ($uid,$bookId,$keySql,$sqlTitle,$sqlContent,$sqlSay,$muted,1,1,'$now','$now')", null, true);
        $saved = app_api_author_draft_find_by_key($uid, $bookId, $key);
        if (!$saved) app_api_author_error(500, '云端草稿保存失败');
    }
    $after = app_api_author_draft_audit_snapshot($saved, 'app_cloud');
    $GLOBALS['app_api_author_audit_events'][] = app_api_author_draft_audit_event(
        $current || $legacy ? 'author.draft.updated' : 'author.draft.created',
        $bookId,
        $key,
        $before,
        $after,
        $current || $legacy ? '作者保存了章节草稿。' : '作者新建了一份章节草稿。'
    );
    return array('account_id' => (int) $uid, 'book_id' => $bookId, 'draft' => app_api_author_draft_row($saved));
}

function app_api_author_drafts(): void
{
    app_api_author_private_headers();
    if (app_api_method() === 'GET') {
        app_api_author_run('app_api_author_drafts_list');
        return;
    }
    if (app_api_method() === 'POST') {
        app_api_author_run('app_api_author_drafts_mutate', true);
        return;
    }
    app_api_fail(405, '请使用 GET 或 POST 请求');
}
