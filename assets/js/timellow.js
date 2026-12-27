let timellowScrollloadInstance = null;
let timellowLikesDelegated = false;

const TIMELLOW_FANCYBOX_OPTIONS = {
    Thumbs: {
        autoStart: false
    },
    Toolbar: {
        display: {
            left: ['infobar'],
            middle: ['zoomIn', 'zoomOut', 'toggle1to1', 'rotateCCW', 'rotateCW', 'flipX', 'flipY'],
            right: ['slideshow', 'thumbs', 'close']
        }
    },
    loop: true,
    keyboard: {
        Escape: 'close',
        Delete: 'close',
        Backspace: 'close',
        PageUp: 'next',
        PageDown: 'prev',
        ArrowUp: 'next',
        ArrowDown: 'prev',
        ArrowRight: 'next',
        ArrowLeft: 'prev'
    }
};

function bindFancybox() {
    if (typeof window.Fancybox !== 'undefined' && typeof window.Fancybox.bind === 'function') {
        window.Fancybox.bind('[data-fancybox]', TIMELLOW_FANCYBOX_OPTIONS);
    }
}

$(function () {
    printCopyright();
    bindFancybox();
    initLikes();
    initInfiniteScroll();
    initPjaxNavigation();

    // 顶部容器滚动背景色变化功能
    const scrollThreshold = 264;
    let lastScrollState = false;

    function toggleIcons(isScrolled) {
        $('.tc-user, .tc-music, .tc-edit, .tc-setting').each(function () {
            const $iconContainer = $(this);
            const iconType = $iconContainer.data('icon');
            const newIconType = isScrolled ? iconType + '-outline' : iconType;

            const $preloadedIcon = $(`.preloaded-icons [data-icon="${newIconType}"]`);
            if ($preloadedIcon.length) {
                $iconContainer.html($preloadedIcon.html());
            }
        });

        if (window.TimellowGlobalMusic && typeof window.TimellowGlobalMusic.syncTopButtonState === 'function') {
            window.TimellowGlobalMusic.syncTopButtonState();
        }
    }

    $(window).scroll(function () {
        const $topContainer = $('.top-container');
        const scrollTop = $(this).scrollTop();
        const isScrolled = scrollTop > scrollThreshold;

        if (isScrolled !== lastScrollState) {
            if (isScrolled) {
                $topContainer.addClass('scrolled');
                toggleIcons(true);
            } else {
                $topContainer.removeClass('scrolled');
                toggleIcons(false);
            }

            lastScrollState = isScrolled;
        }
    });

    $(window).trigger('scroll');

    // 全文按钮点击事件
    $(document).on('click', '.show_all_btn', function() {
        const $btn = $(this);
        const cid = $btn.data('cid');
        const $summary = $('.summary-' + cid);
        const $fullContent = $('.full_content-' + cid);

        $summary.addClass('hidden');
        $fullContent.removeClass('hidden');
    });

    // 收起按钮点击事件
    $(document).on('click', '.hide_all_btn', function() {
        const $btn = $(this);
        const cid = $btn.data('cid');
        const $summary = $('.summary-' + cid);
        const $fullContent = $('.full_content-' + cid);

        $summary.removeClass('hidden');
        $fullContent.addClass('hidden');
    });

    initBackToTop();
});

function destroyInfiniteScroll() {
    if (!timellowScrollloadInstance) {
        return;
    }

    try {
        timellowScrollloadInstance.lock();
        if (typeof timellowScrollloadInstance.detachScrollListener === 'function') {
            timellowScrollloadInstance.detachScrollListener();
        }
        if (
            timellowScrollloadInstance.scrollListenerWrapThrottle &&
            typeof timellowScrollloadInstance.scrollListenerWrapThrottle.cancel === 'function'
        ) {
            timellowScrollloadInstance.scrollListenerWrapThrottle.cancel();
        }
        if (
            timellowScrollloadInstance.resizeListenerWrapThrottle &&
            typeof timellowScrollloadInstance.resizeListenerWrapThrottle.cancel === 'function'
        ) {
            timellowScrollloadInstance.resizeListenerWrapThrottle.cancel();
        }
    } catch (e) {}

    timellowScrollloadInstance = null;
}

