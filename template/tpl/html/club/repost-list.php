<?php
declare(strict_types=1);

defined('ROOT_PATH') || exit;
$clubReposts = $data['reposts'] ?? null;
$clubMoreReposts = (string) ($data['repostNextUrl'] ?? '');
$clubRepostStart = (string) ($data['repostPageUrl'] ?? '');
?>
<?php if (is_array($clubReposts)): ?>
    <section class="club-reposts" id="reposts" aria-labelledby="club-reposts-heading" tabindex="-1">
        <div class="club-section-head">
            <h2 id="club-reposts-heading">转发回复</h2>
            <?php if ($actionRepostUrl !== ''): ?>
                <a href="<?= sh_club_e($actionRepostUrl) ?>"><?= $viewer === null ? '登录后转发' : '写转发回复' ?></a>
            <?php endif; ?>
        </div>
        <?php if ($clubReposts === []): ?>
            <div class="club-surface club-empty"><p>这一页还没有转发回复。</p></div>
        <?php else: ?>
            <div class="club-reply-list">
                <?php foreach ($clubReposts as $content):
                    $clubRepostLink = (string) ($content['url'] ?? '');
                    $clubRepostExcerpt = mb_strimwidth(trim((string) ($content['body'] ?? '')), 0, 300, '…', 'UTF-8');
                ?>
                    <article class="club-reply" aria-label="转发回复">
                        <div class="club-reply-head">
                            <?php require __DIR__ . '/byline.php'; ?>
                            <?php if ($clubRepostLink !== ''): ?>
                                <a class="club-reply-link" href="<?= sh_club_e($clubRepostLink) ?>" aria-label="查看转发详情"><svg class="club-line-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="m9 5 7 7-7 7"/></svg></a>
                            <?php endif; ?>
                        </div>
                        <?php if ($clubRepostExcerpt !== ''): ?><div class="club-prose"><?= sh_club_e($clubRepostExcerpt) ?></div><?php endif; ?>
                        <div class="club-reply-reactions">
                            <?php $clubLikeType = 'repost'; require __DIR__ . '/like-control.php'; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if ($clubRepostStart !== '' || $clubMoreReposts !== ''): ?>
            <nav class="club-page-nav" aria-label="转发回复翻页">
                <?php if ($clubRepostStart !== ''): ?><a class="club-button club-button--quiet" href="<?= sh_club_e($clubRepostStart) ?>">回到最早转发</a><?php endif; ?>
                <?php if ($clubMoreReposts !== ''): ?><a class="club-button club-button--quiet" href="<?= sh_club_e($clubMoreReposts) ?>" rel="next">下一页转发 <span aria-hidden="true">→</span></a><?php endif; ?>
            </nav>
        <?php endif; ?>
    </section>
<?php endif; ?>
