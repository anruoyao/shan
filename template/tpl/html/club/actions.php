<?php
declare(strict_types=1);

defined('ROOT_PATH') || exit;
$targetId = (int) $content['id'];
$targetOwn = (int) $content['author_id'] === (int) $viewer['id'];
$targetLabel = $targetType === 'topic' ? '帖子' : '回复';
$targetUrl = $targetType === 'topic' ? $topicUrl : '/club/replies/' . $targetId . '/';
?>
<div class="club-content-actions">
    <?php if ($targetOwn): ?>
        <?php if ($targetType === 'topic'): ?>
            <a href="<?= sh_club_e($targetUrl . 'edit/') ?>">编辑帖子</a>
        <?php else:
            $editingReply = ($draft['replyEdit'] ?? 0) === $targetId;
            $replyStale = $editingReply && ($draft['stale'] || $draft['version'] !== (int) $content['version']);
        ?>
            <details class="club-disclosure"<?= $editingReply ? ' open' : '' ?>>
                <summary>编辑回复</summary>
                <div class="club-disclosure-panel">
                    <?php if ($replyStale): ?>
                        <p class="club-muted">当前版本已更新。可先复制下方草稿，再<a href="<?= sh_club_e($this->replyUrl((int) $content['topic_id'], $targetId)) ?>">重新加载这条回复</a>。</p>
                        <label class="club-field">未保存的回复
                            <textarea rows="4" readonly>
<?= sh_club_e($draft['replyBody']) ?></textarea>
                        </label>
                    <?php else: ?>
                        <form class="club-form" method="post" action="<?= sh_club_e($targetUrl . 'edit/') ?>">
                            <input type="hidden" name="csrf" value="<?= sh_club_e($csrf) ?>">
                            <input type="hidden" name="version" value="<?= sh_club_e($content['version']) ?>">
                            <label class="club-field">修改回复 <span class="club-muted">1～1,000 字</span>
                                <textarea name="body" rows="4" required>
<?= sh_club_e($editingReply ? $draft['replyBody'] : $content['body']) ?></textarea>
                            </label>
                            <div><button class="club-button" type="submit">保存回复</button></div>
                        </form>
                    <?php endif; ?>
                </div>
            </details>
        <?php endif; ?>
        <details class="club-disclosure">
            <summary>删除<?= sh_club_e($targetLabel) ?></summary>
            <form class="club-form club-disclosure-panel" method="post" action="<?= sh_club_e($targetUrl . 'delete/') ?>">
                <input type="hidden" name="csrf" value="<?= sh_club_e($csrf) ?>">
                <input type="hidden" name="version" value="<?= sh_club_e($content['version']) ?>">
                <p>删除后，<?= $targetType === 'topic' ? '此帖及其全部回复' : '这条回复' ?>将不再公开，也不能自行恢复。</p>
                <div><button class="club-button club-button--danger" type="submit">确认删除<?= sh_club_e($targetLabel) ?></button></div>
            </form>
        </details>
    <?php else:
        $reporting = ($draft['reportType'] ?? '') === $targetType && ($draft['reportId'] ?? 0) === $targetId;
        $selectedReason = $reporting ? $draft['reportReason'] : '';
    ?>
        <details class="club-disclosure"<?= $reporting ? ' open' : '' ?>>
            <summary>举报<?= sh_club_e($targetLabel) ?></summary>
            <form class="club-form club-disclosure-panel" method="post" action="/club/reports/">
                <input type="hidden" name="csrf" value="<?= sh_club_e($csrf) ?>">
                <input type="hidden" name="target_type" value="<?= sh_club_e($targetType) ?>">
                <input type="hidden" name="target_id" value="<?= sh_club_e($targetId) ?>">
                <label class="club-field">举报理由
                    <select name="reason" required>
                        <option value="">请选择</option>
                        <?php foreach (\app\home\model\ClubModel::REPORT_REASONS as $reason => $label): ?>
                            <option value="<?= sh_club_e($reason) ?>"<?= $reason === $selectedReason ? ' selected' : '' ?>><?= sh_club_e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="club-field">补充说明 <span class="club-muted">选填，最多 200 字</span>
                    <textarea name="note" rows="3">
<?= sh_club_e($reporting ? $draft['reportNote'] : '') ?></textarea>
                </label>
                <div><button class="club-button" type="submit">提交举报</button></div>
            </form>
        </details>
    <?php endif; ?>
</div>