// 无限滚动功能
function initInfiniteScroll() {
    destroyInfiniteScroll();

    const containerEl = document.querySelector('.content-container .scrollload-container') || document.querySelector('.scrollload-container');
    const contentEl = containerEl ? containerEl.querySelector('.scrollload-content') : null;

    if (!containerEl || !contentEl) {
        return;
    }

    const $scope = $('.content-container');
    const $pagination = $scope.find('.pagination');
    const $currentPageEl = $pagination.find('.current-page');
    const $totalPagesEl = $pagination.find('.total-pages');
    const $nextPageUrlEl = $pagination.find('.next-page-url');

    if (!$pagination.length || !$currentPageEl.length || !$totalPagesEl.length || !$nextPageUrlEl.length) {
        return;
    }

    const state = {
        currentPage: parseInt($currentPageEl.attr('data-page'), 10) || 1,
        totalPages: parseInt($totalPagesEl.attr('data-total'), 10) || 1,
        nextPageUrl: $nextPageUrlEl.attr('data-url') || ''
    };

    if (!state.nextPageUrl || state.currentPage >= state.totalPages) {
        return;
    }

    const postSelector = '.post-item';

    timellowScrollloadInstance = new Scrollload({
        container: containerEl,
        content: contentEl,
        threshold: 100,
        loadingHtml: `
            <div class="scrollload-loading">
                <div class="loading-spinner"></div>
                <span>正在加载更多内容...</span>
            </div>
        `,
        noMoreDataHtml: `
            <div class="scrollload-nomore">
                <span>没有更多内容了</span>
            </div>
        `,
        exceptionHtml: `
            <div class="scrollload-error">
                <span>加载失败，请稍后重试</span>
                <button class="retry-btn" onclick="window.TimellowPjax ? window.TimellowPjax.navigate(window.location.href, { replace: true }) : location.reload()">重新加载</button>
            </div>
        `,
        loadMore: function(sl) {
            if (!state.nextPageUrl) {
                sl.noMoreData();
                return;
            }
            loadNextPage(state, sl, postSelector);
        }
    });
}

function loadNextPage(state, scrollloadInstance, postSelector) {
    if (!state.nextPageUrl) {
        scrollloadInstance.noMoreData();
        return;
    }

    $.ajax({
        url: state.nextPageUrl,
        type: 'GET',
        dataType: 'html',
        success: function(response) {
            if (scrollloadInstance !== timellowScrollloadInstance) {
                return;
            }

            try {
                const $response = $(response);
                const $newPosts = $response.find('.scrollload-content ' + postSelector);

                if ($newPosts.length === 0) {
                    scrollloadInstance.noMoreData();
                    return;
                }

                const $content = $('.content-container .scrollload-content');
                $newPosts.each(function() {
                    const $newItem = $(this).appendTo($content);
                    if (window.Alpine) {
                        window.Alpine.initTree($newItem[0]);
                    }

                    const $likeContainer = $newItem.find('.pcc-like-list');
                    if ($likeContainer.length) {
                        const cid = $likeContainer.data('cid');
                        if (cid) {
                            loadLikeData(cid, $likeContainer);
                        }
                    }

                    const $musicPlayers = $newItem.find('[data-music-player]');
                    if ($musicPlayers.length && window.IcefoxMusicManager) {
                        $musicPlayers.each(function() {
                            if (!this.dataset.musicPlayerInitialized) {
                                const player = new MusicPlayer(this);
                                window.IcefoxMusicManager.register(player);
                                this.dataset.musicPlayerInitialized = 'true';
                            }
                        });
                    }
                });

                bindFancybox();

                const $newPagination = $response.find('.pagination').first();
                if ($newPagination.length) {
                    state.currentPage = parseInt($newPagination.find('.current-page').attr('data-page'), 10) || (state.currentPage + 1);
                    state.totalPages = parseInt($newPagination.find('.total-pages').attr('data-total'), 10) || state.totalPages;
                    state.nextPageUrl = $newPagination.find('.next-page-url').attr('data-url') || '';

                    $('.content-container .current-page').attr('data-page', state.currentPage);
                    $('.content-container .total-pages').attr('data-total', state.totalPages);
                    $('.content-container .next-page-url').attr('data-url', state.nextPageUrl);
                }

                if (!state.nextPageUrl || state.currentPage >= state.totalPages) {
                    scrollloadInstance.noMoreData();
                    return;
                }

                scrollloadInstance.unLock();
            } catch (error) {
                scrollloadInstance.throwException();
            }
        },
        error: function(xhr) {
            if (scrollloadInstance !== timellowScrollloadInstance) {
                return;
            }

            if (xhr.status === 404) {
                scrollloadInstance.noMoreData();
            } else {
                scrollloadInstance.throwException();
            }
        }
    });
}

