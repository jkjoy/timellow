<?php
if (!defined('ABSPATH')) {
    exit;
}
?>
<script>
function timellowGlobalMusicPlayer() {
    const STORAGE_KEY = 'timellow_global_music_state';

    return {
        musicModalShow: false,
        loading: false,
        loaded: false,
        buffering: false,
        isPlaying: false,
        errorMessage: '',
        noticeMessage: '',
        noticeTimer: null,
        tracks: [],
        currentIndex: 0,
        currentTime: 0,
        duration: 0,
        isSeeking: false,
        seekPercent: 0,
        volume: 0.85,
        muted: false,
        playMode: 'list',
        playHistory: [],
        consecutiveErrors: 0,
        pendingResumeTime: 0,
        pendingAutoplayHandler: null,
        sourceLabel: '音乐',
        customizeUrl: '',

        get musicConfig() {
            return (window.TIMELLOW_CONFIG && window.TIMELLOW_CONFIG.music) || {};
        },

        get defaultCover() {
            return (window.TIMELLOW_CONFIG && window.TIMELLOW_CONFIG.defaultMusicCover) || '';
        },

        get currentTrack() {
            if (!Array.isArray(this.tracks) || this.tracks.length === 0) {
                return null;
            }

            return this.tracks[this.currentIndex] || this.tracks[0] || null;
        },

        get progressPercent() {
            if (this.isSeeking) {
                return this.seekPercent;
            }

            if (!this.duration || this.duration <= 0) {
                return 0;
            }

            return Math.max(0, Math.min(100, (this.currentTime / this.duration) * 100));
        },

        get currentTimeText() {
            if (this.isSeeking && this.duration > 0) {
                return this.formatTime((this.seekPercent / 100) * this.duration);
            }

            return this.formatTime(this.currentTime);
        },

        get durationText() {
            return this.formatTime(this.duration);
        },

        get playModeLabel() {
            switch (this.playMode) {
                case 'random':
                    return '随机播放';
                case 'single':
                    return '单曲循环';
                default:
                    return '列表循环';
            }
        },

        init() {
            const cfg = this.musicConfig;
            this.sourceLabel = cfg.sourceLabel || '音乐';
            this.customizeUrl = cfg.customizeUrl || '';
            this.playMode = ['list', 'random', 'single'].includes(cfg.order) ? cfg.order : 'list';

            const saved = this.readSessionState();
            if (saved) {
                if (['list', 'random', 'single'].includes(saved.playMode)) {
                    this.playMode = saved.playMode;
                }
                if (typeof saved.volume === 'number' && !isNaN(saved.volume)) {
                    this.volume = Math.max(0, Math.min(1, saved.volume));
                }
                if (typeof saved.muted === 'boolean') {
                    this.muted = saved.muted;
                }
            }

            this.$nextTick(() => {
                this.bindAudioEvents();
                this.applyAudioVolume();
                this.syncTopButtonState();

                const recentlyActive = saved &&
                    saved.configHash === cfg.configHash &&
                    (saved.wasPlaying || saved.trackId);

                if (cfg.configured && (cfg.autoplay || recentlyActive)) {
                    const shouldAutoStart = !!(
                        (saved && saved.configHash === cfg.configHash && saved.wasPlaying && (Date.now() - (saved.updatedAt || 0) < 60000)) ||
                        (!saved && cfg.autoplay)
                    );
                    this.loadPlaylist({
                        restoreState: saved && saved.configHash === cfg.configHash ? saved : null,
                        autoPlay: shouldAutoStart
                    });
                }
            });

            window.addEventListener('pagehide', () => {
                this.saveSessionState();
            });

            window.TimellowGlobalMusic = {
                openModal: () => this.openModal(),
                closeModal: () => this.closeModal(),
                pause: () => this.pause(false),
                isPlaying: () => this.isPlaying,
                syncTopButtonState: () => this.syncTopButtonState()
            };
        },

        bindAudioEvents() {
            const audio = this.$refs.audioElement;
            if (!audio) {
                return;
            }

            audio.addEventListener('play', () => {
                this.isPlaying = true;
                this.clearPendingAutoplayGesture();
                if (window.IcefoxMusicManager && typeof window.IcefoxMusicManager.pauseAll === 'function') {
                    window.IcefoxMusicManager.pauseAll();
                }
                this.syncTopButtonState();
                this.updateMediaSessionState();
                this.saveSessionState();
            });

            audio.addEventListener('playing', () => {
                this.buffering = false;
                this.isPlaying = true;
                this.consecutiveErrors = 0;
                this.syncTopButtonState();
            });

            audio.addEventListener('waiting', () => {
                if (this.isPlaying) {
                    this.buffering = true;
                }
            });

            audio.addEventListener('pause', () => {
                this.buffering = false;
                this.isPlaying = false;
                this.syncTopButtonState();
                this.updateMediaSessionState();
                this.saveSessionState();
            });

            audio.addEventListener('loadedmetadata', () => {
                this.duration = isFinite(audio.duration) ? audio.duration : 0;

                if (this.pendingResumeTime > 0 && this.duration > 0) {
                    const targetTime = Math.min(this.pendingResumeTime, Math.max(0, this.duration - 1));
                    this.pendingResumeTime = 0;
                    try {
                        audio.currentTime = targetTime;
                        this.currentTime = targetTime;
                    } catch (e) {}
                }

                this.updateMediaSessionMetadata();
            });

            audio.addEventListener('durationchange', () => {
                this.duration = isFinite(audio.duration) ? audio.duration : 0;
            });

            audio.addEventListener('timeupdate', () => {
                if (!this.isSeeking) {
                    this.currentTime = audio.currentTime || 0;
                }
                if (audio.currentTime > 0.5) {
                    this.consecutiveErrors = 0;
                }
            });

            audio.addEventListener('ended', () => {
                this.nextTrack(true);
            });

            audio.addEventListener('error', () => {
                this.buffering = false;
                if (!this.currentTrack || this.tracks.length === 0) {
                    return;
                }

                this.consecutiveErrors += 1;
                const failedTitle = this.currentTrack.title || '当前曲目';

                if (this.tracks.length > 1 && this.consecutiveErrors < this.tracks.length) {
                    this.showInlineNotice(`「${failedTitle}」暂时无法播放，已自动切换下一首`);
                    window.setTimeout(() => {
                        this.nextTrack(false, true);
                    }, 500);
                } else {
                    this.isPlaying = false;
                    this.syncTopButtonState();
                    this.showInlineNotice('当前歌单曲目受版权限制或地址失效，无法播放');
                }
            });
        },

        readSessionState() {
            try {
                const raw = sessionStorage.getItem(STORAGE_KEY);
                return raw ? JSON.parse(raw) : null;
            } catch (e) {
                return null;
            }
        },

        saveSessionState() {
            try {
                const track = this.currentTrack;
                const payload = {
                    configHash: this.musicConfig.configHash || '',
                    trackId: track ? track.id : '',
                    index: this.currentIndex,
                    currentTime: this.currentTime || 0,
                    wasPlaying: this.isPlaying,
                    playMode: this.playMode,
                    volume: this.volume,
                    muted: this.muted,
                    updatedAt: Date.now()
                };
                sessionStorage.setItem(STORAGE_KEY, JSON.stringify(payload));
            } catch (e) {}
        },

        showInlineNotice(message) {
            this.noticeMessage = message;
            if (this.noticeTimer) {
                window.clearTimeout(this.noticeTimer);
            }
            this.noticeTimer = window.setTimeout(() => {
                this.noticeMessage = '';
            }, 4200);
        },

        syncTopButtonState() {
            const buttons = document.querySelectorAll('.tc-music');
            const track = this.currentTrack;
            const tooltip = this.isPlaying && track
                ? `正在播放：${track.title}${track.artist ? ' - ' + track.artist : ''}`
                : '音乐播放器';

            buttons.forEach((btn) => {
                btn.classList.toggle('is-playing', this.isPlaying);
                btn.setAttribute('title', tooltip);
                btn.setAttribute('aria-label', tooltip);
            });
        },

        openModal() {
            this.musicModalShow = true;

            if (!this.loaded && !this.loading) {
                const saved = this.readSessionState();
                this.loadPlaylist({
                    restoreState: saved && saved.configHash === this.musicConfig.configHash ? saved : null,
                    autoPlay: false
                });
            } else {
                this.$nextTick(() => {
                    this.scrollActiveTrackIntoView();
                });
            }
        },

        closeModal() {
            this.musicModalShow = false;
        },

        buildPlaylistUrl() {
            let url = `${window.TIMELLOW_CONFIG.actionUrl}?do=getMusicPlaylist`;

            try {
                const params = new URLSearchParams(window.location.search);
                const changeset = params.get('customize_changeset_uuid');
                if (changeset) {
                    url += `&customize_changeset_uuid=${encodeURIComponent(changeset)}`;
                }
            } catch (e) {}

            return url;
        },

        async loadPlaylist(options = {}) {
            if (this.loading) {
                return;
            }

            this.loading = true;
            this.errorMessage = '';

            try {
                const response = await fetch(this.buildPlaylistUrl(), {
                    method: 'GET',
                    credentials: 'same-origin'
                });
                const result = await response.json();

                this.loaded = true;
                if (result.sourceLabel) {
                    this.sourceLabel = result.sourceLabel;
                }

                if (!result.success) {
                    this.tracks = [];
                    this.errorMessage = result.message || '歌单加载失败，请稍后重试';
                    return;
                }

                this.tracks = Array.isArray(result.tracks) ? result.tracks : [];

                if (this.tracks.length === 0) {
                    return;
                }

                let targetIndex = 0;
                const restore = options.restoreState || null;

                if (restore) {
                    if (restore.trackId) {
                        const found = this.tracks.findIndex((item) => item.id === restore.trackId);
                        if (found >= 0) {
                            targetIndex = found;
                        }
                    } else if (typeof restore.index === 'number' && restore.index >= 0 && restore.index < this.tracks.length) {
                        targetIndex = restore.index;
                    }

                    if (typeof restore.currentTime === 'number' && restore.currentTime > 0) {
                        this.pendingResumeTime = restore.currentTime;
                    }
                } else if (this.playMode === 'random' && this.tracks.length > 1) {
                    targetIndex = Math.floor(Math.random() * this.tracks.length);
                }

                this.selectTrack(targetIndex, false);

                if (options.autoPlay) {
                    this.tryAutoPlay();
                }

                if (this.musicModalShow) {
                    this.$nextTick(() => {
                        this.scrollActiveTrackIntoView();
                    });
                }
            } catch (error) {
                this.errorMessage = '网络异常，无法加载音乐列表';
            } finally {
                this.loading = false;
            }
        },

        retryLoad() {
            this.loaded = false;
            this.loadPlaylist({ autoPlay: false });
        },

        selectTrack(index, autoStart = true) {
            if (!Array.isArray(this.tracks) || this.tracks.length === 0) {
                return;
            }

            const safeIndex = Math.max(0, Math.min(this.tracks.length - 1, index));
            this.currentIndex = safeIndex;
            this.currentTime = 0;
            this.duration = 0;

            const audio = this.$refs.audioElement;
            const track = this.tracks[safeIndex];

            if (!audio || !track) {
                return;
            }

            audio.src = track.url;
            audio.load();
            this.applyAudioVolume();
            this.updateMediaSessionMetadata();
            this.syncTopButtonState();
            this.saveSessionState();

            if (autoStart) {
                this.play();
            }

            if (this.musicModalShow) {
                this.$nextTick(() => {
                    this.scrollActiveTrackIntoView();
                });
            }
        },

        playTrackFromList(index) {
            if (index === this.currentIndex && this.$refs.audioElement && this.$refs.audioElement.src) {
                this.togglePlay();
                return;
            }

            this.consecutiveErrors = 0;
            this.playHistory.push(this.currentIndex);
            if (this.playHistory.length > 50) {
                this.playHistory.shift();
            }
            this.selectTrack(index, true);
        },

        tryAutoPlay() {
            const audio = this.$refs.audioElement;
            if (!audio || !this.currentTrack) {
                return;
            }

            const playPromise = audio.play();
            if (playPromise && typeof playPromise.catch === 'function') {
                playPromise.catch((err) => {
                    if (err && err.name === 'NotAllowedError') {
                        this.registerAutoplayFallbackGesture();
                    }
                });
            }
        },

        registerAutoplayFallbackGesture() {
            if (this.pendingAutoplayHandler) {
                return;
            }

            const handler = (event) => {
                if (event && event.target && event.target.closest && event.target.closest('[data-music-player]')) {
                    this.clearPendingAutoplayGesture();
                    return;
                }
                this.clearPendingAutoplayGesture();
                if (!this.isPlaying && this.currentTrack) {
                    this.play();
                }
            };

            this.pendingAutoplayHandler = handler;
            document.addEventListener('pointerdown', handler, { once: true });
            document.addEventListener('keydown', handler, { once: true });
        },

        clearPendingAutoplayGesture() {
            if (!this.pendingAutoplayHandler) {
                return;
            }

            document.removeEventListener('pointerdown', this.pendingAutoplayHandler);
            document.removeEventListener('keydown', this.pendingAutoplayHandler);
            this.pendingAutoplayHandler = null;
        },

        play() {
            const audio = this.$refs.audioElement;
            if (!audio || !this.currentTrack) {
                return;
            }

            if (!audio.src) {
                this.selectTrack(this.currentIndex, false);
            }

            if (window.IcefoxMusicManager && typeof window.IcefoxMusicManager.pauseAll === 'function') {
                window.IcefoxMusicManager.pauseAll();
            }

            this.buffering = true;
            const promise = audio.play();
            if (promise && typeof promise.catch === 'function') {
                promise.catch(() => {
                    this.buffering = false;
                    this.isPlaying = false;
                    this.syncTopButtonState();
                });
            }
        },

        pause(clearAutoplay = true) {
            if (clearAutoplay) {
                this.clearPendingAutoplayGesture();
            }

            const audio = this.$refs.audioElement;
            if (audio && !audio.paused) {
                audio.pause();
            }
        },

        togglePlay() {
            if (!this.currentTrack) {
                return;
            }

            if (!this.isPlaying) {
                this.consecutiveErrors = 0;
                this.play();
            } else {
                this.pause(true);
            }
        },

        prevTrack() {
            if (this.tracks.length === 0) {
                return;
            }

            this.consecutiveErrors = 0;

            if (this.tracks.length === 1) {
                this.restartCurrentTrack();
                return;
            }

            if (this.playMode === 'random' && this.playHistory.length > 0) {
                const prevIndex = this.playHistory.pop();
                if (typeof prevIndex === 'number' && prevIndex >= 0 && prevIndex < this.tracks.length) {
                    this.selectTrack(prevIndex, true);
                    return;
                }
            }

            const nextIndex = (this.currentIndex - 1 + this.tracks.length) % this.tracks.length;
            this.selectTrack(nextIndex, true);
        },

        nextTrack(isAutoEnded = false, isErrorSkip = false) {
            if (this.tracks.length === 0) {
                return;
            }

            if (!isErrorSkip) {
                this.consecutiveErrors = 0;
            }

            if (isAutoEnded && this.playMode === 'single') {
                this.restartCurrentTrack();
                return;
            }

            if (this.tracks.length === 1) {
                this.restartCurrentTrack();
                return;
            }

            this.playHistory.push(this.currentIndex);
            if (this.playHistory.length > 50) {
                this.playHistory.shift();
            }

            let nextIndex = (this.currentIndex + 1) % this.tracks.length;

            if (this.playMode === 'random' && !isErrorSkip) {
                let candidate = this.currentIndex;
                for (let attempt = 0; attempt < 6; attempt += 1) {
                    candidate = Math.floor(Math.random() * this.tracks.length);
                    if (candidate !== this.currentIndex) {
                        break;
                    }
                }
                nextIndex = candidate;
            }

            this.selectTrack(nextIndex, true);
        },

        restartCurrentTrack() {
            const audio = this.$refs.audioElement;
            if (!audio) {
                return;
            }

            try {
                audio.currentTime = 0;
            } catch (e) {}
            this.currentTime = 0;
            this.play();
        },

        cyclePlayMode() {
            const order = ['list', 'random', 'single'];
            const idx = order.indexOf(this.playMode);
            this.playMode = order[(idx + 1) % order.length];
            this.saveSessionState();
        },

        toggleMute() {
            this.muted = !this.muted;
            this.applyAudioVolume();
            this.saveSessionState();
        },

        setVolume(event) {
            const nextVal = parseFloat(event.target.value);
            if (isNaN(nextVal)) {
                return;
            }

            this.volume = Math.max(0, Math.min(1, nextVal));
            if (this.volume > 0 && this.muted) {
                this.muted = false;
            }
            this.applyAudioVolume();
            this.saveSessionState();
        },

        applyAudioVolume() {
            const audio = this.$refs.audioElement;
            if (!audio) {
                return;
            }

            audio.volume = this.volume;
            audio.muted = this.muted;
        },

        computePercentFromPointer(event) {
            const bar = this.$refs.progressBar;
            if (!bar) {
                return 0;
            }

            const rect = bar.getBoundingClientRect();
            if (!rect.width) {
                return 0;
            }

            const clientX = typeof event.clientX === 'number'
                ? event.clientX
                : (event.touches && event.touches[0] ? event.touches[0].clientX : rect.left);

            return Math.max(0, Math.min(100, ((clientX - rect.left) / rect.width) * 100));
        },

        startSeek(event) {
            if (!this.duration || this.duration <= 0) {
                return;
            }

            this.isSeeking = true;
            this.seekPercent = this.computePercentFromPointer(event);

            const onMove = (moveEvent) => {
                if (!this.isSeeking) {
                    return;
                }
                this.seekPercent = this.computePercentFromPointer(moveEvent);
            };

            const onEnd = () => {
                window.removeEventListener('pointermove', onMove);
                window.removeEventListener('pointerup', onEnd);
                window.removeEventListener('pointercancel', onEnd);

                if (!this.isSeeking) {
                    return;
                }

                const audio = this.$refs.audioElement;
                if (audio && this.duration > 0) {
                    const targetTime = (this.seekPercent / 100) * this.duration;
                    try {
                        audio.currentTime = targetTime;
                        this.currentTime = targetTime;
                    } catch (e) {}
                }

                this.isSeeking = false;
                this.saveSessionState();
            };

            window.addEventListener('pointermove', onMove);
            window.addEventListener('pointerup', onEnd);
            window.addEventListener('pointercancel', onEnd);
        },

        scrollActiveTrackIntoView() {
            const list = this.$refs.playlistContainer;
            if (!list) {
                return;
            }

            const activeEl = list.querySelector('.music-playlist-item.is-active');
            if (activeEl && typeof activeEl.scrollIntoView === 'function') {
                activeEl.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
            }
        },

        handleCoverError(event) {
            if (event && event.target && this.defaultCover && event.target.src !== this.defaultCover) {
                event.target.src = this.defaultCover;
            }
        },

        formatTime(seconds) {
            if (!seconds || isNaN(seconds) || !isFinite(seconds) || seconds < 0) {
                return '00:00';
            }

            const mins = Math.floor(seconds / 60);
            const secs = Math.floor(seconds % 60);
            return `${String(mins).padStart(2, '0')}:${String(secs).padStart(2, '0')}`;
        },

        updateMediaSessionMetadata() {
            if (!('mediaSession' in navigator) || typeof window.MediaMetadata === 'undefined') {
                return;
            }

            const track = this.currentTrack;
            if (!track) {
                return;
            }

            try {
                navigator.mediaSession.metadata = new MediaMetadata({
                    title: track.title || '未知曲目',
                    artist: track.artist || '',
                    artwork: track.cover ? [{ src: track.cover }] : []
                });

                navigator.mediaSession.setActionHandler('play', () => this.play());
                navigator.mediaSession.setActionHandler('pause', () => this.pause(true));
                navigator.mediaSession.setActionHandler('previoustrack', () => this.prevTrack());
                navigator.mediaSession.setActionHandler('nexttrack', () => this.nextTrack(false));
                navigator.mediaSession.setActionHandler('seekto', (details) => {
                    const audio = this.$refs.audioElement;
                    if (audio && details && typeof details.seekTime === 'number') {
                        audio.currentTime = details.seekTime;
                        this.currentTime = details.seekTime;
                    }
                });
            } catch (e) {}
        },

        updateMediaSessionState() {
            if (!('mediaSession' in navigator)) {
                return;
            }

            try {
                navigator.mediaSession.playbackState = this.isPlaying ? 'playing' : 'paused';
            } catch (e) {}
        }
    };
}
</script>

