<?php
declare(strict_types=1);

defined('ROOT_PATH') || exit;
$available = $book === null || $book['available'];
$cover = $available && $book !== null ? sh_club_image_url((string) $book['ico']) : '';
?>
<li class="club-picker-row" data-club-book>
    <span class="club-cover" aria-hidden="true" data-club-cover>书<?php if ($cover !== ''): ?>
        <img src="<?= sh_club_e($cover) ?>" alt="" loading="lazy" decoding="async">
    <?php endif; ?></span>
    <span class="club-book-label">
        <strong data-club-book-title><?= $available ? sh_club_e($this->legacyText((string) ($book['title'] ?? ''))) : '作品暂不可查看' ?></strong>
        <small data-club-book-author><?= $available ? sh_club_e($this->legacyText((string) ($book['author'] ?? ''))) : '请移除此关联，或选择其他作品。' ?></small>
    </span>
    <?php if (!$stale): ?>
        <label class="club-book-fallback" data-club-fallback><input name="book_ids[]" type="checkbox" value="<?= sh_club_e($book['id'] ?? '') ?>" checked> 保留</label>
        <span class="club-book-buttons" data-club-row-buttons hidden>
            <button type="button" data-club-order="up">上移</button>
            <button type="button" data-club-order="down">下移</button>
            <button type="button" data-club-order="remove">移除</button>
        </span>
    <?php endif; ?>
</li>