// 获取或生成匿名用户ID
function getAnonymousId() {
    let anonymousId = localStorage.getItem('timellow_anonymous_id');
    if (!anonymousId) {
        anonymousId = 'anon_' + Date.now() + '_' + Math.random().toString(36).substr(2, 9);
        localStorage.setItem('timellow_anonymous_id', anonymousId);
    }
    return anonymousId;
}

function refreshPageLikes() {
    getAnonymousId();

    const $scope = $('.content-container');
    $scope.find('.pcc-like-list').hide();

    $scope.find('.post-comment-container').each(function() {
        const $commentContainer = $(this);
        const $commentList = $commentContainer.find('.pcc-comment-list');
        const hasComments = $commentList.find('.pcc-comment-item').length > 0;

        if (!hasComments) {
            $commentContainer.hide();
        }
    });

    $scope.find('.pcc-like-list').each(function() {
        const $likeContainer = $(this);
        const cid = $likeContainer.data('cid');
        if (cid) {
            loadLikeData(cid, $likeContainer);
        }
    });
}

// 初始化点赞功能
function initLikes() {
    refreshPageLikes();

    if (!timellowLikesDelegated) {
        timellowLikesDelegated = true;
        $(document).on('click', '.pcc-like-list', function(e) {
            e.stopPropagation();
            const cid = $(this).data('cid');
            if (cid) {
                doToggleLike(cid, $(this));
            }
        });
    }
}

// 加载点赞数据
function loadLikeData(cid, $container) {
    const anonymousId = getAnonymousId();
    const commentAuthor = localStorage.getItem('timellow_comment_author') || '';
    const commentEmail = localStorage.getItem('timellow_comment_email') || '';

    let url = window.TIMELLOW_CONFIG.actionUrl + '?do=getLikes&cid=' + encodeURIComponent(cid) + '&anonymous_id=' + encodeURIComponent(anonymousId);

    if (commentAuthor && commentEmail) {
        url += '&comment_author=' + encodeURIComponent(commentAuthor) + '&comment_email=' + encodeURIComponent(commentEmail);
    }

    $.ajax({
        url: url,
        type: 'GET',
        dataType: 'json',
        headers: {
            'X-WP-Nonce': window.TIMELLOW_CONFIG.restNonce || ''
        },
        success: function(response) {
            if (response.success) {
                updateLikeUI($container, response.likes, response.isLiked, response.likeUsers || []);
            }
        }
    });
}

