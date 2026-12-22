<?php
declare(strict_types=1);

defined('ROOT_PATH') || exit;
$stale = $data['stale'];
?>
<div class="club-reading-width">
    <nav class="club-breadcrumb" aria-label="面包屑"><a href="/club/">书友圈</a><span aria-hidden="true">／</span><span><?= sh_club_e($pageTitle) ?></span></nav>
    <section class="club-surface club-editor">
        <div class="club-editor-head">
            <p class="club-kicker">书友手记</p>
            <h1><?= sh_club_e($pageTitle) ?></h1>
            <p class="club-muted">用纯文字分享阅读心得，或带大家认识一本好书。</p>
        </div>
        <?php if ($data['error'] !== null): ?>
            <p class="club-alert" role="alert"><?= sh_club_e($data['error']->getMessage()) ?></p>
        <?php endif; ?>
        <?php if ($stale): ?>
            <p>下方是未保存的草稿。请先复制要保留的文字，再<a href="<?= sh_club_e($data['action']) ?>">重新加载编辑页</a>。</p>
            <div class="club-form">
        <?php else: ?>
            <form action="<?= sh_club_e($data['action']) ?>" method="post" enctype="multipart/form-data" class="club-form">
            <input type="hidden" name="csrf" value="<?= sh_club_e($data['csrf']) ?>">
            <?php if ($data['editing']): ?>
                <input type="hidden" name="version" value="<?= sh_club_e($data['version']) ?>">
            <?php else: ?>
                <input type="hidden" name="request_key" value="<?= sh_club_e($data['requestKey']) ?>">
            <?php endif; ?>
        <?php endif; ?>
            <fieldset class="club-fieldset"<?= $stale ? ' disabled' : '' ?>>
                <legend>帖子类型</legend>
                <div class="club-choice-row">
                    <label><input name="type" type="radio" value="discussion"<?= $data['type'] === 'discussion' ? ' checked' : '' ?>> 讨论</label>
                    <label><input name="type" type="radio" value="recommendation"<?= $data['type'] === 'recommendation' ? ' checked' : '' ?>> 推书</label>
                </div>
            </fieldset>
            <label class="club-field">标题 <span class="club-muted">1～80 字</span>
                <input name="title" type="text" value="<?= sh_club_e($data['title']) ?>" <?= $stale ? 'readonly' : 'required' ?>>
            </label>
            <label class="club-field">正文 <span class="club-muted">1～5,000 字</span>
                <textarea name="body" rows="9" <?= $stale ? 'readonly' : 'required' ?>>
