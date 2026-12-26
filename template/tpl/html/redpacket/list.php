<?php
declare(strict_types=1);

defined('ROOT_PATH') || exit;

$rpSingle = !empty($book['id']);
$rpRank = !$rpSingle && in_array($rank ?? '', ['books', 'users'], true) ? $rank : '';
$rpHeading = $rpSingle ? (string) ($book['title'] ?? '') : (['books' => '书籍红包榜', 'users' => '土豪贡献榜'][$rpRank] ?? '全站红包');
$rpLoggedIn = !empty($csrf);
$rpStates = ['claimed' => '已领取', 'empty' => '已领完', 'expired' => '已过期'];
?>
<section class="rpl <?= $rpSingle ? 'rpl-single' : 'rpl-feed' ?>" aria-labelledby="rpl-heading">
    <?php if ($rpSingle): ?>
        <header class="rpl-top">
            <div class="rpl-wrap">
                <a class="rpl-back" href="<?= sh_club_e($book['url'] ?? '/') ?>" aria-label="返回作品详情">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 12H4m8-8-8 8 8 8"/></svg>
                </a>
                <h1 id="rpl-heading" title="<?= sh_club_e($rpHeading) ?>"><?= sh_club_e($rpHeading) ?></h1>
                <button type="button" data-rp-help aria-haspopup="dialog">红包说明</button>
            </div>
        </header>
    <?php else: ?>
        <nav class="rpl-banners" aria-label="红包排行榜">
            <a class="rpl-banner rpl-books" href="/club/?tab=redpacket&amp;rank=books"<?= $rpRank === 'books' ? ' aria-current="page"' : '' ?>>
                <strong>书籍红包榜</strong><span>热门书籍速看</span>
                <svg viewBox="0 0 160 120" aria-hidden="true" focusable="false">
                    <defs>
                        <linearGradient id="rpl-red" x2="0" y2="1"><stop stop-color="#ff7268"/><stop offset="1" stop-color="#d72932"/></linearGradient>
                        <linearGradient id="rpl-gold" x2=".2" y2="1"><stop stop-color="#fff1a8"/><stop offset="1" stop-color="#ffb726"/></linearGradient>
                    </defs>
                    <g fill="url(#rpl-red)" stroke="#da3e38" stroke-width="1.5">
                        <rect x="25" y="30" width="82" height="100" rx="11" transform="rotate(-10 66 80)"/>
                        <rect x="56" y="30" width="82" height="100" rx="11" transform="rotate(10 97 80)"/>
                        <rect x="39" y="27" width="86" height="110" rx="10"/>
                        <path d="M39 53V27Q39 16 50 16h64q11 0 11 11v26q-43 25-86 0Z"/>
                    </g>
                    <path d="M40 54q42 24 84 0" stroke="#ffb94e" stroke-width="2" fill="none"/>
                    <circle cx="82" cy="65" r="19" fill="#cb3720"/><circle cx="82" cy="63" r="17" fill="url(#rpl-gold)" stroke="#ffe690" stroke-width="3"/>
                    <path d="m75 55 7 7 7-7m-7 7v10m-6-10h12m-12 5h12" fill="none" stroke="#ac5516" stroke-width="3" stroke-linecap="round"/>
                    <path fill="#fff36b" d="m123 4 9 6-4 4-8-7ZM3 85l8-7 2 6-9 7Zm12 17 13-9 5 8-16 6Z"/>
                </svg>
            </a>
            <a class="rpl-banner rpl-users" href="/club/?tab=redpacket&amp;rank=users"<?= $rpRank === 'users' ? ' aria-current="page"' : '' ?>>
                <strong>土豪贡献榜</strong><span>最强土豪展示</span>
                <svg viewBox="0 0 160 120" aria-hidden="true" focusable="false">
                    <defs>
                        <linearGradient id="rpl-peach" x2="0" y2="1"><stop stop-color="#ffe997"/><stop offset="1" stop-color="#ffa879"/></linearGradient>
                    </defs>
                    <g fill="url(#rpl-peach)" stroke="#ffdd9e" stroke-width="2.5">
                        <g opacity=".55"><circle cx="53" cy="52" r="20"/><circle cx="106" cy="52" r="20"/><rect x="17" y="82" width="126" height="37" rx="20"/></g>
                        <rect x="38" y="85" width="84" height="36" rx="18"/><circle cx="80" cy="47" r="29"/>
                    </g>
                    <g fill="#cc543f"><circle cx="71" cy="43" r="3"/><circle cx="89" cy="43" r="3"/><path d="M69 52h22c-1 14-21 14-22 0Z"/></g>
                    <path d="M70 52h20" stroke="white" stroke-width="2"/>
                    <path fill="#ffed8c" d="m130 10 2 6 5 2-5 2-2 6-2-6-5-2 5-2Zm9 17 1 3 3 1-3 1-1 3-1-3-3-1 3-1ZM11 70l2 6 5 2-5 2-2 6-2-6-5-2 5-2Z"/>
                </svg>
            </a>
        </nav>
        <?php if ($rpRank !== ''): ?>
            <div class="rpl-rank-head">
                <h1 id="rpl-heading"><?= sh_club_e($rpHeading) ?></h1>
                <a href="/club/?tab=redpacket">返回红包列表</a>
                <p>按发放的金币总额扣除已退回金额后排名</p>
            </div>
        <?php else: ?>
            <h1 id="rpl-heading" class="rpl-sr">全站红包</h1>
        <?php endif; ?>
    <?php endif; ?>

    <div class="rpl-wrap">
        <?php if (!empty($error) || empty($items)): ?>
            <div class="rpl-empty">
                <?php if (!empty($error)): ?>
                    <strong>暂时无法加载<?= $rpRank !== '' ? '榜单' : '红包' ?></strong>
                    <p>请稍后刷新页面再试。</p>
                <?php elseif (!empty($startUrl)): ?>
                    <strong>已到列表末尾</strong>
                <?php elseif ($rpRank !== ''): ?>
                    <strong>暂时没有上榜记录</strong>
                <?php else: ?>
                    <strong><?= $rpSingle ? '这本书还没有红包' : '暂时没有红包' ?></strong>
                    <?php if ($rpSingle): ?><p>发个红包，给喜欢这本书的书友送上祝福吧。</p><?php endif; ?>
                <?php endif; ?>
            </div>
        <?php elseif ($rpRank !== ''): ?>
            <ol class="rpl-list rpl-ranking">
                <?php foreach ($items as $rpRow): ?>
                    <li>
                        <span class="<?= $rpRank === 'books' ? 'rpl-cover' : 'rpl-avatar' ?>" aria-hidden="true">
                            <?php if (!empty($rpRow['image'])): ?><img src="<?= sh_club_e($rpRow['image']) ?>" alt="" loading="lazy"><?php endif; ?>
                        </span>
                        <div class="rpl-rank-name">
                            <?php if (!empty($rpRow['url'])): ?><a href="<?= sh_club_e($rpRow['url']) ?>"><?= sh_club_e($rpRow['name'] ?? '') ?></a>
                            <?php else: ?><strong><?= sh_club_e($rpRow['name'] ?? '') ?></strong><?php endif; ?>
                            <small>发放 <?= (int) ($rpRow['count'] ?? 0) ?> 次</small>
                        </div>
                        <strong class="rpl-value"><?= number_format((int) ($rpRow['amount'] ?? 0)) ?> 金币</strong>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php else: ?>
            <div class="rpl-list">
                <?php foreach ($items as $rpRow):
                    $rpType = (string) ($rpRow['type'] ?? '');
                    $rpLabel = (string) ($rules[$rpType]['name'] ?? '红包');
                    $rpDate = substr((string) ($rpRow['created_at'] ?? ''), 0, 10);
                    $rpTitle = (string) ($rpRow['book_title'] ?? $rpHeading);
                    $rpPacketsUrl = '/redpacket.php?book_id=' . (int) ($rpRow['book_id'] ?? 0);
                    $rpName = (string) ($rpRow['nickname'] ?? '书友');
                    $rpState = (string) ($rpRow['state'] ?? '');
                    $rpOpen = $rpState === 'open' && !empty($rpRow['id']);
                    $rpAmount = (int) ($rpRow['claimed_amount'] ?? 0);
                ?>
                    <article class="rpl-entry">
                        <?php if (!$rpSingle): ?>
                            <span class="rpl-cover" aria-hidden="true">
                                <?php if (!empty($rpRow['cover'])): ?><img src="<?= sh_club_e($rpRow['cover']) ?>" alt="" loading="lazy" decoding="async"><?php endif; ?>
                            </span>
                            <a class="rpl-title" href="<?= sh_club_e($rpPacketsUrl) ?>" aria-label="查看《<?= sh_club_e($rpTitle) ?>》的全部红包"><?= sh_club_e($rpTitle) ?></a>
                        <?php endif; ?>
                        <div class="rpl-sender">
                            <span class="rpl-avatar" aria-hidden="true">
                                <?php if (!empty($rpRow['avatar'])): ?><img src="<?= sh_club_e($rpRow['avatar']) ?>" alt="" loading="lazy" decoding="async"><?php endif; ?>
                            </span>
                            <span class="rpl-nickname" title="<?= sh_club_e($rpName) ?>"><?= sh_club_e($rpName) ?></span>
                            <span class="rpl-type" data-type="<?= sh_club_e($rpType) ?>"><?= sh_club_e($rpLabel) ?></span>
                        </div>
                        <p class="rpl-message"><?= sh_club_e($rpRow['message'] ?? '') ?></p>
                        <time datetime="<?= sh_club_e($rpDate) ?>"><?= sh_club_e($rpSingle ? $rpDate : substr($rpDate, 5)) ?></time>
                        <div class="rpl-action">
                            <?php if ($rpOpen): ?>
                                <?php if (!$rpLoggedIn): ?>
                                    <a class="rpl-pill rpl-claim" href="<?= sh_club_e($loginUrl ?? '') ?>">登录领取</a>
                                <?php else: ?>
                                    <button class="rpl-pill rpl-claim" type="button" data-rpl-claim="<?= (int) $rpRow['id'] ?>"
                                            data-book="<?= sh_club_e($rpTitle) ?>" data-url="<?= sh_club_e($rpRow['book_url'] ?? '') ?>"
                                            aria-label="领取<?= sh_club_e($rpName) ?>的<?= sh_club_e($rpLabel) ?>" aria-haspopup="dialog" disabled>领取</button>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="rpl-pill"<?= $rpState === 'claimed' ? ' title="已领取 ' . $rpAmount . ' 金币"' : '' ?>><?= $rpStates[$rpState] ?? '不可领' ?><?php if ($rpState === 'claimed'): ?><span class="rpl-sr"><?= $rpAmount ?> 金币</span><?php endif; ?></span>
                            <?php endif; ?>
                        </div>
                        <?php if ($rpOpen): ?>
                            <p class="rpl-terms"><?= sh_club_e($rules[$rpType]['description'] ?? '') ?> <span>共 <?= (int) ($rpRow['total_amount'] ?? 0) ?> 金币，剩 <?= (int) ($rpRow['remaining_count'] ?? 0) ?>/<?= (int) ($rpRow['total_count'] ?? 0) ?> 份</span></p>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
            <?php if ($rpLoggedIn): ?>
                <noscript>请开启 JavaScript 后领取红包。</noscript>
                <dialog id="rpl-dialog" aria-labelledby="rpl-prompt" aria-describedby="rpl-detail" data-csrf="<?= sh_club_e($csrf) ?>" data-can-share="<?= !empty($canShare) ? '1' : '0' ?>" data-login="<?= sh_club_e($loginUrl ?? '') ?>">
                    <form method="dialog">
                        <h2 id="rpl-prompt"></h2>
                        <p id="rpl-detail"></p>
                        <div id="rpl-share" hidden>
                            <strong id="rpl-post-title"></strong>
                            <label for="rpl-body">荐书正文<span id="rpl-count">0 / 200</span></label>
                            <textarea rows="4" id="rpl-body" placeholder="写下你推荐这本书的理由（1–200 字）"></textarea>
                        </div>
                        <p id="rpl-notice" role="alert"></p>
                        <div class="rpl-controls">
                            <button type="button" id="rpl-close" autofocus>知道了</button>
                            <a id="rpl-link" hidden></a>
                            <button type="submit" id="rpl-confirm" hidden></button>
                        </div>
                    </form>
                </dialog>
            <?php endif; ?>
        <?php endif; ?>
        <?php if (!empty($startUrl) || !empty($nextUrl)): ?>
            <nav class="rpl-pages" aria-label="红包翻页">
                <?php if (!empty($startUrl)): ?><a href="<?= sh_club_e($startUrl) ?>">回到第一页</a><?php endif; ?>
                <?php if (!empty($nextUrl)): ?><a href="<?= sh_club_e($nextUrl) ?>" rel="next">下一页 <span aria-hidden="true">→</span></a><?php endif; ?>
            </nav>
        <?php endif; ?>
    </div>
    <?php if ($rpSingle && empty($error)): ?>
        <div class="rpl-bar"><a class="rpl-wrap" href="/redpacket.php?book_id=<?= (int) $book['id'] ?>&amp;page=types">发红包</a></div>
    <?php endif; ?>
</section>