// 切换点赞状态
function doToggleLike(cid, $container) {
    if ($container.hasClass('liking')) {
        return;
    }

    $container.addClass('liking');

    const anonymousId = getAnonymousId();
    const commentAuthor = localStorage.getItem('timellow_comment_author') || '';
    const commentEmail = localStorage.getItem('timellow_comment_email') || '';

    let url = window.TIMELLOW_CONFIG.actionUrl + '?do=like&cid=' + encodeURIComponent(cid) + '&anonymous_id=' + encodeURIComponent(anonymousId);

    if (commentAuthor && commentEmail) {
        url += '&comment_author=' + encodeURIComponent(commentAuthor) + '&comment_email=' + encodeURIComponent(commentEmail);
    }

    $.ajax({
        url: url,
        type: 'POST',
        dataType: 'json',
        headers: {
            'X-WP-Nonce': window.TIMELLOW_CONFIG.restNonce || ''
        },
        success: function(response) {
            if (response.success) {
                updateLikeUI($container, response.likes, response.isLiked, response.likeUsers || []);
            }
        },
        complete: function() {
            $container.removeClass('liking');
        }
    });
}

// 更新点赞UI
function updateLikeUI($container, likes, isLiked, likeUsers) {
    if (!$container || !$container.length || !$container[0].isConnected) {
        return;
    }

    const cid = $container.data('cid');
    const $commentContainer = $container.closest('.post-comment-container');

    likes = parseInt(likes, 10) || 0;

    if (likes === 0) {
        $container.hide();

        const $commentList = $commentContainer.find('.pcc-comment-list');
        const hasComments = $commentList.find('.pcc-comment-item').length > 0;

        if (!hasComments) {
            $commentContainer.hide();
        }

        const $menuBtn = $('.like-menu-btn[data-cid="' + cid + '"]');
        const $menuText = $menuBtn.find('.like-menu-text');
        const $menuIcon = $menuBtn.find('.like-menu-icon');
        $menuText.text('点赞');
        $menuIcon.attr('fill', 'none');
        $menuIcon.css('color', '');
        return;
    }

    $container.show();
    $commentContainer.show();

    const $icon = $container.find('.like-icon');
    if (isLiked) {
        $icon.attr('fill', 'currentColor');
        $icon.css('color', '#ff6b6b');
    } else {
        $icon.attr('fill', 'none');
        $icon.css('color', '');
    }

    const $usersText = $container.find('.like-users-text');
    const likesText = generateLikesText(likes, likeUsers);
    $usersText.text(likesText);

    const $menuBtn = $('.like-menu-btn[data-cid="' + cid + '"]');
    const $menuText = $menuBtn.find('.like-menu-text');
    const $menuIcon = $menuBtn.find('.like-menu-icon');

    if (isLiked) {
        $menuText.text('取消点赞');
        $menuIcon.attr('fill', 'currentColor');
        $menuIcon.css('color', '#ff6b6b');
    } else {
        $menuText.text('点赞');
        $menuIcon.attr('fill', 'none');
        $menuIcon.css('color', '');
    }
}

function normalizeLikeUsersForDisplay(likeUsers) {
    if (!Array.isArray(likeUsers)) {
        return [];
    }

    let hasAnonymousUser = false;

    return likeUsers.reduce((users, user) => {
        const author = user && typeof user.author === 'string' ? user.author.trim() : '';
        const displayAuthor = author || '匿名用户';

        if (displayAuthor === '匿名用户') {
            if (hasAnonymousUser) {
                return users;
            }

            hasAnonymousUser = true;
        }

        users.push(Object.assign({}, user || {}, {
            author: displayAuthor
        }));

        return users;
    }, []);
}

function generateLikesText(likes, likeUsers) {
    if (likes === 0) {
        return '0 个点赞';
    }

    const displayUsers = normalizeLikeUsersForDisplay(likeUsers);

    if (displayUsers.length === 0) {
        return likes + ' 个点赞';
    }

    const displayCount = Math.min(3, displayUsers.length);
    const names = displayUsers.slice(0, displayCount).map(user => user.author).join('、');

    return names + '、' + likes + '个点赞';
}

// Alpine.js 中的点赞函数（从菜单点击）
window.toggleLike = function(event, cid) {
    event.stopPropagation();
    const $container = $('.pcc-like-list[data-cid="' + cid + '"]');
    if ($container.length) {
        doToggleLike(cid, $container);
    }
};

