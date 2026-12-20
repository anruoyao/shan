<?php
declare(strict_types=1);

defined('ROOT_PATH') || exit;
$clubTargetId = (int) ($content['id'] ?? 0);
$clubTargetOwn = (int) ($content['author_id'] ?? 0) === (int) ($viewer['id'] ?? 0);
$clubTargetIsRepost = $targetType === 'repost';
$clubTargetLabel = $clubTargetIsRepost ? '转发' : '回复';
$clubTargetEdit = $clubTargetOwn ? (string) ($content['editUrl'] ?? '') : '';
$clubTargetDelete = $clubTargetOwn ? (string) ($content['deleteUrl'] ?? '') : '';
$clubTargetReport = !$clubTargetOwn ? (string) ($content['reportUrl'] ?? '') : '';
$clubTargetVersion = (int) ($content['version'] ?? 0);
$clubEditingTarget = (int) ($draft[$clubTargetIsRepost ? 'repostEdit' : 'replyEdit'] ?? 0) === $clubTargetId;
$clubEditingStale = $clubEditingTarget && (!empty($draft['stale']) || (int) ($draft['version'] ?? 0) !== $clubTargetVersion);
$clubEditBody = $clubEditingTarget ? ($draft[$clubTargetIsRepost ? 'repostBody' : 'replyBody'] ?? '') : ($content['body'] ?? '');
$clubReportingTarget = ($draft['reportType'] ?? '') === $targetType && (int) ($draft['reportId'] ?? 0) === $clubTargetId;
?>
<?php if ($clubTargetId > 0 && ($clubTargetEdit !== '' || $clubTargetDelete !== '' || $clubTargetReport !== '')): ?>
    <div class="club-content-actions club-repost-content-actions">
        <?php if ($clubTargetEdit !== ''): ?>
            <details class="club-disclosure"<?= $clubEditingTarget ? ' open' : '' ?>>
                <summary>编辑<?= sh_club_e($clubTargetLabel) ?></summary>
                <?php if ($clubEditingStale): ?>
                    <div class="club-disclosure-panel">
                        <p class="club-muted">当前版本已更新。请先复制草稿，再重新打开页面。</p>
                        <label class="club-field">未保存的草稿
                            <textarea rows="4" readonly>
<?= sh_club_e($clubEditBody) ?></textarea>
                        </label>
                    </div>
                <?php else: ?>
                    <form class="club-form club-disclosure-panel" method="post" action="<?= sh_club_e($clubTargetEdit) ?>">
                        <input type="hidden" name="csrf" value="<?= sh_club_e($csrf) ?>">
                        <input type="hidden" name="version" value="<?= sh_club_e($clubTargetVersion) ?>">
                        <label class="club-field">修改<?= sh_club_e($clubTargetLabel) ?> <span class="club-muted">1～1,000 字</span>
                            <textarea name="body" rows="4" required>
<?= sh_club_e($clubEditBody) ?></textarea>
                        </label>
                        <div><button class="club-button" type="submit">保存修改</button></div>
                    </form>
                <?php endif; ?>
            </details>
        <?php endif; ?>
        <?php if ($clubTargetDelete !== ''): ?>
            <details class="club-disclosure">
                <summary>删除<?= sh_club_e($clubTargetLabel) ?></summary>
                <form class="club-form club-disclosure-panel" method="post" action="<?= sh_club_e($clubTargetDelete) ?>">
                    <input type="hidden" name="csrf" value="<?= sh_club_e($csrf) ?>">
                    <input type="hidden" name="version" value="<?= sh_club_e($clubTargetVersion) ?>">
                    <p>删除后，<?= $clubTargetIsRepost ? '这条转发及其评论' : '这条回复' ?>将不再公开，也不能自行恢复。</p>
                    <div><button class="club-button" type="submit">确认删除<?= sh_club_e($clubTargetLabel) ?></button></div>
                </form>
            </details>
        <?php endif; ?>
        <?php if ($clubTargetReport !== ''): ?>
            <details class="club-disclosure"<?= $clubReportingTarget ? ' open' : '' ?>>
                <summary>举报<?= sh_club_e($clubTargetLabel) ?></summary>
                <form class="club-form club-disclosure-panel" method="post" action="<?= sh_club_e($clubTargetReport) ?>">
                    <input type="hidden" name="csrf" value="<?= sh_club_e($csrf) ?>">
                    <input type="hidden" name="target_type" value="<?= sh_club_e($targetType) ?>">
                    <input type="hidden" name="target_id" value="<?= sh_club_e($clubTargetId) ?>">
                    <label class="club-field">举报理由
                        <select name="reason" required>
                            <option value="">请选择</option>
                            <?php foreach (\app\home\model\ClubModel::REPORT_REASONS as $reason => $label): ?>
                                <option value="<?= sh_club_e($reason) ?>"<?= $clubReportingTarget && $reason === ($draft['reportReason'] ?? '') ? ' selected' : '' ?>><?= sh_club_e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="club-field">补充说明 <span class="club-muted">选填，最多 200 字</span>
                        <textarea name="note" rows="3">
<?= sh_club_e($clubReportingTarget ? ($draft['reportNote'] ?? '') : '') ?></textarea>
                    </label>
                    <div><button class="club-button" type="submit">提交举报</button></div>
                </form>
            </details>
        <?php endif; ?>
    </div>
<?php endif; ?>
