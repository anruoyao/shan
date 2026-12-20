<?php
declare(strict_types=1);

defined('ROOT_PATH') || exit;
$clubSourceTitle = trim((string) ($sourceTopic['title'] ?? ''));
$clubSourceExcerpt = mb_strimwidth(trim((string) ($sourceTopic['body'] ?? '')), 0, 220, '…', 'UTF-8');
$clubSourceAuthor = trim($this->legacyText((string) ($sourceTopic['nickname'] ?? '')));
?>
<div class="club-quote" role="group" aria-label="原动态">
    <div class="club-quote-meta">
        <svg class="club-line-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M8.5 5H6a2 2 0 0 0-2 2v12h13a2 2 0 0 0 2-2v-2.5M8 9h3m-3 4h4m2-8h6v6m0-6-7 7"/></svg>
        <span>原动态</span>
        <?php if ($clubSourceAuthor !== ''): ?><span><?= sh_club_e($clubSourceAuthor) ?></span><?php endif; ?>
    </div>
    <?php if ($clubSourceTitle !== ''): ?>
        <?php if ($sourceUrl !== ''): ?>
            <a class="club-quote-title" href="<?= sh_club_e($sourceUrl) ?>">
                <?= sh_club_e($clubSourceTitle) ?>
                <svg class="club-line-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="m9 6 6 6-6 6"/></svg>
            </a>
        <?php else: ?><strong class="club-quote-title"><?= sh_club_e($clubSourceTitle) ?></strong><?php endif; ?>
        <?php if ($clubSourceExcerpt !== ''): ?><p class="club-quote-excerpt"><?= sh_club_e($clubSourceExcerpt) ?></p><?php endif; ?>
    <?php else: ?>
        <p class="club-quote-excerpt">原动态暂不可见。</p>
    <?php endif; ?>
</div>
