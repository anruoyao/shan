<?php
declare(strict_types=1);

// Observation only. Never change the original write, commit it, or infer a sequence of generated IDs.
function sh_legacy_admin_write_committed(object $model): bool
{
    try {
        if (\core\basic\Config::get('database.type') !== 'mysqli' || \core\basic\Config::get('database.transaction')) {
            return false;
        }
        $result = $model->query('SELECT @@SESSION.autocommit', 'master', null, true);
        if (!is_object($result)) return false;
        try {
            $row = $result->fetch_row();
            return is_array($row) && (string) $row[0] === '1';
        } finally {
            $result->free();
        }
    } catch (Throwable $ignored) {
        return false;
    }
}

/** Only call for primary rows actually inserted by the legacy operation. The batch
 * insert can fall back to individual statements; its single receipt is not a range. */
function sh_legacy_admin_content_receipts(array $copies, int $submitted = 0): array
{
    $events = [];
    foreach ($copies as $copy) {
        $id = (string) ($copy['id'] ?? '');
        $source = (string) ($copy['source'] ?? '');
        if (!preg_match('/^[1-9][0-9]{0,18}$/D', $id)) continue;
        if (!$submitted && !preg_match('/^[1-9][0-9]{0,18}$/D', $source)) continue;
        $novel = !$submitted && (string) ($copy['model'] ?? '') === '18';
        $events[] = [
            'action' => $submitted ? 'content.batch_insert_receipt' : 'content.copied',
            'object_type' => $novel ? 'book' : 'content', 'object_id' => $id,
            'book_id' => $novel ? $id : '',
            'description' => $submitted ? '批量新增返回主记录编号；提交数量不等于已核验行数。' : '旧后台复制了内容主记录。',
            'detail' => $submitted ? ['submitted' => $submitted, 'confirmed_ids' => 1]
                : ['source_id' => $source, 'includes_extension' => !empty($copy['extended'])],
        ];
        if ($submitted) break;
    }
    return $events;
}

function sh_legacy_admin_content_audit(object $model, array $copies, int $submitted = 0): void
{
    if (!$copies) return;
    try {
        if (!sh_legacy_admin_write_committed($model)) throw new RuntimeException();
        foreach (array_chunk($copies, 50) as $chunk) {
            $events = sh_legacy_admin_content_receipts($chunk, $submitted);
            if (!$events || !sh_admin_audit_append_batch($events, false)) throw new RuntimeException();
            if ($submitted) break;
        }
    } catch (Throwable $ignored) {
        error_log('旧后台内容复制或批量创建审计未确认。');
    }
}