<div class="timellow-global-music"
     x-data="timellowGlobalMusicPlayer()"
     @music-modal-open.window="openModal()"
     @keydown.escape.window="if (musicModalShow) closeModal()">

    <audio x-ref="audioElement" preload="metadata"></audio>

    <div class="music-modal"
         x-cloak
         x-show="musicModalShow"
         x-transition.opacity.duration.250ms
         @click.self="closeModal()">
        <div class="music-container" x-transition.scale.duration.250ms role="dialog" aria-modal="true" aria-label="音乐播放器">
            <div class="music-modal-header">
                <div class="music-modal-title">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" width="20" height="20">
                        <path fill-rule="evenodd" d="M19.952 1.651a.75.75 0 0 1 .298.599V16.303a3 3 0 0 1-2.176 2.884l-1.32.377a2.553 2.553 0 1 1-1.403-4.909l2.311-.66a1.5 1.5 0 0 0 1.088-1.442V6.994l-9 2.572v9.737a3 3 0 0 1-2.176 2.884l-1.32.377a2.553 2.553 0 1 1-1.402-4.909l2.31-.66a1.5 1.5 0 0 0 1.088-1.442V5.25a.75.75 0 0 1 .544-.721l10.5-3a.75.75 0 0 1 .658.122Z" clip-rule="evenodd"/>
                    </svg>
                    <span>音乐播放器</span>
                    <span class="music-source-badge" x-show="sourceLabel" x-text="sourceLabel"></span>
                </div>
                <button type="button" class="music-modal-close" @click="closeModal()" aria-label="关闭">×</button>
            </div>

            <!-- 加载中 -->
            <div class="music-state-box" x-show="loading">
                <svg class="links-spinner" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" width="36" height="36">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                </svg>
                <p>正在加载音乐列表...</p>
            </div>

            <!-- 加载错误 -->
            <div class="music-state-box music-state-error" x-show="!loading && errorMessage">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" width="32" height="32" stroke-width="1.5" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 3.75h.008v.008H12v-.008Z" />
                </svg>
                <p x-text="errorMessage"></p>
                <div class="music-state-actions">
                    <button type="button" class="music-action-link" @click="retryLoad()">重新加载</button>
                    <template x-if="customizeUrl">
                        <a class="music-action-link is-outline" :href="customizeUrl" data-no-pjax>前往主题设置</a>
                    </template>
                </div>
            </div>

            <!-- 空状态 -->
            <div class="music-state-box" x-show="!loading && !errorMessage && tracks.length === 0">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" width="40" height="40" stroke-width="1.5" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m9 9 10.5-3m0 6.553v3.75a2.25 2.25 0 0 1-1.632 2.163l-1.32.377a1.803 1.803 0 1 1-.99-3.467l2.31-.66a2.25 2.25 0 0 0 1.632-2.163Zm0 0V2.25L9 5.25v10.303m0 0v3.75a2.25 2.25 0 0 1-1.632 2.163l-1.32.377a1.803 1.803 0 0 1-.99-3.467l2.31-.66A2.25 2.25 0 0 0 9 15.553Z" />
                </svg>
                <p x-text="customizeUrl ? '暂未配置音乐，可在主题设置中填写网易云歌单或添加本地音乐' : '暂无可播放的音乐曲目'"></p>
                <template x-if="customizeUrl">
                    <div class="music-state-actions">
                        <a class="music-action-link" :href="customizeUrl" data-no-pjax>前往主题设置配置</a>
                    </div>
                </template>
            </div>

            <!-- 播放器主体 -->
            <div class="music-player-body" x-show="!loading && !errorMessage && tracks.length > 0">
                <div class="music-inline-notice" x-show="noticeMessage" x-transition.opacity x-text="noticeMessage"></div>

                <div class="music-hero-card">
                    <div class="music-disc-wrap" :class="{ 'is-playing': isPlaying }">
                        <div class="music-disc">
                            <img :src="(currentTrack && currentTrack.cover) ? currentTrack.cover : defaultCover"
                                 :alt="(currentTrack && currentTrack.title) ? currentTrack.title : '封面'"
                                 referrerpolicy="no-referrer"
                                 @error="handleCoverError($event)">
                        </div>
                    </div>

                    <div class="music-meta">
                        <div class="music-track-title" x-text="currentTrack ? currentTrack.title : '未选择曲目'"></div>
                        <div class="music-track-artist" x-text="currentTrack ? currentTrack.artist : ''"></div>
                    </div>
                </div>

                <!-- 进度条 -->
                <div class="music-progress-section">
                    <div class="music-seek-bar" x-ref="progressBar" @pointerdown.prevent="startSeek($event)">
                        <div class="music-seek-track">
                            <div class="music-seek-fill" :style="`width: ${progressPercent}%`"></div>
                        </div>
                        <div class="music-seek-thumb" :style="`left: ${progressPercent}%`"></div>
                    </div>
                    <div class="music-time-row">
                        <span x-text="currentTimeText">00:00</span>
                        <span x-text="durationText">00:00</span>
                    </div>
                </div>

                <!-- 控制按钮栏 -->
                <div class="music-transport">
                    <button type="button"
                            class="music-ctrl-btn music-mode-btn"
                            :title="playModeLabel"
                            :aria-label="playModeLabel"
                            @click="cyclePlayMode()">
                        <!-- 列表循环 -->
                        <template x-if="playMode === 'list'">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" width="18" height="18" stroke-width="1.75" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 12c0-1.232-.046-2.453-.138-3.662a4.006 4.006 0 0 0-3.7-3.7 48.678 48.678 0 0 0-7.324 0 4.006 4.006 0 0 0-3.7 3.7c-.017.22-.032.441-.046.662M19.5 12l3-3m-3 3-3-3m-12 3c0 1.232.046 2.453.138 3.662a4.006 4.006 0 0 0 3.7 3.7 48.656 48.656 0 0 0 7.324 0 4.006 4.006 0 0 0 3.7-3.7c.017-.22.032-.441.046-.662M4.5 12l3 3m-3-3-3 3" />
                            </svg>
                        </template>
                        <!-- 随机播放 -->
                        <template x-if="playMode === 'random'">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" width="18" height="18" stroke-width="1.75" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M16 3h5v5M4 20L21 3M21 16v5h-5M15 15l6 6M4 4l5 5" />
                            </svg>
                        </template>
                        <!-- 单曲循环 -->
                        <template x-if="playMode === 'single'">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" width="18" height="18" stroke-width="1.75" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 12c0-1.232-.046-2.453-.138-3.662a4.006 4.006 0 0 0-3.7-3.7 48.678 48.678 0 0 0-7.324 0 4.006 4.006 0 0 0-3.7 3.7c-.017.22-.032.441-.046.662M19.5 12l3-3m-3 3-3-3m-12 3c0 1.232.046 2.453.138 3.662a4.006 4.006 0 0 0 3.7 3.7 48.656 48.656 0 0 0 7.324 0 4.006 4.006 0 0 0 3.7-3.7c.017-.22.032-.441.046-.662M4.5 12l3 3m-3-3-3 3" />
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 9.5v5m0-5-1.5 1" />
                            </svg>
                        </template>
                    </button>

                    <button type="button" class="music-ctrl-btn" title="上一首" aria-label="上一首" @click="prevTrack()">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" width="22" height="22">
                            <path d="M9.195 18.44c1.25.714 2.805-.189 2.805-1.629v-2.34l6.945 3.968c1.25.715 2.805-.188 2.805-1.628V8.69c0-1.44-1.555-2.343-2.805-1.628L12 11.029v-2.34c0-1.44-1.555-2.343-2.805-1.628l-7.108 4.061c-1.26.72-1.26 2.536 0 3.256l7.108 4.061Z" />
                            <path d="M3.75 6a.75.75 0 0 1 .75.75v10.5a.75.75 0 0 1-1.5 0V6.75A.75.75 0 0 1 3.75 6Z" />
                        </svg>
                    </button>

                    <button type="button"
                            class="music-play-main-btn"
                            :class="{ 'is-playing': isPlaying }"
                            :title="isPlaying ? '暂停' : '播放'"
                            :aria-label="isPlaying ? '暂停' : '播放'"
                            @click="togglePlay()">
                        <template x-if="buffering">
                            <svg class="links-spinner" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" width="22" height="22">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3"></circle>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                            </svg>
                        </template>
                        <template x-if="!buffering && !isPlaying">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" width="24" height="24" class="music-play-triangle">
                                <path fill-rule="evenodd" d="M4.5 5.653c0-1.427 1.529-2.33 2.779-1.643l11.54 6.347c1.295.712 1.295 2.573 0 3.286L7.28 19.99c-1.25.687-2.779-.217-2.779-1.643V5.653Z" clip-rule="evenodd" />
                            </svg>
                        </template>
                        <template x-if="!buffering && isPlaying">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" width="24" height="24">
                                <path fill-rule="evenodd" d="M6.75 5.25a.75.75 0 0 1 .75-.75H9a.75.75 0 0 1 .75.75v13.5a.75.75 0 0 1-.75.75H7.5a.75.75 0 0 1-.75-.75V5.25Zm7.5 0A.75.75 0 0 1 15 4.5h1.5a.75.75 0 0 1 .75.75v13.5a.75.75 0 0 1-.75.75H15a.75.75 0 0 1-.75-.75V5.25Z" clip-rule="evenodd" />
                            </svg>
                        </template>
                    </button>

                    <button type="button" class="music-ctrl-btn" title="下一首" aria-label="下一首" @click="nextTrack(false)">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" width="22" height="22">
                            <path d="M5.055 7.06C3.805 6.347 2.25 7.25 2.25 8.69v8.122c0 1.44 1.555 2.343 2.805 1.628L12 14.471v2.34c0 1.44 1.555 2.343 2.805 1.628l7.108-4.061c1.26-.72 1.26-2.536 0-3.256l-7.108-4.061C13.555 6.346 12 7.249 12 8.689v2.34L5.055 7.061Z" />
                            <path d="M20.25 6a.75.75 0 0 1 .75.75v10.5a.75.75 0 0 1-1.5 0V6.75a.75.75 0 0 1 .75-.75Z" />
                        </svg>
                    </button>

                    <div class="music-volume-group">
                        <button type="button"
                                class="music-ctrl-btn"
                                :title="muted || volume === 0 ? '取消静音' : '静音'"
                                :aria-label="muted || volume === 0 ? '取消静音' : '静音'"
                                @click="toggleMute()">
                            <template x-if="!muted && volume > 0">
                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" width="18" height="18" stroke-width="1.75" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M19.114 5.636a9 9 0 0 1 0 12.728M16.463 8.288a5.25 5.25 0 0 1 0 7.424M6.75 8.25l4.72-4.72a.75.75 0 0 1 1.28.53v15.88a.75.75 0 0 1-1.28.53l-4.72-4.72H4.51c-.88 0-1.704-.507-1.938-1.354A9.009 9.009 0 0 1 2.25 12c0-.83.112-1.633.322-2.396C2.806 8.756 3.63 8.25 4.51 8.25H6.75Z" />
                                </svg>
                            </template>
                            <template x-if="muted || volume === 0">
                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" width="18" height="18" stroke-width="1.75" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M17.25 9.75 19.5 12m0 0 2.25 2.25M19.5 12l2.25-2.25M19.5 12l-2.25 2.25m-10.5-6 4.72-4.72a.75.75 0 0 1 1.28.53v15.88a.75.75 0 0 1-1.28.53l-4.72-4.72H4.51c-.88 0-1.704-.507-1.938-1.354A9.009 9.009 0 0 1 2.25 12c0-.83.112-1.633.322-2.396C2.806 8.756 3.63 8.25 4.51 8.25H6.75Z" />
                                </svg>
                            </template>
                        </button>
                    </div>
                </div>

                <!-- 歌单列表 -->
                <div class="music-playlist-section">
                    <div class="music-playlist-header">
                        <span>播放列表</span>
                        <span class="music-playlist-count" x-text="`共 ${tracks.length} 首`"></span>
                    </div>
                    <div class="music-playlist-list" x-ref="playlistContainer">
                        <template x-for="(track, index) in tracks" :key="track.id || index">
                            <button type="button"
                                    class="music-playlist-item"
                                    :class="{ 'is-active': index === currentIndex, 'is-playing': index === currentIndex && isPlaying }"
                                    @click="playTrackFromList(index)">
                                <span class="music-playlist-index">
                                    <template x-if="index === currentIndex && isPlaying">
                                        <span class="music-eq-bars" aria-hidden="true">
                                            <span></span><span></span><span></span>
                                        </span>
                                    </template>
                                    <template x-if="!(index === currentIndex && isPlaying)">
                                        <span x-text="String(index + 1).padStart(2, '0')"></span>
                                    </template>
                                </span>
                                <span class="music-playlist-info">
                                    <span class="music-playlist-title">
                                        <span x-text="track.title"></span>
                                        <template x-if="track.vip">
                                            <span class="music-vip-tag">VIP</span>
                                        </template>
                                    </span>
                                    <span class="music-playlist-artist" x-text="track.artist"></span>
                                </span>
                            </button>
                        </template>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
