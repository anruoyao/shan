<?php
declare(strict_types=1);

defined('ROOT_PATH') || exit;
$asset = $page === 'list' ? 'list' : 'send';
?>
<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
    <meta name="color-scheme" content="light">
    <title><?= sh_club_e($title) ?> · 山海书盟</title>
    <link rel="icon" href="/favicon.ico">
    <link rel="stylesheet" href="/static/redpacket.css?v=20261226">
    <?php if ($page !== 'error'): ?>
        <link rel="stylesheet" href="/static/redpacket-<?= $asset ?>.css?v=20261226">
        <script src="/static/redpacket.js?v=20261226" defer></script>
        <script src="/static/redpacket-<?= $asset ?>.js?v=20261226" defer></script>
    <?php endif; ?>
</head>
<body class="rp-page">
    <?php if ($page === 'error'): ?>
        <main class="rp-error">
            <h1><?= sh_club_e($message) ?></h1>
            <a href="/">返回首页</a>
        </main>
    <?php else: ?>
        <?php if ($page === 'list'): ?>
            <main><?php require ROOT_PATH . '/template/tpl/html/club/redpacket.php'; ?></main>
        <?php else: ?>
            <?php require __DIR__ . '/send.php'; ?>
        <?php endif; ?>
        <dialog class="rp-help" id="rp-help" aria-labelledby="rp-help-title">
            <h2 id="rp-help-title">红包说明</h2>
            <p>登录后即可为作品发红包。每个账号对同一笔红包只能领取一次，金额随机分配，最后一份领取剩余本金。</p>
            <dl>
                <?php foreach ($rules as $rule): ?>
                    <dt><?= sh_club_e($rule['name']) ?></dt>
                    <dd><?= sh_club_e($rule['description']) ?><br>每份至少 <?= $rule['min_each'] ?> 金币，总额至少 <?= $rule['min_total'] ?> 金币。</dd>
                <?php endforeach; ?>
            </dl>
            <p>分享和投票须在红包发出后完成。每张推荐票只能领取一笔推荐或催更红包。没有投票记录时，确认后才使用一张推荐票。</p>
            <p>发红包另收 20% 手续费，不足 1 金币向上取整。例如发 100 金币，实付 120 金币。48 小时后退回未领取的本金，手续费不退。</p>
            <form method="dialog"><button type="submit">知道了</button></form>
        </dialog>
    <?php endif; ?>
</body>
</html>
