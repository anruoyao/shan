<?php
declare(strict_types=1);

defined('ROOT_PATH') || exit;
?>
<?php if ($books !== []): ?>
<ul class="club-book-grid" aria-label="关联作品">
    <?php foreach ($books as $book): ?>
        <?php if (!$book['available']): ?>
            <li class="club-book-card club-book-unavailable">
                <span class="club-cover" aria-hidden="true">藏</span>
                <span class="club-book-label"><strong>作品暂不可查看</strong><small>该作品已下架</small></span>
            </li>
        <?php else:
            $bookUrl = sh_club_book_url((int) $book['id'], (int) $book['scode']);
            $cover = sh_club_image_url((string) $book['ico']);
        ?>
            <li><a class="club-book-card" href="<?= sh_club_e($bookUrl) ?>">
                <span class="club-cover" aria-hidden="true">书<?php if ($cover !== ''): ?>
                    <img src="<?= sh_club_e($cover) ?>" alt="" loading="lazy" decoding="async">
                <?php endif; ?></span>
                <span class="club-book-label">
                    <strong><?= sh_club_e($this->legacyText((string) $book['title'])) ?></strong>
                    <small><?= sh_club_e($this->legacyText((string) $book['author'])) ?> · 站内作品</small>
                </span>
                <span class="club-book-action">阅读</span>
            </a></li>
        <?php endif; ?>
    <?php endforeach; ?>
</ul>
<?php endif; ?>