<?= sh_club_e($data['body']) ?></textarea>
            </label>

            <fieldset class="club-fieldset club-image-field"<?= $stale ? ' disabled' : '' ?>>
                <legend>帖子图片</legend>
                <p class="club-muted">可选 JPG、PNG、WebP 或 GIF，单张不超过 5MB；每条帖子最多 9 张。</p>
                <?php if (!empty($data['images'])): ?>
                    <div class="club-image-grid" aria-label="已发布图片">
                        <?php foreach ($data['images'] as $image):
                            $imageUrl = sh_club_image_url((string) ($image['path'] ?? ''));
                            if ($imageUrl === '') continue;
                        ?>
                            <img src="<?= sh_club_e($imageUrl) ?>" alt="帖子图片 <?= sh_club_e($image['position'] ?? '') ?>" loading="lazy" decoding="async">
                        <?php endforeach; ?>
                    </div>
                    <p class="club-muted">保存正文时会保留这些图片；新选图片会追加到帖子。</p>
                <?php endif; ?>
                <?php if (!$stale): ?><label class="club-image-picker">选择图片<input name="images[]" type="file" accept="image/jpeg,image/png,image/webp,image/gif" multiple></label><?php endif; ?>
            </fieldset>

            <fieldset class="club-fieldset club-picker" data-club-picker<?= $stale ? ' disabled' : '' ?>>
                <legend>关联作品</legend>
                <p class="club-muted">讨论可选 0～3 本，推书须选 1～3 本。读者会按这里的顺序看到作品卡片。</p>
                <?php if (!$stale): ?>
                    <div class="club-shelf-suggestions" aria-labelledby="club-shelf-heading">
                        <div class="club-picker-subhead">
                            <strong id="club-shelf-heading">我的书架</strong>
                            <span class="club-muted">优先展示你最近收藏的作品</span>
                        </div>
                        <?php if ($data['shelfBooks'] === []): ?>
                            <p class="club-shelf-empty">书架暂无收藏，可用下方站内搜索查找作品。</p>
                        <?php else: ?>
                            <ul class="club-shelf-list" aria-label="我的书架作品">
                                <?php foreach ($data['shelfBooks'] as $book):
                                    $shelfCover = sh_club_image_url((string) $book['ico']);
                                ?>
                                    <li class="club-shelf-item">
                                        <span class="club-shelf-cover" aria-hidden="true">
                                            <?php if ($shelfCover !== ''): ?><img src="<?= sh_club_e($shelfCover) ?>" alt="" loading="lazy" decoding="async"><?php else: ?>书<?php endif; ?>
                                        </span>
                                        <span class="club-shelf-copy">
                                            <strong><?= sh_club_e($this->legacyText((string) $book['title'])) ?></strong>
                                            <small><?= sh_club_e($this->legacyText((string) $book['author'])) ?></small>
                                        </span>
                                        <button class="club-button club-button--quiet club-shelf-add" type="button"
                                            data-club-shelf-add
                                            data-book-id="<?= sh_club_e($book['id']) ?>"
                                            data-book-title="<?= sh_club_e($this->legacyText((string) $book['title'])) ?>"
                                            data-book-author="<?= sh_club_e($this->legacyText((string) $book['author'])) ?>"
                                            data-book-cover="<?= sh_club_e($shelfCover) ?>">添加</button>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                    <div data-club-search hidden>
                        <div class="club-picker-subhead">
                            <label class="club-field" for="club-book-query">站内搜索</label>
                            <span class="club-muted">按书名或作者名查找本站作品</span>
                        </div>
                        <div class="club-search-row">
                            <input id="club-book-query" type="search" maxlength="60" autocomplete="off" placeholder="输入 1～30 字" data-club-query>
                            <button class="club-button club-button--quiet" type="button" data-club-search-button>搜索</button>
                        </div>
                        <p class="club-picker-status" role="status" data-club-search-status></p>
                        <ul class="club-picker-rows" aria-label="搜索结果" data-club-results hidden></ul>
                    </div>
                    <noscript><p class="club-muted">搜索或调整顺序需启用 JavaScript；不用脚本也可取消勾选已选作品，或发布不关联作品的讨论。</p></noscript>
                <?php endif; ?>
                <p class="club-picker-count" role="status" data-club-selected-count>已选 <?= count($data['books']) ?> / 3 本</p>
                <ol class="club-picker-rows" aria-label="已选作品及其顺序" data-club-selected>
                    <?php foreach ($data['books'] as $book): require __DIR__ . '/selection.php'; endforeach; ?>
                </ol>
                <?php if (!$stale): ?>
                    <template data-club-book-template><?php $book = null; require __DIR__ . '/selection.php'; ?></template>
                <?php endif; ?>
            </fieldset>

            <div class="club-action-row">
                <?php if (!$stale): ?><button class="club-button" type="submit"><?= $data['editing'] ? '保存修改' : '发布帖子' ?></button><?php endif; ?>
                <a class="club-button club-button--quiet" href="<?= sh_club_e($data['backUrl']) ?>">返回<?= $data['editing'] ? '帖子' : '列表' ?></a>
            </div>
        <?php if ($stale): ?></div><?php else: ?></form><?php endif; ?>
    </section>
</div>
