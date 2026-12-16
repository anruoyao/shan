(function () {
    'use strict';

    var endpoint = '/api/v1/reader-rewards.php';
    var requestKeys = {};
    var pending = {};
    var memory = {};

    function randomHex() {
        var bytes = new Uint8Array(16);
        if (window.crypto && window.crypto.getRandomValues) {
            window.crypto.getRandomValues(bytes);
        } else {
            for (var i = 0; i < bytes.length; i++) bytes[i] = Math.floor(Math.random() * 256);
        }
        var result = '';
        for (var j = 0; j < bytes.length; j++) result += ('0' + bytes[j].toString(16)).slice(-2);
        return result;
    }

    function keyFor(action, type, bookId) {
        return action + ':' + type + ':' + bookId;
    }

    function getRequestKey(key) {
        if (!requestKeys[key]) {
            try { requestKeys[key] = window.sessionStorage.getItem('sh_reward_request:' + key) || ''; } catch (ignore) {}
            if (!/^[0-9a-f]{32}$/.test(requestKeys[key])) requestKeys[key] = randomHex();
            try { window.sessionStorage.setItem('sh_reward_request:' + key, requestKeys[key]); } catch (ignoreStorage) {}
        }
        return requestKeys[key];
    }

    function readJson(response) {
        return response.json().catch(function () { throw new Error('奖励服务返回异常，请稍后重试。'); });
    }

    function api(options) {
        var init = { credentials: 'same-origin', cache: 'no-store', headers: {} };
        if (options.method === 'POST') {
            init.method = 'POST';
            init.headers['Content-Type'] = 'application/json';
            init.headers['X-Shbook-Rewards'] = '1';
            init.body = JSON.stringify(options.body);
        }
        return fetch(options.url || endpoint, init).then(function (response) {
            return readJson(response).then(function (payload) {
                if (!response.ok || !payload || (Number(payload.code) !== 0 && Number(payload.code) !== 1)) {
                    var error = new Error(payload && payload.msg ? payload.msg : '奖励服务暂不可用，请稍后重试。');
                    error.payload = payload;
                    throw error;
                }
                return payload.data || {};
            });
        });
    }

    function status(bookId) {
        var id = Number(bookId) || 0;
        var url = endpoint + (id > 0 ? '?book_id=' + encodeURIComponent(id) : '');
        if (memory[url]) return Promise.resolve(memory[url]);
        if (pending['get:' + url]) return pending['get:' + url];
        pending['get:' + url] = api({ url: url }).then(function (data) {
            memory[url] = data;
            return data;
        }).finally(function () { delete pending['get:' + url]; });
        return pending['get:' + url];
    }

    function action(actionName, type, bookId, coins, requestTag) {
        var id = Number(bookId) || 0;
        var baseKey = keyFor(actionName, actionName === 'tip' ? String(coins) : type, id);
        var key = requestTag ? baseKey + ':' + requestTag : baseKey;
        if (pending[key]) return pending[key];
        var body = { action: actionName, type: type || 'recommend', book_id: id };
        if (actionName === 'exchange' || actionName === 'vote' || actionName === 'tip') body.request_id = getRequestKey(key);
        if (actionName === 'tip') body.coins = coins;
        if (actionName === 'exchange') body.currency = type === 'monthly' ? 'coins' : 'score';
        pending[key] = api({ method: 'POST', body: body }).then(function (data) {
            memory[endpoint + (id > 0 ? '?book_id=' + id : '')] = data;
            delete requestKeys[key];
            try { window.sessionStorage.removeItem('sh_reward_request:' + key); } catch (ignoreStorage) {}
            return data;
        }).finally(function () { delete pending[key]; });
        return pending[key];
    }

    function refresh(bookId) {
        var id = Number(bookId) || 0;
        var url = endpoint + (id > 0 ? '?book_id=' + encodeURIComponent(id) : '');
        delete memory[url];
        return status(id);
    }

    function showAuth() {
        if (typeof window.openAuthModal === 'function') {
            window.openAuthModal('login');
            return true;
        }
        return false;
    }

    function owner(widget) {
        return Number(widget.getAttribute('data-owner') || 0) > 0;
    }

    function setText(root, selector, value) {
        var node = root.querySelector(selector);
        if (node && value !== undefined && value !== null) node.textContent = String(value);
    }

    function updateWidget(widget, data) {
        var wallet = data && data.wallet;
        var book = data && data.book;
        if (book) {
            setText(widget, '[data-reward-count="recommend"]', book.recommend);
            setText(widget, '[data-reward-count="urge"]', book.urge);
            setText(widget, '[data-reward-count="monthly"]', book.monthly);
            if (book.tips) {
                setText(widget, '[data-reward-tip-total]', book.tips.coins);
                var fans = widget.querySelector('[data-reward-fans]');
                if (fans) {
                    fans.textContent = '';
                    (book.tips.fans || []).forEach(function (fan) {
                        var item = document.createElement('li');
                        item.textContent = (fan.nickname || '读者') + ' · ' + fan.coins + ' 金币';
                        fans.appendChild(item);
                    });
                    if (!fans.children.length) {
                        var empty = document.createElement('li');
                        empty.textContent = '暂无打赏记录';
                        fans.appendChild(empty);
                    }
                }
            }
        }
        if (wallet) {
            setText(widget, '[data-reward-score]', wallet.score);
            setText(widget, '[data-reward-coins]', wallet.coins);
            setText(widget, '[data-reward-ticket="recommend"]', wallet.tickets && wallet.tickets.recommend);
            setText(widget, '[data-reward-ticket="urge"]', wallet.tickets && wallet.tickets.urge);
            setText(widget, '[data-reward-ticket="monthly"]', wallet.tickets && wallet.tickets.monthly);
            var checkin = widget.querySelector('[data-reward-action="checkin"]');
            if (checkin) {
                checkin.disabled = !!wallet.checked_in;
                checkin.textContent = wallet.checked_in ? '今日已签到' : '签到领积分';
            }
            if (widget.classList.contains('sh-reward-center')) {
                widget.querySelectorAll('[data-reward-action="exchange"]').forEach(function (button) {
                    button.disabled = false;
                });
            }
        }
        widget.removeAttribute('aria-busy');
    }

    function refreshWidgets(source, data) {
        if (data.wallet) {
            setText(document, '#jbnum', data.wallet.coins);
            setText(document, '#jfnum', data.wallet.score);
        }
        document.querySelectorAll('[data-reward-widget], [data-reward-center]').forEach(function (widget) {
            if (widget === source) updateWidget(widget, data);
            else {
                var sameBook = widget.getAttribute('data-book-id') === source.getAttribute('data-book-id');
                updateWidget(widget, { wallet: data.wallet, book: sameBook ? data.book : null });
            }
        });
    }

    function message(widget, text, isError) {
        var node = widget.querySelector('[data-reward-status]');
        if (node) {
            node.textContent = text || '';
            node.classList.toggle('is-error', !!isError);
            node.hidden = !text;
        }
    }

    function load(widget) {
        var bookId = Number(widget.getAttribute('data-book-id') || 0);
        widget.setAttribute('aria-busy', 'true');
        return status(bookId).then(function (data) {
            updateWidget(widget, data);
            return data;
        }).catch(function (error) {
            widget.removeAttribute('aria-busy');
            message(widget, error.message || '奖励状态加载失败，请重试。', true);
            throw error;
        });
    }

    function bind(widget) {
        if (widget.__rewardBound) return;
        widget.__rewardBound = true;
        load(widget).catch(function () {});
        widget.addEventListener('click', function (event) {
            var button = event.target.closest('[data-reward-action]');
            if (!button || !widget.contains(button) || button.disabled || widget.getAttribute('aria-busy') === 'true') return;
            var actionName = button.getAttribute('data-reward-action');
            var type = button.getAttribute('data-reward-type') || '';
            var bookId = Number(widget.getAttribute('data-book-id') || 0);
            if (!owner(widget)) {
                if (!showAuth()) {
                    var loginUrl = widget.getAttribute('data-reward-login');
                    if (loginUrl) window.location.assign(loginUrl);
                    else message(widget, '请先登录。', true);
                }
                return;
            }
            if (actionName === 'vote' && !bookId) return;
            if (actionName !== 'checkin' && actionName !== 'exchange' && actionName !== 'vote' && actionName !== 'tip') return;
            var coins;
            if (actionName === 'tip') {
                var input = widget.querySelector('[data-reward-tip-coins]');
                coins = Number(input ? input.value : 100);
                if (!Number.isInteger(coins) || coins < 1 || coins > 1000000) {
                    message(widget, '请输入 1 至 1000000 之间的整数金币。', true);
                    return;
                }
                if (!window.confirm('确认使用 ' + coins + ' 金币打赏本书？')) return;
            }
            button.disabled = true;
            widget.setAttribute('aria-busy', 'true');
            message(widget, '正在提交，请稍候。', false);
            action(actionName, type, bookId, coins).then(function (data) {
                button.disabled = false;
                refreshWidgets(widget, data);
                message(widget, actionName === 'checkin' ? '签到成功，已获得积分。' : '操作成功。', false);
            }).catch(function (error) {
                button.disabled = false;
                if (error.payload && error.payload.data) refreshWidgets(widget, error.payload.data);
                widget.removeAttribute('aria-busy');
                message(widget, error.message || '操作失败，请重试。', true);
            });
        });
    }

    function init() {
        var widgets = document.querySelectorAll('[data-reward-widget], [data-reward-center]');
        for (var i = 0; i < widgets.length; i++) bind(widgets[i]);
    }

    window.ShbookRewards = { load: load, action: action, status: status, refresh: refresh };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
}());
