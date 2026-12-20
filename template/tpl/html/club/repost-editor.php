<?php
declare(strict_types=1);

defined('ROOT_PATH') || exit;
$sourceTopic = $data['topic'] ?? null;
$sourceUrl = (string) ($data['topicUrl'] ?? '');
$clubEditorAction = (string) ($data['action'] ?? '');
$clubRepostKey = (string) ($data['requestKey'] ?? '');
?>
<div class="club-reading-width">
    <nav class="club-breadcrumb" aria-label="面包屑">
        <a href="/club/">书友圈</a><span aria-hidden="true">／</span>
        <?php if ($sourceUrl !== ''): ?><a href="<?= sh_club_e($sourceUrl) ?>">原动态</a><span aria-hidden="true">／</span><?php endif; ?>
        <span aria-current="page">转发回复</span>
    </nav>
    <section class="club-surface club-editor club-repost-editor" aria-labelledby="club-repost-editor-heading">
        <header class="club-editor-head">
            <p class="club-kicker">书友手记</p>
            <h1 id="club-repost-editor-heading">转发回复</h1>
            <p class="club-muted">分享这条动态，也聊聊你自己的看法。转发和原帖的评论分开讨论。</p>
        </header>
        <?php if (($data['error'] ?? null) !== null): ?>
            <p class="club-alert" id="club-form-error" role="alert"><?= sh_club_e($data['error']->getMessage()) ?></p>
        <?php endif; ?>
        <?php require __DIR__ . '/repost-source.php'; ?>
        <?php if ($clubEditorAction !== '' && $clubRepostKey !== '' && $sourceTopic !== null): ?>
            <form action="<?= sh_club_e($clubEditorAction) ?>" method="post" class="club-form">
                <input type="hidden" name="csrf" value="<?= sh_club_e($data['csrf'] ?? '') ?>">
                <input type="hidden" name="request_key" value="<?= sh_club_e($clubRepostKey) ?>">
                <input type="hidden" name="topic_id" value="<?= sh_club_e($sourceTopic['id'] ?? '') ?>">
                <label class="club-field">转发正文 <span class="club-muted">1～1,000 字</span>
                    <textarea name="body" rows="5" required>
<?= sh_club_e($data['body'] ?? '') ?></textarea>
                </label>
                <div class="club-action-row">
                    <button class="club-button" type="submit">发布转发</button>
                    <?php if ($sourceUrl !== ''): ?><a class="club-button club-button--quiet" href="<?= sh_club_e($sourceUrl) ?>">返回原动态</a><?php endif; ?>
                </div>
            </form>
        <?php else: ?>
            <p class="club-read-only">目前无法发表转发回复，请返回后重试。</p>
        <?php endif; ?>
    </section>
</div>
