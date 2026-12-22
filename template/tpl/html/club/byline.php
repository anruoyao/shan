<?php
declare(strict_types=1);

defined('ROOT_PATH') || exit;
$clubName = trim($this->legacyText((string) ($content['nickname'] ?? ''))) ?: '书友';
$clubAvatar = sh_club_image_url((string) ($content['headpic'] ?? ''));
$clubProfile = (int) ($content['ucode'] ?? 0) > 0 ? sh_club_profile_url((int) $content['ucode']) : '';
$clubTime = (string) ($content['created_at'] ?? '');
?>
<div class="club-byline">
    <?php if ($clubProfile !== ''): ?><a class="club-avatar club-avatar-link" href="<?= sh_club_e($clubProfile) ?>" aria-label="查看<?= sh_club_e($clubName) ?>的主页">
        <?php if ($clubAvatar !== ''): ?><img src="<?= sh_club_e($clubAvatar) ?>" alt="" loading="lazy" decoding="async">
        <?php else: ?>书<?php endif; ?>
    </a><?php else: ?><span class="club-avatar" aria-hidden="true">
        <?php if ($clubAvatar !== ''): ?><img src="<?= sh_club_e($clubAvatar) ?>" alt="" loading="lazy" decoding="async">
        <?php else: ?>书<?php endif; ?>
    </span><?php endif; ?>
    <span class="club-byline-copy">
        <?php if ($clubProfile !== ''): ?><a class="club-byline-name" href="<?= sh_club_e($clubProfile) ?>"><?= sh_club_e($clubName) ?></a>
        <?php else: ?><span class="club-byline-name"><?= sh_club_e($clubName) ?></span><?php endif; ?>
        <?php if ($clubTime !== ''): ?><time class="club-byline-time" datetime="<?= sh_club_e(str_replace(' ', 'T', substr($clubTime, 0, 19))) ?>"><?= sh_club_e(substr($clubTime, 0, 16)) ?></time><?php endif; ?>
    </span>
</div>
