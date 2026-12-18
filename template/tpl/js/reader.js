/* 山海书盟 · 读者端交互 */
(function () {
    'use strict';

    function $(id) {
        return document.getElementById(id);
    }

    function on(el, evt, fn) {
        if (el) {
            el.addEventListener(evt, fn, false);
        }
    }

    /* ---------- 移动端导航 ---------- */

    var menuBtn = $('shMenuBtn');
    var mobileNav = $('shMobileNav');
    on(menuBtn, 'click', function () {
        if (mobileNav) {
            var open = mobileNav.classList.toggle('is-open');
            menuBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
    });

    /* 首页横幅：支持手动切换，聚焦或悬停时暂停自动播放。 */
    var homeCarousel = document.querySelector('[data-sh-home-carousel]');
    if (homeCarousel) {
        var homeSlides = homeCarousel.querySelectorAll('[data-sh-home-slide]');
        var homeDots = homeCarousel.querySelectorAll('[data-sh-home-go]');
        var homeIndex = 0;
        var homeTimer = null;
        var reducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        function showHomeSlide(index) {
            homeIndex = (index + homeSlides.length) % homeSlides.length;
            for (var i = 0; i < homeSlides.length; i++) {
                homeSlides[i].hidden = i !== homeIndex;
                if (i === homeIndex) {
                    homeSlides[i].setAttribute('aria-current', 'true');
                } else {
                    homeSlides[i].removeAttribute('aria-current');
                }
            }
            for (var j = 0; j < homeDots.length; j++) {
                homeDots[j].setAttribute('aria-pressed', j === homeIndex ? 'true' : 'false');
            }
        }

        function stopHomeTimer() {
            if (homeTimer) {
                window.clearInterval(homeTimer);
                homeTimer = null;
            }
        }

        function startHomeTimer() {
            stopHomeTimer();
            if (!reducedMotion && homeSlides.length > 1 && document.visibilityState !== 'hidden'
                && !homeCarousel.matches(':hover') && !homeCarousel.contains(document.activeElement)) {
                homeTimer = window.setInterval(function () {
                    showHomeSlide(homeIndex + 1);
                }, 7000);
            }
        }

        on(homeCarousel.querySelector('[data-sh-home-prev]'), 'click', function () {
            showHomeSlide(homeIndex - 1);
            startHomeTimer();
        });
        on(homeCarousel.querySelector('[data-sh-home-next]'), 'click', function () {
            showHomeSlide(homeIndex + 1);
            startHomeTimer();
        });
        for (var d = 0; d < homeDots.length; d++) {
            on(homeDots[d], 'click', function () {
                showHomeSlide(Number(this.getAttribute('data-sh-home-go')));
                startHomeTimer();
            });
        }
        on(homeCarousel, 'mouseenter', stopHomeTimer);
        on(homeCarousel, 'mouseleave', startHomeTimer);
        on(homeCarousel, 'focusin', stopHomeTimer);
        on(homeCarousel, 'focusout', function (event) {
            if (!homeCarousel.contains(event.relatedTarget)) {
                startHomeTimer();
            }
        });
        on(document, 'visibilitychange', function () {
            if (document.visibilityState === 'hidden') {
                stopHomeTimer();
            } else {
                startHomeTimer();
            }
        });
        showHomeSlide(0);
        startHomeTimer();
    }

    /* 首页推荐：由读者选择封面切换。 */
    var feature = document.querySelector('[data-sh-feature]');
    if (feature) {
        var items = feature.querySelectorAll('[data-sh-feature-item]');
        var picks = feature.querySelectorAll('[data-sh-feature-pick]');
        var pickBar = feature.querySelector('.sh-feature__picks');
        if (pickBar) {
            pickBar.hidden = false;
        }
        feature.addEventListener('click', function (event) {
            var pick = event.target.closest('[data-sh-feature-pick]');
            if (!pick) {
                return;
            }
            var index = Number(pick.getAttribute('data-sh-feature-pick'));
            for (var i = 0; i < items.length; i++) {
                items[i].hidden = i !== index;
                picks[i].setAttribute('aria-pressed', i === index ? 'true' : 'false');
            }
        });
    }

    /* 目录：保留初始顺序，切换排序与搜索时重新计算可见章节。 */
    var chapters = $('shChapters');
    var chapterSearch = $('shChapterSearch');
    var chapterMore = $('shChapterMore');
    var chapterActions = $('shChapterActions');
    var chapterEmpty = $('shChapterEmpty');
    var orderBtns = document.querySelectorAll('[data-chapter-order]');
    if (chapters && chapterSearch && chapterMore && chapterActions && chapterEmpty) {
        var original = Array.prototype.slice.call(chapters.querySelectorAll('.sh-chapter'));
        var expanded = false;
        var limit = 30;

        function updateCatalog() {
            var key = chapterSearch.value.trim().toLowerCase();
            var shown = 0;
            var list = chapters.querySelectorAll('.sh-chapter');
            for (var i = 0; i < list.length; i++) {
                var title = (list[i].getAttribute('data-title') || '').toLowerCase();
                var match = !key || title.indexOf(key) !== -1;
                list[i].hidden = !match || (!key && !expanded && shown >= limit);
                if (match) {
                    shown++;
                }
            }
            chapterEmpty.hidden = !key || shown > 0;
            chapterActions.hidden = !!key || shown <= limit;
            chapterMore.setAttribute('aria-expanded', expanded ? 'true' : 'false');
            chapterMore.textContent = expanded ? '收起目录' : '展开全部目录';
        }

        on(chapterSearch, 'input', updateCatalog);
        for (var i = 0; i < orderBtns.length; i++) {
            on(orderBtns[i], 'click', function () {
                for (var j = 0; j < orderBtns.length; j++) {
                    var active = orderBtns[j] === this;
                    orderBtns[j].classList.toggle('is-active', active);
                    orderBtns[j].setAttribute('aria-pressed', active ? 'true' : 'false');
                }
                var order = this.getAttribute('data-chapter-order');
                var list = order === 'desc' ? original.slice().reverse() : original;
                var fragment = document.createDocumentFragment();
                for (var k = 0; k < list.length; k++) {
                    fragment.appendChild(list[k]);
                }
                chapters.appendChild(fragment);
                updateCatalog();
            });
        }
        on(chapterMore, 'click', function () {
            expanded = !expanded;
            updateCatalog();
            if (!expanded) {
                chapterSearch.focus();
            }
        });
        updateCatalog();
    }

    /* ---------- 阅读页设置 ---------- */

    var read = $('shRead');
    if (read) {
        var root = document.documentElement;
        var sizeKey = 'sh_read_size';
        var lineKey = 'sh_read_line';
        var themeKey = 'sh_read_theme';
        var size = parseFloat(localStorage.getItem(sizeKey) || '19');
        var line = parseFloat(localStorage.getItem(lineKey) || '2');
        var theme = localStorage.getItem(themeKey) || 'paper';

        function applyRead() {
            size = isFinite(size) ? Math.min(24, Math.max(15, size)) : 19;
            line = isFinite(line) ? Math.min(2.4, Math.max(1.6, line)) : 2;
            $('shLineBtn').textContent = '行距 ' + line.toFixed(1);
            read.style.setProperty('--sh-read-size', size + 'px');
            read.style.setProperty('--sh-read-line', line);
            read.classList.remove('is-sepia', 'is-night');
            document.body.classList.remove('is-night');
            if (theme === 'sepia') {
                read.classList.add('is-sepia');
            } else if (theme === 'night') {
                read.classList.add('is-night');
                document.body.classList.add('is-night');
            }
            var tBtns = document.querySelectorAll('[data-read-theme]');
            for (var i = 0; i < tBtns.length; i++) {
                var active = tBtns[i].getAttribute('data-read-theme') === theme;
                tBtns[i].classList.toggle('is-active', active);
                tBtns[i].setAttribute('aria-pressed', active ? 'true' : 'false');
            }
            if (root) {
                root.style.colorScheme = theme === 'night' ? 'dark' : 'light';
            }
        }

        on($('shFontMinus'), 'click', function () {
            size -= 1;
            applyRead();
            localStorage.setItem(sizeKey, size);
        });
        on($('shFontPlus'), 'click', function () {
            size += 1;
            applyRead();
            localStorage.setItem(sizeKey, size);
        });
        on($('shLineBtn'), 'click', function () {
            line = line >= 2.3 ? 1.7 : line + 0.15;
            applyRead();
            localStorage.setItem(lineKey, line.toFixed(2));
        });

        var themeBtns = document.querySelectorAll('[data-read-theme]');
        for (var t = 0; t < themeBtns.length; t++) {
            on(themeBtns[t], 'click', function () {
                theme = this.getAttribute('data-read-theme');
                localStorage.setItem(themeKey, theme);
                applyRead();
            });
        }

        applyRead();

        /* 阅读进度条 */
        var bar = $('shReadProgress');
        function updateProgress() {
            if (!bar) {
                return;
            }
            var h = document.documentElement.scrollHeight - window.innerHeight;
            var top = window.pageYOffset || document.documentElement.scrollTop || 0;
            var p = h > 0 ? Math.min(100, Math.max(0, (top / h) * 100)) : 0;
            bar.style.width = p + '%';
        }
        window.addEventListener('scroll', updateProgress, { passive: true });
        window.addEventListener('resize', updateProgress);
        updateProgress();
    }

    /* ---------- 详情页书评 ---------- */

    var bookReviewForm = $('formcomment');
    if (bookReviewForm && bookReviewForm.dataset.reviewBook) {
        var reviewText = bookReviewForm.elements.comment;
        var reviewSubmit = bookReviewForm.elements.newcommu;
        var reviewStatus = bookReviewForm.querySelector('.sh-book-review-status');

        function updateReviewLength() {
            $('cgNum').textContent = reviewText.maxLength - reviewText.value.length;
        }

        reviewText.addEventListener('input', updateReviewLength);
        bookReviewForm.addEventListener('submit', async function (event) {
            var authenticated = typeof uid !== 'undefined' && Number(uid);
            if (!authenticated) {
                // 需要登录的表单由共享弹窗处理；匿名评论则交回原生表单提交。
                if (bookReviewForm.hasAttribute('data-auth-required')) {
                    event.preventDefault();
                    if (typeof openAuthModal === 'function') openAuthModal('login');
                }
                return;
            }
            event.preventDefault();
            if (reviewSubmit.disabled) return;
            if (getcookie('ComMember_' + bookReviewForm.dataset.reviewBook) == 1) {
                reviewStatus.textContent = '24 小时内只能发表一次书评。';
                reviewStatus.hidden = false;
                return;
            }
            if (!reviewText.value.trim()) {
                reviewText.focus();
                return;
            }

            reviewSubmit.disabled = true;
            reviewStatus.hidden = true;
            try {
                var response = await fetch(bookReviewForm.action, {
                    method: 'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    body: new FormData(bookReviewForm)
                });
                if (!response.ok) throw new Error();
                var result = await response.json();
                reviewStatus.textContent = result.data || '提交书评失败，请重试。';
                if (Number(result.code) === 1) {
                    bookReviewForm.reset();
                    updateReviewLength();
                    commentNow(bookReviewForm.dataset.reviewBook, 1, 'no');
                }
            } catch (error) {
                reviewStatus.textContent = '提交书评失败，请重试。';
            } finally {
                reviewSubmit.disabled = false;
                reviewStatus.hidden = false;
            }
        });
    }

    /* ---------- 阅读页段落评论 ---------- */

    var paragraphContent = $('shReadContent');
    var paragraphPanel = $('shParagraphComments');
    if (paragraphContent && paragraphPanel) {
        var paragraphSelector = 'p[data-comment-chapter][data-comment-paragraph]';
        var paragraphLayout = paragraphPanel.parentElement;
        var paragraphBox = $('ccbox');
        var paragraphClose = $('shParagraphCommentClose');
        var paragraphTotal = $('shParagraphCommentTotal');
        var paragraphHint = $('shParagraphCommentHint');
        var paragraphForm = $('shParagraphCommentForm');
        var paragraphText = $('comment');
        var paragraphImage = $('shParagraphImage');
        var paragraphImageDraft = $('shParagraphImageDraft');
        var paragraphImageName = $('shParagraphImageName');
        var paragraphStatus = $('shParagraphCommentStatus');
        var paragraphLogin = $('shParagraphCommentLogin');
        var activeParagraph = null;
        var commentRequest = null;
        var commentDrafts = new WeakMap();
        var commentImages = new WeakMap();

        function showCommentImage(paragraph) {
            var image = commentImages.get(paragraph);
            paragraphImageName.textContent = image ? image.name : '';
            paragraphImageDraft.hidden = !image;
        }

        async function validateCommentImage(file) {
            if (file.type ? !/^image\/(jpeg|png|webp)$/.test(file.type) : !/\.(jpe?g|png|webp)$/i.test(file.name)) {
                throw new Error('请选择 JPEG、PNG 或 WebP 图片。');
            }
            if (file.size > 4 * 1024 * 1024) throw new Error('图片大小不能超过 4 MiB。');
            var url = URL.createObjectURL(file);
            try {
                var image = await new Promise(function (resolve, reject) {
                    var preview = new Image();
                    preview.onload = function () { resolve(preview); };
                    preview.onerror = function () { reject(new Error('无法读取所选图片。')); };
                    preview.src = url;
                });
                if (Math.max(image.naturalWidth, image.naturalHeight) > 4096) {
                    throw new Error('图片最长边不能超过 4096 像素。');
                }
            } finally {
                URL.revokeObjectURL(url);
            }
        }

        function updateParagraphButton(paragraph, button, count) {
            paragraph.dataset.commentCount = count;
            button.dataset.count = count || '';
            button.classList.toggle('has-comments', count > 0);
            button.setAttribute('aria-label', '第 ' + paragraph.dataset.commentParagraph + ' 段评论' + (count ? '，' + count + ' 条' : ''));
        }

        function prepareParagraphs() {
            paragraphContent.querySelectorAll(paragraphSelector).forEach(function (paragraph) {
                if (paragraph.querySelector('.sh-paracomment-btn')) return;
                var button = document.createElement('button');
                button.type = 'button';
                button.className = 'sh-paracomment-btn';
                button.setAttribute('aria-controls', paragraphPanel.id);
                button.setAttribute('aria-expanded', 'false');
                updateParagraphButton(paragraph, button, Number(paragraph.dataset.commentCount));
                paragraph.appendChild(button);
            });
        }

        function showCommentMessage(message, retry) {
            var label = document.createElement('p');
            label.className = 'sh-paracomment-message';
            label.textContent = message;
            paragraphBox.replaceChildren(label);
            if (retry) {
                var button = document.createElement('button');
                button.type = 'button';
                button.className = 'sh-iconbtn';
                button.textContent = '重试';
                button.addEventListener('click', function () { loadParagraphComments(activeParagraph); });
                paragraphBox.appendChild(button);
            }
        }

        function loadParagraphComments(paragraph) {
            if (commentRequest) commentRequest.abort();
            var request = new AbortController();
            commentRequest = request;
            paragraphBox.scrollTop = 0;
            paragraphBox.setAttribute('aria-busy', 'true');
            showCommentMessage('正在加载评论…');
            var url = 'ajax.php?my=xidcmt&xid=' + paragraph.dataset.commentChapter + '&idx=' + paragraph.dataset.commentParagraph;
            if (typeof jslang !== 'undefined') url += '&lang=' + encodeURIComponent(jslang);
            fetch(url, { signal: request.signal, cache: 'no-store' }).then(function (response) {
                if (!response.ok) throw new Error('Comment list unavailable');
                return response.text();
            }).then(function (html) {
                if (commentRequest !== request) return;
                paragraphBox.innerHTML = html;
                var count = paragraphBox.querySelectorAll('.ulc > li').length;
                paragraphTotal.textContent = count + ' 条';
                updateParagraphButton(paragraph, paragraph.querySelector('.sh-paracomment-btn'), count);
            }).catch(function () {
                if (commentRequest === request) showCommentMessage('评论加载失败，请重试。', true);
            }).finally(function () {
                if (commentRequest === request) {
                    commentRequest = null;
                    paragraphBox.removeAttribute('aria-busy');
                }
            });
        }

        function updateCommentLength() {
            $('cgNum').textContent = paragraphText.maxLength - paragraphText.value.length;
        }

        function sizeCommentPanel() {
            if (paragraphPanel.hidden) return;
            var top = Math.max(70, paragraphLayout.getBoundingClientRect().top + parseFloat(getComputedStyle(paragraphLayout).paddingTop));
            paragraphPanel.style.setProperty('--sh-comment-top', top + 'px');
        }

        window.addEventListener('scroll', sizeCommentPanel, { passive: true });
        window.addEventListener('resize', sizeCommentPanel);

        function selectParagraph(paragraph, fromKeyboard) {
            var opening = paragraphPanel.hidden;
            var top = paragraph.getBoundingClientRect().top;
            var button = paragraph.querySelector('.sh-paracomment-btn');
            if (activeParagraph && activeParagraph !== paragraph) {
                activeParagraph.classList.remove('is-comment-active');
                activeParagraph.querySelector('.sh-paracomment-btn').setAttribute('aria-expanded', 'false');
            }
            activeParagraph = paragraph;
            paragraph.classList.add('is-comment-active');
            button.setAttribute('aria-expanded', 'true');
            paragraphHint.textContent = '第 ' + paragraph.dataset.commentParagraph + ' 段';
            paragraphTotal.textContent = paragraph.dataset.commentCount + ' 条';
            paragraphPanel.hidden = false;
            paragraphLayout.classList.add('has-paragraph-comments');
            if (opening) window.scrollBy(0, paragraph.getBoundingClientRect().top - top);
            sizeCommentPanel();
            if (paragraphForm) {
                paragraphForm.action = 'ajax.php?my=idxcmt&xid=' + paragraph.dataset.commentChapter;
                $('idx').value = paragraph.dataset.commentParagraph;
                paragraphText.value = commentDrafts.get(paragraph) || '';
                paragraphImage.value = '';
                showCommentImage(paragraph);
                paragraphStatus.hidden = true;
                updateCommentLength();
            }
            if (fromKeyboard) paragraphClose.focus({ preventScroll: true });
            loadParagraphComments(paragraph);
        }

        function closeParagraphComments(restoreFocus) {
            if (!activeParagraph) return;
            var paragraph = activeParagraph;
            var top = paragraph.getBoundingClientRect().top;
            var button = paragraph.querySelector('.sh-paracomment-btn');
            activeParagraph = null;
            if (commentRequest) commentRequest.abort();
            commentRequest = null;
            paragraphBox.removeAttribute('aria-busy');
            paragraph.classList.remove('is-comment-active');
            button.setAttribute('aria-expanded', 'false');
            paragraphPanel.hidden = true;
            paragraphLayout.classList.remove('has-paragraph-comments');
            if (paragraph.isConnected) {
                window.scrollBy(0, paragraph.getBoundingClientRect().top - top);
                if (restoreFocus) button.focus({ preventScroll: true });
            }
            if (/^#xidcmt_\d+_\d+$/.test(location.hash)) {
                history.replaceState(history.state, '', location.pathname + location.search);
            }
        }

        prepareParagraphs();
        new MutationObserver(function (changes) {
            if (activeParagraph && !activeParagraph.isConnected) closeParagraphComments(false);
            if (changes.some(function (change) {
                return Array.prototype.some.call(change.addedNodes, function (node) {
                    return node.nodeType === 1 && (node.matches(paragraphSelector) || node.querySelector(paragraphSelector));
                });
            })) prepareParagraphs();
        }).observe(paragraphContent, { childList: true, subtree: true });

        paragraphContent.addEventListener('click', function (event) {
            if (event.target.closest('a') || !window.getSelection().isCollapsed) return;
            var paragraph = event.target.closest(paragraphSelector);
            if (!paragraph) return;
            if (paragraph !== activeParagraph) selectParagraph(paragraph, event.detail === 0);
            else if (event.detail === 0) paragraphClose.focus({ preventScroll: true });
        });
        paragraphClose.addEventListener('click', function () { closeParagraphComments(true); });
        document.addEventListener('keydown', function (event) {
            if (event.key !== 'Escape' || paragraphPanel.hidden) return;
            if (document.body.classList.contains('sh-auth-open') || $('recomment').style.display === 'block') return;
            closeParagraphComments(paragraphPanel.contains(document.activeElement));
        });

        on(paragraphLogin, 'click', function () {
            if (!activeParagraph) return;
            var data = activeParagraph.dataset;
            history.replaceState(history.state, '', '#xidcmt_' + data.commentChapter + '_' + data.commentParagraph);
        });

        if (paragraphForm) {
            var paragraphSubmit = paragraphForm.querySelector('button[type="submit"]');
            paragraphText.addEventListener('input', function () {
                if (activeParagraph) commentDrafts.set(activeParagraph, paragraphText.value);
                updateCommentLength();
            });
            paragraphImage.addEventListener('change', function () {
                var file = paragraphImage.files[0];
                if (file && activeParagraph) {
                    commentImages.set(activeParagraph, file);
                    showCommentImage(activeParagraph);
                    paragraphStatus.hidden = true;
                }
                paragraphImage.value = '';
            });
            $('shParagraphImageRemove').addEventListener('click', function () {
                commentImages.delete(activeParagraph);
                paragraphImage.focus();
                showCommentImage(activeParagraph);
                paragraphStatus.hidden = true;
            });
            paragraphForm.addEventListener('submit', async function (event) {
                event.preventDefault();
                if (!activeParagraph || paragraphSubmit.disabled) return;
                var paragraph = activeParagraph;
                var draft = paragraphText.value;
                var image = commentImages.get(paragraph);
                if (!draft.trim() && !image) {
                    paragraphStatus.textContent = '请输入评论内容或添加图片。';
                    paragraphStatus.hidden = false;
                    return;
                }
                var action = paragraphForm.action;
                var body = new FormData(paragraphForm);
                if (image) body.set('image', image);
                else body.delete('image');
                paragraphStatus.hidden = true;
                paragraphSubmit.disabled = true;
                var errorMessage = '发表评论失败，请重试。';
                try {
                    if (image) {
                        try {
                            await validateCommentImage(image);
                        } catch (error) {
                            errorMessage = error.message;
                            throw error;
                        }
                    }
                    var response = await fetch(action, {
                        method: 'POST',
                        headers: { 'X-Requested-With': 'XMLHttpRequest' },
                        body: body
                    });
                    var result = await response.json();
                    if (!response.ok || Number(result.code) !== 1) {
                        errorMessage = result.data || errorMessage;
                        throw new Error(errorMessage);
                    }
                    if (commentDrafts.get(paragraph) === draft) commentDrafts.delete(paragraph);
                    if (commentImages.get(paragraph) === image) commentImages.delete(paragraph);
                    if (activeParagraph === paragraph) {
                        paragraphText.value = commentDrafts.get(paragraph) || '';
                        updateCommentLength();
                        showCommentImage(paragraph);
                        loadParagraphComments(paragraph);
                    } else {
                        updateParagraphButton(paragraph, paragraph.querySelector('.sh-paracomment-btn'), Number(paragraph.dataset.commentCount) + 1);
                    }
                } catch (error) {
                    if (activeParagraph === paragraph) {
                        paragraphStatus.textContent = errorMessage;
                        paragraphStatus.hidden = false;
                    }
                } finally {
                    paragraphSubmit.disabled = false;
                }
            });
        }

        var commentHash = location.hash.match(/^#xidcmt_(\d+)_(\d+)$/);
        if (commentHash) {
            var linkedParagraph = paragraphContent.querySelector('[data-comment-chapter="' + commentHash[1] + '"][data-comment-paragraph="' + commentHash[2] + '"]');
            if (linkedParagraph) {
                selectParagraph(linkedParagraph, false);
                linkedParagraph.scrollIntoView({ block: 'center' });
            }
        }
    }

    /* ---------- 搜索结果高亮 ---------- */

    var hl = document.querySelectorAll('[data-sh-key]');
    if (hl.length) {
        for (var h = 0; h < hl.length; h++) {
            var key = hl[h].getAttribute('data-sh-key');
            if (!key) {
                continue;
            }
            var label = hl[h].textContent;
            var safe = key.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            var pattern = new RegExp(safe, 'gi');
            var match;
            var end = 0;
            var fragment = document.createDocumentFragment();
            while ((match = pattern.exec(label)) !== null) {
                fragment.appendChild(document.createTextNode(label.slice(end, match.index)));
                var mark = document.createElement('em');
                mark.className = 'sh-hl';
                mark.textContent = match[0];
                fragment.appendChild(mark);
                end = pattern.lastIndex;
            }
            if (end) {
                fragment.appendChild(document.createTextNode(label.slice(end)));
                hl[h].textContent = '';
                hl[h].appendChild(fragment);
            }
        }
    }
})();
