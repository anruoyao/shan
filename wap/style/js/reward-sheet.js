(function () {
    'use strict';

    var sheet = document.querySelector('[data-reward-sheet]');
    if (!sheet) return;

    var bookId = Number(sheet.getAttribute('data-book-id') || 0);
    var owner = Number(sheet.getAttribute('data-owner') || 0);
    var loginUrl = sheet.getAttribute('data-reward-login') || '';
    var panel = sheet.querySelector('.reward-sheet__panel');
    var tabs = sheet.querySelector('[data-sheet-tabs]');
    var options = sheet.querySelector('[data-sheet-options]');
    var tipCustom = sheet.querySelector('[data-sheet-tip-custom]');
    var tipInput = sheet.querySelector('[data-sheet-tip-input]');
    var messageNode = sheet.querySelector('[data-sheet-message]');
    var balanceLabel = sheet.querySelector('[data-sheet-balance-label]');
    var balanceValue = sheet.querySelector('[data-sheet-balance]');
    var balanceSuffix = sheet.querySelector('[data-sheet-balance-suffix]');
    var buyNode = sheet.querySelector('[data-sheet-buy]');
    var accountLabel = sheet.querySelector('[data-sheet-account-label]');
    var accountValue = sheet.querySelector('[data-sheet-account]');
    var accountSuffix = sheet.querySelector('[data-sheet-account-suffix]');
    var submitButton = sheet.querySelector('[data-sheet-submit]');
    var tabButtons = Array.prototype.slice.call(sheet.querySelectorAll('[data-sheet-tab]'));

    var TICKETS = {
        recommend: { label: '推荐', ticket: '推荐票', currency: 'score', currencyLabel: '积分' },
        urge: { label: '催更', ticket: '催更票', currency: 'score', currencyLabel: '积分' },
        monthly: { label: '月票', ticket: '月票', currency: 'coins', currencyLabel: '金币' }
    };
    var TIP_PRESETS = ['100', '500', '1000', '5000', '10000', 'custom'];
    var state = {
        data: null,
        active: 'recommend',
        selection: { recommend: '1', urge: '1', monthly: '1', tip: '100' },
        loading: false,
        submitting: false
    };
    var opener = null;
    var closeTimer = null;

    function rewardsApi() {
        return window.ShbookRewards;
    }

    function setMessage(text, isError) {
        if (!messageNode) return;
        messageNode.textContent = text || '';
        messageNode.classList.toggle('is-error', !!isError);
        messageNode.hidden = !text;
    }

    function wallet() {
        return (state.data && state.data.wallet) || { score: 0, coins: 0, tickets: {} };
    }

    function ticketBalance(type) {
        var tickets = wallet().tickets || {};
        return Math.max(0, parseInt(tickets[type], 10) || 0);
    }

    function costOf(type) {
        var costs = (state.data && state.data.costs) || {};
        return Number(costs[type]) || 0;
    }

    function selectedTicketCount(type) {
        var value = state.selection[type];
        if (value === 'all') return ticketBalance(type);
        var count = parseInt(value, 10);
        return count > 0 ? count : 0;
    }

    function tipAmount() {
        var value = state.selection.tip === 'custom' && tipInput ? tipInput.value : state.selection.tip;
        var amount = Number(value);
        if (!isFinite(amount) || Math.floor(amount) !== amount || amount < 1 || amount > 1000000) return null;
        return amount;
    }

    function newBatch() {
        return Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10);
    }

    function isTicketTab(tab) {
        return Object.prototype.hasOwnProperty.call(TICKETS, tab);
    }

    function optionValues() {
        if (state.active === 'tip') return TIP_PRESETS.slice();
        return ['1', '2', '3', '4', '5', 'all'];
    }

    function renderTabs() {
        tabButtons.forEach(function (button) {
            var active = button.getAttribute('data-sheet-tab') === state.active;
            button.classList.toggle('is-active', active);
            button.setAttribute('aria-selected', active ? 'true' : 'false');
            button.setAttribute('tabindex', active ? '0' : '-1');
        });
    }

    function renderOptions() {
        if (!options) return;
        var config = TICKETS[state.active];
        options.textContent = '';
        optionValues().forEach(function (value) {
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'reward-sheet__option' + (value === 'custom' ? ' reward-sheet__option--custom' : '');
            button.setAttribute('data-sheet-option', value);
            var selected = state.selection[state.active] === value;
            button.classList.toggle('is-active', selected);
            button.setAttribute('aria-pressed', selected ? 'true' : 'false');

            var strong = document.createElement('strong');
            var small = document.createElement('span');
            if (state.active === 'tip') {
                if (value === 'custom') {
                    strong.textContent = '自定义';
                    small.textContent = '金额';
                } else {
                    strong.textContent = value;
                    small.textContent = '金币';
                }
            } else {
                strong.textContent = value === 'all' ? '全部' : value;
                small.textContent = config.ticket;
            }
            button.appendChild(strong);
            button.appendChild(small);
            options.appendChild(button);
        });
    }

    function renderSummary() {
        if (!balanceLabel || !balanceValue || !balanceSuffix || !buyNode || !accountLabel || !accountValue || !accountSuffix || !submitButton) return;
        var data = state.data;

        if (state.active === 'tip') {
            var amount = tipAmount();
            var coins = wallet().coins;
            if (tipCustom) tipCustom.hidden = state.selection.tip !== 'custom';
            balanceLabel.textContent = '打赏金币';
            balanceValue.textContent = amount === null ? '—' : String(amount);
            balanceSuffix.textContent = '金币';
            buyNode.hidden = true;
            buyNode.textContent = '';
            accountLabel.textContent = '金币余额';
            accountValue.textContent = data ? String(coins) : '—';
            accountSuffix.textContent = '金币';
            submitButton.textContent = amount === null ? '打赏' : '打赏 ' + amount + ' 金币';
            submitButton.disabled = !data || state.submitting || amount === null;
            return;
        }

        var config = TICKETS[state.active];
        if (tipCustom) tipCustom.hidden = true;
        var balance = ticketBalance(state.active);
        var count = selectedTicketCount(state.active);
        var missing = Math.max(0, count - balance);
        var cost = missing * costOf(state.active);

        balanceLabel.textContent = config.ticket + '余额';
        balanceValue.textContent = data ? String(balance) : '—';
        balanceSuffix.textContent = '张';
        if (data && missing > 0) {
            buyNode.hidden = false;
            buyNode.textContent = '购买数量：' + missing + '张（' + cost + ' ' + config.currencyLabel + '）';
        } else {
            buyNode.hidden = true;
            buyNode.textContent = '';
        }
        accountLabel.textContent = '余额';
        accountValue.textContent = data ? String(wallet()[config.currency] || 0) : '—';
        accountSuffix.textContent = config.currencyLabel;

        if (count > 0) {
            submitButton.textContent = '投' + count + '张' + config.label;
            submitButton.disabled = !data || state.submitting;
        } else {
            submitButton.textContent = '暂无可投票券';
            submitButton.disabled = true;
        }
    }

    function render() {
        renderTabs();
        renderOptions();
        renderSummary();
    }

    function syncWidgets() {
        var api = rewardsApi();
        if (!api || typeof api.load !== 'function') return;
        var widgets = document.querySelectorAll('[data-reward-widget]');
        Array.prototype.forEach.call(widgets, function (widget) {
            api.load(widget).catch(function () {});
        });
    }

    function loadData(force) {
        var api = rewardsApi();
        if (!api) return Promise.reject(new Error('奖励服务暂不可用，请稍后重试。'));
        var request = force && typeof api.refresh === 'function' ? api.refresh(bookId) : api.status(bookId);
        return request.then(function (data) {
            state.data = data;
            return data;
        });
    }

    function focusSheet() {
        var target = sheet.querySelector('.reward-sheet__tab.is-active') || sheet.querySelector('.reward-sheet__close');
        if (!target) return;
        try {
            target.focus({ preventScroll: true });
        } catch (ignore) {
            target.focus();
        }
    }

    function openSheet(tab) {
        if (!owner) {
            if (typeof window.openAuthModal === 'function') {
                window.openAuthModal('login', undefined, '登录后才能继续。');
            } else if (loginUrl) {
                window.location.assign(loginUrl);
            }
            return;
        }
        if (!state.submitting) {
            state.active = isTicketTab(tab) || tab === 'tip' ? tab : 'recommend';
            setMessage('', false);
        }
        if (closeTimer) {
            window.clearTimeout(closeTimer);
            closeTimer = null;
        }
        render();
        sheet.hidden = false;
        document.documentElement.classList.add('reward-sheet-open');
        window.requestAnimationFrame(function () {
            if (!sheet.hidden && !closeTimer) sheet.classList.add('is-open');
        });
        focusSheet();
        if (!state.data && !state.loading) {
            state.loading = true;
            loadData(false).then(function () {
                state.loading = false;
                render();
                syncWidgets();
            }).catch(function (error) {
                state.loading = false;
                setMessage(error.message || '奖励状态加载失败，请重试。', true);
            });
        }
    }

    function closeSheet() {
        if (sheet.hidden) return;
        sheet.classList.remove('is-open');
        document.documentElement.classList.remove('reward-sheet-open');
        if (closeTimer) window.clearTimeout(closeTimer);
        closeTimer = window.setTimeout(function () {
            sheet.hidden = true;
            closeTimer = null;
            if (opener && document.contains(opener)) {
                try {
                    opener.focus({ preventScroll: true });
                } catch (ignore) {
                    opener.focus();
                }
            }
            opener = null;
        }, 220);
    }

    function switchTab(tab) {
        if (state.submitting) return;
        if (!isTicketTab(tab) && tab !== 'tip') return;
        if (state.active === tab) return;
        state.active = tab;
        setMessage('', false);
        render();
    }

    function selectOption(value) {
        if (state.submitting) return;
        state.selection[state.active] = value;
        setMessage('', false);
        render();
        if (state.active === 'tip' && value === 'custom' && tipInput) {
            try {
                tipInput.focus({ preventScroll: true });
            } catch (ignore) {
                tipInput.focus();
            }
        }
    }

    function submitSheet() {
        if (state.submitting || !state.data) return;
        var api = rewardsApi();
        if (!api || typeof api.action !== 'function') {
            setMessage('奖励服务暂不可用，请稍后重试。', true);
            return;
        }

        if (state.active === 'tip') {
            var amount = tipAmount();
            if (amount === null) {
                setMessage('请输入 1 至 1000000 之间的整数金币。', true);
                return;
            }
            state.submitting = true;
            render();
            setMessage('正在提交，请稍候。', false);
            api.action('tip', '', bookId, amount).then(function (result) {
                state.data = result;
                state.submitting = false;
                state.selection.tip = '100';
                if (tipInput) tipInput.value = '100';
                render();
                syncWidgets();
                setMessage('打赏成功。', false);
            }).catch(function (error) {
                var message = error.message || '操作失败，请重试。';
                return loadData(true).catch(function () {}).then(function () {
                    state.submitting = false;
                    render();
                    setMessage(message, true);
                });
            });
            return;
        }

        var type = state.active;
        var config = TICKETS[type];
        var count = selectedTicketCount(type);
        if (count <= 0) {
            setMessage('暂无可投票券。', true);
            return;
        }
        var balance = ticketBalance(type);
        var missing = Math.max(0, count - balance);
        if (missing * costOf(type) > Number(wallet()[config.currency])) {
            setMessage(config.currency === 'coins' ? '金币不足，请先充值。' : '积分不足。', true);
            return;
        }
        var batch = newBatch();
        var chain = Promise.resolve();
        var exchanged = 0;
        var voted = 0;
        var index;
        for (index = 0; index < missing; index++) {
            (function (position) {
                chain = chain.then(function () {
                    return api.action('exchange', type, 0, undefined, batch + '-ex-' + position).then(function () {
                        exchanged++;
                    });
                });
            }(index));
        }
        for (index = 0; index < count; index++) {
            (function (position) {
                chain = chain.then(function () {
                    return api.action('vote', type, bookId, undefined, batch + '-vote-' + position).then(function (result) {
                        voted++;
                        return result;
                    });
                });
            }(index));
        }

        state.submitting = true;
        render();
        setMessage('正在提交，请稍候。', false);
        chain.then(function (result) {
            state.data = result;
            state.submitting = false;
            state.selection[type] = '1';
            render();
            syncWidgets();
            setMessage(missing > 0 ? '已兑换并投出 ' + count + ' 张' + config.ticket + '。' : '已投出 ' + count + ' 张' + config.ticket + '。', false);
        }).catch(function (error) {
            var message = error.message || '操作失败，请重试。';
            if (exchanged || voted) {
                message = '已确认兑换 ' + exchanged + ' 张、投出 ' + voted + ' 张' + config.ticket + '。' + message;
                state.selection[type] = '1';
            }
            return loadData(true).then(syncWidgets, function () { state.data = null; }).then(function () {
                state.submitting = false;
                render();
                setMessage(message, true);
            });
        });
    }

    document.addEventListener('click', function (event) {
        var trigger = event.target && event.target.closest ? event.target.closest('[data-reward-open]') : null;
        if (!trigger) return;
        event.preventDefault();
        opener = trigger;
        openSheet(trigger.getAttribute('data-reward-open'));
    });

    sheet.addEventListener('click', function (event) {
        var target = event.target;
        if (!target || !target.closest) return;
        var closeButton = target.closest('[data-reward-sheet-close]');
        if (closeButton && sheet.contains(closeButton)) {
            closeSheet();
            return;
        }
        var tab = target.closest('[data-sheet-tab]');
        if (tab && sheet.contains(tab)) {
            switchTab(tab.getAttribute('data-sheet-tab'));
            return;
        }
        var option = target.closest('[data-sheet-option]');
        if (option && options && options.contains(option)) {
            selectOption(option.getAttribute('data-sheet-option'));
        }
    });

    if (submitButton) submitButton.addEventListener('click', submitSheet);
    if (tipInput) tipInput.addEventListener('input', function () {
        if (state.active === 'tip') renderSummary();
    });

    if (tabs) tabs.addEventListener('keydown', function (event) {
        if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
        var current = tabButtons.indexOf(document.activeElement);
        if (current < 0) return;
        var next = event.key === 'ArrowRight' ? current + 1 : current - 1;
        if (next < 0) next = tabButtons.length - 1;
        if (next >= tabButtons.length) next = 0;
        event.preventDefault();
        switchTab(tabButtons[next].getAttribute('data-sheet-tab'));
        tabButtons[next].focus();
    });

    document.addEventListener('keydown', function (event) {
        if (sheet.hidden) return;
        if (event.key === 'Escape') {
            closeSheet();
            return;
        }
        if (event.key !== 'Tab' || !panel) return;
        var focusable = Array.prototype.filter.call(panel.querySelectorAll('button:not([disabled]), input:not([disabled]), [href], select, textarea, [tabindex]:not([tabindex="-1"])'), function (node) {
            return node.getClientRects().length > 0;
        });
        if (!focusable.length) {
            event.preventDefault();
            return;
        }
        var first = focusable[0];
        var last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    });

    render();
}());