function printCopyright() {
    console.log('%cTimellow主题 By imsun v1.0.12 %chttps://imsun.de', 'color: white;  background-color: #99cc99; padding: 10px;', 'color: white; background-color: #ff6666; padding: 10px;');
}

/**
 * 回到顶部功能
 */
function initBackToTop() {
    const $backToTop = $('#backToTop');
    const showThreshold = 320;

    $(window).on('scroll', function() {
        const scrollTop = $(window).scrollTop();

        if (scrollTop > showThreshold) {
            $backToTop.addClass('show');
        } else {
            $backToTop.removeClass('show');
        }
    });

    $backToTop.on('click', function() {
        $('html, body').animate({
            scrollTop: 0
        }, 600, 'linear', function() {
            $backToTop.removeClass('show');
        });
    });
}

/**
 * 站内无刷新页面切换 (PJAX)，确保切换页面不停止音乐播放
 */
function initPjaxNavigation() {
    if (
        !window.history ||
        typeof window.history.pushState !== 'function' ||
        typeof window.DOMParser === 'undefined' ||
        (window.TIMELLOW_CONFIG && window.TIMELLOW_CONFIG.isCustomizePreview)
    ) {
        return;
    }

    if (window.TimellowPjax) {
        return;
    }

    const EXCLUDED_EXT_RE = /\.(?:mp3|mp4|m4a|wav|ogg|flac|webm|zip|rar|7z|tar|gz|pdf|doc|docx|xls|xlsx|ppt|pptx|png|jpe?g|gif|webp|avif|svg|ico|xml|json|txt)$/i;
    let activeController = null;
    let currentPageKey = window.location.pathname + window.location.search;
    let progressBarEl = null;
    let progressHideTimer = null;

    function ensureProgressBar() {
        if (progressBarEl && progressBarEl.isConnected) {
            return progressBarEl;
        }

        progressBarEl = document.createElement('div');
        progressBarEl.className = 'timellow-pjax-progress';
        document.body.appendChild(progressBarEl);
        return progressBarEl;
    }

    function startProgress() {
        const bar = ensureProgressBar();
        if (progressHideTimer) {
            window.clearTimeout(progressHideTimer);
            progressHideTimer = null;
        }
        bar.classList.remove('is-done');
        bar.classList.add('is-active');
    }

    function finishProgress() {
        const bar = ensureProgressBar();
        bar.classList.add('is-done');
        progressHideTimer = window.setTimeout(() => {
            bar.classList.remove('is-active', 'is-done');
        }, 240);
    }

    function shouldHandleUrl(rawUrl) {
        let parsed;
        try {
            parsed = new URL(rawUrl, window.location.href);
        } catch (e) {
            return false;
        }

        if (parsed.origin !== window.location.origin) {
            return false;
        }

        if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
            return false;
        }

        const path = parsed.pathname || '/';

        if (
            path.indexOf('/wp-admin') === 0 ||
            path.indexOf('/wp-login.php') !== -1 ||
            path.indexOf('/wp-cron.php') !== -1 ||
            path.indexOf('/xmlrpc.php') !== -1 ||
            path.indexOf('/wp-json') === 0 ||
            path === '/feed' ||
            path.endsWith('/feed/') ||
            EXCLUDED_EXT_RE.test(path)
        ) {
            return false;
        }

        const params = parsed.searchParams;
        if (
            params.has('action') && params.get('action') === 'logout' ||
            params.has('login_error') ||
            params.has('rest_route') ||
            params.has('feed') ||
            params.has('customize_changeset_uuid') ||
            params.get('preview') === 'true'
        ) {
            return false;
        }

        return true;
    }

    function closeTransientOverlays() {
        try {
            if (window.Fancybox && typeof window.Fancybox.close === 'function') {
                window.Fancybox.close();
            }
        } catch (e) {}

        const modalConfigs = [
            ['.setting-modal', 'settingModalShow'],
            ['.links-modal', 'linksModalShow'],
            ['.login-modal', 'loginModalShow']
        ];

        modalConfigs.forEach(([selector, prop]) => {
            const modalEl = document.querySelector(selector);
            if (!modalEl) {
                return;
            }

            if (window.Alpine && typeof window.Alpine.$data === 'function') {
                const state = window.Alpine.$data(modalEl);
                if (state && state[prop]) {
                    state[prop] = false;
                }
            } else if (modalEl._x_dataStack && modalEl._x_dataStack[0]) {
                modalEl._x_dataStack[0][prop] = false;
            }
        });

        if (window.TimellowGlobalMusic && typeof window.TimellowGlobalMusic.closeModal === 'function') {
            window.TimellowGlobalMusic.closeModal();
        }
    }

    function saveCurrentScrollInHistory() {
        try {
            const nextState = Object.assign({}, window.history.state || {}, {
                timellowPjax: true,
                scrollY: window.scrollY || window.pageYOffset || 0
            });
            window.history.replaceState(nextState, '', window.location.href);
        } catch (e) {}
    }

    async function navigate(targetUrl, options = {}) {
        if (!shouldHandleUrl(targetUrl)) {
            window.location.href = targetUrl;
            return;
        }

        const parsedTarget = new URL(targetUrl, window.location.href);

        if (activeController) {
            activeController.abort();
        }

        const controller = new AbortController();
        activeController = controller;

        if (!options.isPopState) {
            saveCurrentScrollInHistory();
        }

        closeTransientOverlays();
        startProgress();

        try {
            const response = await fetch(parsedTarget.href, {
                method: 'GET',
                credentials: 'same-origin',
                headers: {
                    'X-Timellow-PJAX': '1'
                },
                signal: controller.signal
            });

            const contentType = String(response.headers.get('content-type') || '');
            const finalUrl = response.url || parsedTarget.href;

            if (!contentType.includes('text/html') || !shouldHandleUrl(finalUrl)) {
                window.location.href = finalUrl;
                return;
            }

            const html = await response.text();
            if (controller.signal.aborted) {
                return;
            }

            const doc = new DOMParser().parseFromString(html, 'text/html');
            const newContent = doc.querySelector('section.content-container');
            const currentContent = document.querySelector('section.content-container');

            if (!newContent || !currentContent) {
                window.location.href = finalUrl;
                return;
            }

            destroyInfiniteScroll();

            if (window.IcefoxMusicManager && typeof window.IcefoxMusicManager.cleanupForSwap === 'function') {
                window.IcefoxMusicManager.cleanupForSwap();
            }

            if (window.Alpine && typeof window.Alpine.destroyTree === 'function') {
                try {
                    window.Alpine.destroyTree(currentContent);
                } catch (e) {}
            }

            if (doc.title) {
                document.title = doc.title;
            }

            if (doc.body && document.body) {
                const preserveDialogClass = document.body.classList.contains('timellow-dialog-open');
                document.body.className = doc.body.className;
                if (preserveDialogClass) {
                    document.body.classList.add('timellow-dialog-open');
                }
            }

            const newSearchInput = doc.querySelector('#s');
            const currentSearchInput = document.querySelector('#s');
            if (currentSearchInput && newSearchInput) {
                currentSearchInput.value = newSearchInput.value || '';
            }

            currentContent.innerHTML = newContent.innerHTML;

            const finalParsed = new URL(finalUrl, window.location.origin);
            const finalHash = parsedTarget.hash && !finalParsed.hash ? parsedTarget.hash : finalParsed.hash;
            const historyUrl = finalParsed.pathname + finalParsed.search + finalHash;

            if (!options.isPopState) {
                const stateObj = { timellowPjax: true, scrollY: 0 };
                if (options.replace) {
                    window.history.replaceState(stateObj, '', historyUrl);
                } else {
                    window.history.pushState(stateObj, '', historyUrl);
                }
            }

            currentPageKey = window.location.pathname + window.location.search;

            if (window.Alpine && typeof window.Alpine.initTree === 'function') {
                window.Alpine.initTree(currentContent);
            }

            refreshPageLikes();
            initInfiniteScroll();

            if (window.IcefoxMusicManager && typeof window.IcefoxMusicManager.init === 'function') {
                window.IcefoxMusicManager.init();
            }

            bindFancybox();

            if (options.isPopState && typeof options.restoreScrollY === 'number') {
                window.scrollTo(0, options.restoreScrollY);
            } else if (finalHash && finalHash.length > 1) {
                const hashId = decodeURIComponent(finalHash.slice(1));
                const anchorEl = document.getElementById(hashId);
                if (anchorEl) {
                    anchorEl.scrollIntoView();
                } else {
                    window.scrollTo(0, 0);
                }
            } else {
                window.scrollTo(0, 0);
            }

            $(window).trigger('scroll');
        } catch (error) {
            if (error && error.name === 'AbortError') {
                return;
            }
            window.location.href = parsedTarget.href;
        } finally {
            if (activeController === controller) {
                activeController = null;
                finishProgress();
            }
        }
    }

    document.addEventListener('click', function(event) {
        if (
            event.defaultPrevented ||
            event.button !== 0 ||
            event.metaKey ||
            event.ctrlKey ||
            event.shiftKey ||
            event.altKey
        ) {
            return;
        }

        const anchor = event.target && event.target.closest ? event.target.closest('a[href]') : null;
        if (!anchor) {
            return;
        }

        if (
            anchor.hasAttribute('download') ||
            anchor.hasAttribute('data-no-pjax') ||
            anchor.hasAttribute('data-fancybox')
        ) {
            return;
        }

        const targetAttr = anchor.getAttribute('target');
        if (targetAttr && targetAttr.toLowerCase() !== '_self') {
            return;
        }

        const rawHref = (anchor.getAttribute('href') || '').trim();
        if (
            !rawHref ||
            rawHref.startsWith('#') ||
            rawHref.toLowerCase().startsWith('javascript:') ||
            rawHref.toLowerCase().startsWith('mailto:') ||
            rawHref.toLowerCase().startsWith('tel:')
        ) {
            return;
        }

        let targetUrl;
        try {
            targetUrl = new URL(anchor.href, window.location.href);
        } catch (e) {
            return;
        }

        if (
            targetUrl.origin === window.location.origin &&
            targetUrl.pathname === window.location.pathname &&
            targetUrl.search === window.location.search &&
            targetUrl.hash !== ''
        ) {
            return;
        }

        if (!shouldHandleUrl(targetUrl.href)) {
            return;
        }

        event.preventDefault();
        navigate(targetUrl.href);
    });

    document.addEventListener('submit', function(event) {
        if (event.defaultPrevented) {
            return;
        }

        const form = event.target;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }

        const method = String(form.getAttribute('method') || 'get').toLowerCase();
        const isSearchForm = form.id === 'search' || form.getAttribute('role') === 'search';

        if (!isSearchForm || method !== 'get') {
            return;
        }

        const actionUrl = new URL(form.getAttribute('action') || (window.TIMELLOW_CONFIG && window.TIMELLOW_CONFIG.homeUrl) || '/', window.location.href);
        const formData = new FormData(form);
        formData.forEach((value, key) => {
            if (typeof value === 'string') {
                actionUrl.searchParams.set(key, value);
            }
        });

        if (!shouldHandleUrl(actionUrl.href)) {
            return;
        }

        event.preventDefault();
        navigate(actionUrl.href);
    });

    window.addEventListener('popstate', function(event) {
        const nextKey = window.location.pathname + window.location.search;
        if (nextKey === currentPageKey) {
            return;
        }

        const restoreScrollY = event.state && typeof event.state.scrollY === 'number'
            ? event.state.scrollY
            : 0;

        navigate(window.location.href, {
            isPopState: true,
            restoreScrollY: restoreScrollY
        });
    });

    saveCurrentScrollInHistory();

    window.TimellowPjax = {
        navigate: navigate,
        shouldHandleUrl: shouldHandleUrl
    };
}
