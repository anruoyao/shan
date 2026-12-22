<?php
declare(strict_types=1);

defined('ROOT_PATH') || exit;
?>
<section class="club-feed-page" aria-labelledby="club-heading">
    <div class="club-feed-intro">
        <div>
            <p class="club-kicker">山海书盟 · 读者社区</p>
            <h1 id="club-heading">书友圈</h1>
        </div>
        <?php if ($data['newUrl'] !== ''): ?>
            <a class="club-compose-button" href="<?= sh_club_e($data['newUrl']) ?>">
                <svg class="club-line-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 5v14M5 12h14"/></svg><?= $viewer === null ? '登录发帖' : '发帖' ?>
            </a>
        <?php endif; ?>
    </div>

    <nav class="club-category-bar" aria-label="书友圈分类">
        <a class="club-category-pill<?= $data['type'] === null ? ' is-active' : '' ?>" href="<?= sh_club_e($this->listUrl(null, null, $data['bookId'] ?? null)) ?>"<?= $data['type'] === null ? ' aria-current="page"' : '' ?>>推荐</a>
        <a class="club-category-pill<?= $data['type'] === 'recommendation' ? ' is-active' : '' ?>" href="<?= sh_club_e($this->listUrl('recommendation', null, $data['bookId'] ?? null)) ?>"<?= $data['type'] === 'recommendation' ? ' aria-current="page"' : '' ?>>荐书</a>
        <span class="club-category-pill is-disabled" aria-disabled="true">专栏</span>
        <span class="club-category-pill is-disabled" aria-disabled="true">书单</span>
        <span class="club-category-note"><?= !empty($data['bookTitle']) ? '《' . sh_club_e($data['bookTitle']) . '》' : '广场' ?> · <?= count($data['topics']) + count($data['pinnedTopics'] ?? []) ?> 条动态</span>
        <a class="club-category-extra<?= $data['type'] === 'discussion' ? ' is-current' : '' ?>" href="<?= sh_club_e($this->listUrl('discussion', null, $data['bookId'] ?? null)) ?>"<?= $data['type'] === 'discussion' ? ' aria-current="page"' : '' ?>>讨论</a>
    </nav>

    <?php if (!empty($data['pinnedTopics'])): ?>
        <section class="club-pinned-list" aria-label="置顶帖子">
            <?php foreach ($data['pinnedTopics'] as $pinnedTopic):
                $pinnedTitle = (string) ($pinnedTopic['title'] ?? '书友动态');
                $pinnedHref = $this->topicUrl((int) $pinnedTopic['id']);
            ?>
                <a class="club-pinned-row" href="<?= sh_club_e($pinnedHref) ?>">
                    <span class="club-pinned-label">置顶</span>
                    <span class="club-pinned-title"><?= sh_club_e($pinnedTitle) ?></span>
                    <?php if ((int) ($pinnedTopic['is_featured'] ?? 0) === 1): ?><span class="club-featured-label">精华</span><?php endif; ?>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg>
                </a>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>

    <div class="club-feed-layout">
        <section class="club-feed" aria-labelledby="club-feed-heading">
            <div class="club-feed-heading">
                <h2 id="club-feed-heading"><?= !empty($data['bookTitle']) ? '《' . sh_club_e($data['bookTitle']) . '》讨论' : '最新动态' ?></h2>
                <span><?= !empty($data['bookTitle']) ? '围绕这本书分享阅读感受' : '和书友一起聊书、荐书、找同好' ?></span>
            </div>
            <?php if ($data['topics'] === [] && empty($data['pinnedTopics'])): ?>
                <div class="club-surface club-empty">
                    <h3><?= $data['startUrl'] !== '' ? '已到列表末尾' : '这里还没有帖子' ?></h3>
                    <p><?= $data['type'] === 'recommendation' ? '暂时没有更多推书帖，可以换个分类看看。' : '欢迎分享读过的好书，或从一个读书话题聊起。' ?></p>
                </div>
            <?php endif; ?>
            <div class="club-topic-list">
                <?php foreach ($data['topics'] as $content):
                    $href = $this->topicUrl((int) $content['id']);
                    $books = $content['books'] ?? [];
                    $excerpt = mb_strimwidth(trim((string) ($content['body'] ?? '')), 0, 260, '…', 'UTF-8');
                    $topicType = (string) ($content['type'] ?? '');
                    $typeLabel = self::TYPES[$topicType] ?? '讨论';
                    $topicTitle = (string) ($content['title'] ?? '书友动态');
                    $images = $content['images'] ?? [];
                ?>
                    <article class="club-surface club-topic-card">
                        <div class="club-feed-head">
                            <?php require __DIR__ . '/byline.php'; ?>
                            <?php if ($href !== ''): ?>
                                <a class="club-more-link" href="<?= sh_club_e($href) ?>" aria-label="<?= sh_club_e('打开《' . $topicTitle . '》') ?>">
                                    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="5" cy="12" r="1.6"/><circle cx="12" cy="12" r="1.6"/><circle cx="19" cy="12" r="1.6"/></svg>
                                </a>
                            <?php endif; ?>
                        </div>
                        <div class="club-feed-context">
                            <span class="club-tag<?= $topicType === 'recommendation' ? ' club-tag--rec' : '' ?>"><?= sh_club_e($typeLabel) ?></span>
                            <?php if ((int) ($content['is_featured'] ?? 0) === 1): ?><span class="club-featured-label">精华</span><?php endif; ?>
                            <h3><a href="<?= sh_club_e($href) ?>"><?= sh_club_e($topicTitle) ?></a></h3>
                        </div>
                        <?php if ($excerpt !== '' && $href !== ''): ?>
                            <a class="club-feed-body" href="<?= sh_club_e($href) ?>"><?= sh_club_e($excerpt) ?></a>
                        <?php elseif ($excerpt !== ''): ?>
                            <p class="club-feed-body"><?= sh_club_e($excerpt) ?></p>
                        <?php endif; ?>
                        <?php if ($images !== [] && $href !== ''): ?>
                            <div class="club-feed-images" aria-label="帖子图片">
                                <?php foreach (array_slice($images, 0, 4) as $image):
                                    $imageUrl = sh_club_image_url((string) ($image['path'] ?? ''));
                                    if ($imageUrl === '') continue;
                                ?>
                                    <a href="<?= sh_club_e($href) ?>" aria-label="查看《<?= sh_club_e($topicTitle) ?>》中的图片"><img src="<?= sh_club_e($imageUrl) ?>" alt="帖子图片" loading="lazy" decoding="async"></a>
                                <?php endforeach; ?>
                                <?php if (count($images) > 4): ?><a class="club-feed-image-more" href="<?= sh_club_e($href) ?>">+<?= count($images) - 4 ?></a><?php endif; ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($books !== []): ?>
                            <div class="club-feed-books"><?php require __DIR__ . '/books.php'; ?></div>
                        <?php endif; ?>
                        <?php
                        $actionRepostUrl = (string) ($content['repostUrl'] ?? '');
                        $actionReplyUrl = (string) ($content['replyUrl'] ?? ($href !== '' ? $href . '#replies' : ''));
                        $clubLikeType = 'topic';
                        require __DIR__ . '/feed-actions.php';
                        ?>
                    </article>
                <?php endforeach; ?>
            </div>
            <?php if ($data['startUrl'] !== '' || $data['nextUrl'] !== ''): ?>
                <nav class="club-page-nav" aria-label="话题翻页">
                    <?php if ($data['startUrl'] !== ''): ?><a class="club-button club-button--quiet" href="<?= sh_club_e($data['startUrl']) ?>">回到第一页</a><?php endif; ?>
                    <?php if ($data['nextUrl'] !== ''): ?><a class="club-button club-button--quiet" href="<?= sh_club_e($data['nextUrl']) ?>" rel="next">下一页 <span aria-hidden="true">→</span></a><?php endif; ?>
                </nav>
            <?php endif; ?>
        </section>

        <aside class="club-side-column" aria-label="书友圈说明">
            <section class="club-side-card club-side-card--welcome">
                <p class="club-side-overline">山海书盟 · 书友圈</p>
                <h2>把读过的故事，<br>分享给懂的人</h2>
                <p>找书心得、读后感、故事里的疑问，都可以在这里和书友交流。</p>
                <?php if ($data['newUrl'] !== ''): ?><a class="club-button club-button--dark" href="<?= sh_club_e($data['newUrl']) ?>">发布第一条动态</a><?php endif; ?>
            </section>
            <section class="club-side-card">
                <h2>社区小贴士</h2>
                <ul>
                    <li>可以附上站内作品卡片。</li>
                    <li>聊到关键情节时，请提前标注剧透。</li>
                    <li>游客可以浏览，发帖、回复和点赞需登录。</li>
                </ul>
                <?php if (!$writeEnabled): ?><p class="club-muted">书友圈暂时停写，仍可浏览。</p><?php endif; ?>
            </section>
        </aside>
    </div>
</section>

<?php if ($data['newUrl'] !== ''): ?><a class="club-floating-compose" href="<?= sh_club_e($data['newUrl']) ?>" aria-label="<?= $viewer === null ? '登录后发帖' : '发帖' ?>"><svg class="club-line-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 5v14M5 12h14"/></svg></a><?php endif; ?>
