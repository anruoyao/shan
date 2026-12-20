<?php
declare(strict_types=1);

defined('ROOT_PATH') || exit;
?>
<div class="club-reading-width">
    <section class="club-surface club-error-page">
        <p class="club-kicker">请求未完成 · <?= sh_club_e($data['status']) ?></p>
        <h1><?= sh_club_e($data['message']) ?></h1>
        <div class="club-action-row">
            <?php if ($data['loginUrl'] !== ''): ?>
                <a class="club-button" href="<?= sh_club_e($data['loginUrl']) ?>">登录</a>
            <?php endif; ?>
            <a class="club-button club-button--quiet" href="<?= $clubVisible ? '/club/' : '/' ?>"><?= $clubVisible ? '返回帖子列表' : '返回首页' ?></a>
        </div>
    </section>
</div>
