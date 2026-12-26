<?php
declare(strict_types=1);

defined('ROOT_PATH') || exit;

$listUrl = '/redpacket.php?book_id=' . (int) ($book['id'] ?? 0);
$selectedRule = $rules[$type ?? ''] ?? null;
$backUrl = $selectedRule ? $listUrl . '&page=types' : $listUrl;
?>
<main class="rp-compose" aria-labelledby="rp-compose-title">
    <header class="rp-compose-nav">
        <a href="<?= sh_club_e($backUrl) ?>" aria-label="<?= $selectedRule ? '返回选择红包类型' : '返回本书红包' ?>">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M20 12H4m7-7-7 7 7 7"/>
            </svg>
        </a>
        <h1 id="rp-compose-title"><?= sh_club_e($selectedRule['name'] ?? '选择红包类型') ?></h1>
        <button type="button" data-rp-help aria-haspopup="dialog">红包说明</button>
    </header>
    <?php if (!$selectedRule): ?>
        <ul class="rp-compose-types" aria-label="<?= sh_club_e($book['title'] ?? '') ?>的红包类型">
            <?php foreach (($rules ?? []) as $key => $rule): ?>
                <li>
                    <a class="rp-envelope" href="<?= sh_club_e($listUrl . '&page=send&type=' . rawurlencode($key)) ?>">
                        <?php if ($key === 'share'): ?><span class="rp-envelope-badge">推荐</span><?php endif; ?>
                        <span class="rp-envelope-copy">
                            <strong><?= sh_club_e($rule['name'] ?? '') ?></strong>
                            <span><?= sh_club_e($rule['description'] ?? '') ?></span>
                        </span>
                        <span class="rp-envelope-seal" aria-hidden="true">发</span>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php else:
        $wishes = [
            '忽如一夜春风来，滚滚红包掉下来',
            '大包小包都是爱，请大家多多支持',
            '红包发的快又多，章节天天不断更',
            '求收藏求关注求评论',
            '家有千金，行止由心',
            '作者大大，加油加油',
        ];
        $minEach = (int) ($selectedRule['min_each'] ?? 1);
        $minTotal = (int) ($selectedRule['min_total'] ?? 1);
    ?>
        <form class="rp-compose-form" action="/redpacket.php" method="post" id="rp-compose-form" novalidate
              data-list-url="<?= sh_club_e($listUrl) ?>" data-book-title="<?= sh_club_e($book['title'] ?? '') ?>"
              data-min-each="<?= $minEach ?>" data-min-total="<?= $minTotal ?>">
            <input type="hidden" name="action" value="send">
            <input type="hidden" name="book_id" value="<?= (int) ($book['id'] ?? 0) ?>">
            <input type="hidden" name="type" value="<?= sh_club_e($type ?? '') ?>">
            <input type="hidden" name="csrf" value="<?= sh_club_e($csrf ?? '') ?>">
            <input type="hidden" name="request_id" value="<?= sh_club_e($requestId ?? '') ?>">
            <input type="hidden" name="message" value="<?= sh_club_e($wishes[1]) ?>">

            <label class="rp-compose-row">
                红包个数
                <input name="count" type="text" inputmode="numeric" autocomplete="off" required
                       aria-describedby="rp-count-hint" placeholder="填写个数">
                <span>个</span>
            </label>
            <p class="rp-compose-hint" id="rp-count-hint">红包个数为 1～10000 个</p>
            <label class="rp-compose-row">
                总金额
                <input name="amount" type="text" inputmode="numeric" autocomplete="off" required
                       aria-describedby="rp-amount-hint" placeholder="0">
                <span>金币</span>
            </label>
            <p class="rp-compose-hint" id="rp-amount-hint">单个红包金额不低于 <?= $minEach ?> 金币，红包总额不低于 <?= $minTotal ?> 金币</p>

            <div class="rp-compose-greeting">
                <p>“ <span id="rp-wish-preview"><?= sh_club_e($wishes[1]) ?></span> ”</p>
                <button type="button" aria-haspopup="dialog" aria-controls="rp-wishes" id="rp-wish-open" disabled>切换红包寄语</button>
            </div>
            <div class="rp-compose-receipt">
                <div class="rp-compose-row">红包金额：<span><span id="rp-principal">0</span> 金币</span></div>
                <div class="rp-compose-row">
                    手续费：<span><span id="rp-fee">0</span> 金币</span>
                    <small>（收取 20% 手续费，向上取整）</small>
                </div>
                <div class="rp-compose-row" aria-live="polite" aria-atomic="true">应付金额：<span><span id="rp-payable">0</span> 金币</span></div>
            </div>
            <div class="rp-compose-row rp-compose-balance">
                您的余额：<span><span id="rp-balance"><?= (int) ($balance ?? 0) ?></span> 金币</span>
                <a href="<?= sh_club_e($payUrl ?? '') ?>">去充值</a>
            </div>
            <div class="rp-compose-actions">
                <p role="alert" id="rp-send-error"></p>
                <a href="<?= sh_club_e($loginUrl ?? '') ?>" id="rp-send-login" hidden>重新登录</a>
                <button type="submit" id="rp-send-submit" aria-describedby="rp-send-policy" aria-haspopup="dialog" disabled>发红包</button>
                <p role="status" id="rp-send-status"></p>
                <p class="rp-compose-hint" id="rp-send-policy">48 小时后退回未领取的红包本金，手续费不退</p>
                <noscript>请启用 JavaScript 后再发红包。</noscript>
            </div>
        </form>

        <dialog id="rp-wishes" class="rp-compose-dialog" aria-labelledby="rp-wishes-title" closedby="any">
            <form method="dialog" id="rp-wish-form">
                <h2 id="rp-wishes-title">切换红包寄语</h2>
                <div class="rp-wish-list" role="radiogroup" aria-labelledby="rp-wishes-title">
                    <?php foreach ($wishes as $i => $wish): ?>
                        <label>
                            <input type="radio" name="wish" value="<?= sh_club_e($wish) ?>"<?= $i === 1 ? ' checked' : '' ?>>
                            <span><?= sh_club_e($wish) ?></span>
                        </label>
                    <?php endforeach; ?>
                    <label><input type="radio" name="wish" value=""><span>自定义文案</span></label>
                </div>
                <div id="rp-wish-editor" hidden>
                    <input type="text" name="custom" autocomplete="off" aria-label="自定义红包寄语" aria-describedby="rp-wish-length" placeholder="输入 1～60 个字">
                    <p class="rp-compose-hint" id="rp-wish-length" aria-live="polite"></p>
                </div>
                <div class="rp-compose-dialog-actions">
                    <button type="button" id="rp-wish-cancel">取消</button>
                    <button type="submit">确认</button>
                </div>
            </form>
        </dialog>
        <dialog id="rp-send-confirm" class="rp-compose-dialog" aria-labelledby="rp-confirm-title" aria-describedby="rp-confirm-detail">
            <h2 id="rp-confirm-title">确认发红包</h2>
            <p id="rp-confirm-detail"></p>
            <div class="rp-compose-dialog-actions">
                <button type="button" id="rp-send-cancel" autofocus>取消</button>
                <button type="button" id="rp-send-pay">确认发放</button>
            </div>
        </dialog>
    <?php endif; ?>
</main>
