/**
 * My Kshethra Yathra - Web Push Notification Client Manager
 * Handles first-visit permission prompt, explicit user opt-in, SW subscription,
 * account linking, and Notification Center preferences.
 */
(function () {
    'use strict';

    const cfg = window.MK_PUSH_CONFIG || {};
    const baseUrl = (typeof BASE_URL !== 'undefined' ? BASE_URL : (cfg.baseUrl || '')).replace(/\/$/, '');
    const STORAGE_DECISION_KEY = 'mk_push_decision';
    const STORAGE_SYNCED_UID_KEY = 'mk_push_synced_uid';
    const DEFAULT_SOUND_URL = baseUrl + '/assets/audio/notification-bell.mp3';

    let cachedPublicKey = null;
    let swRegistration = null;
    let bellAudio = null;
    let latestHeaderNotifications = [];

    function escapeHtml(str) {
        return String(str || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    async function getCurrentSubscriptionEndpoint() {
        if (!('serviceWorker' in navigator)) return '';
        try {
            const reg = await navigator.serviceWorker.getRegistration(baseUrl ? (baseUrl + '/') : '/');
            if (!reg || !reg.pushManager) return '';
            const sub = await reg.pushManager.getSubscription();
            return sub ? (sub.endpoint || '') : '';
        } catch (e) {
            return '';
        }
    }

    function updateHeaderBadge(unreadCount) {
        const badge = document.getElementById('mkHeaderNotifBadge');
        if (!badge) return;
        const count = parseInt(unreadCount, 10) || 0;
        if (count > 0) {
            badge.textContent = count > 9 ? '9+' : String(count);
            badge.classList.remove('d-none');
        } else {
            badge.textContent = '0';
            badge.classList.add('d-none');
        }
    }

    function renderHeaderNotifications(notifications, unreadCount) {
        latestHeaderNotifications = Array.isArray(notifications) ? notifications : [];
        updateHeaderBadge(unreadCount);

        const listEl = document.getElementById('mkHeaderNotifList');
        const markAllBtn = document.getElementById('mkHeaderMarkAllReadBtn');
        if (!listEl) return;

        if (markAllBtn) {
            markAllBtn.classList.toggle('d-none', !(unreadCount > 0));
        }

        if (latestHeaderNotifications.length === 0) {
            listEl.innerHTML = `
                <div class="p-3 rounded-3 bg-light border text-center small text-muted">
                    <i class="bi bi-bell-slash d-block fs-4 mb-1 text-secondary"></i>
                    No new alerts right now. Temple trips, announcements, and booking updates for your account will appear here.
                </div>`;
            return;
        }

        listEl.innerHTML = latestHeaderNotifications.map((item) => {
            const isUnread = !item.is_read;
            const isBooking = item.source === 'booking';
            const cls = 'mk-notif-card' + (isUnread ? ' unread' : '') + (isBooking ? ' booking' : '');
            const badgeCls = isBooking
                ? 'bg-success-subtle text-success'
                : (item.badge_label === 'Personal' ? 'bg-warning text-dark' : 'bg-danger-subtle text-danger');
            const thumbHtml = item.image_url
                ? `<img src="${escapeHtml(item.image_url)}" alt="" class="rounded-2 mt-2 w-100" style="max-height:110px;object-fit:cover;">`
                : '';
            const unreadDot = isUnread
                ? `<span class="badge rounded-pill ms-1" style="background:#881337;font-size:0.62rem;">New</span>`
                : '';

            return `
                <a href="${escapeHtml(item.target_url || '#')}" class="${cls}" data-notif-key="${escapeHtml(item.notification_key)}" data-notif-id="${item.notification_id || ''}" data-sub-id="${item.subscription_id || ''}">
                    <div class="d-flex justify-content-between align-items-center gap-2 mb-1">
                        <div>
                            <span class="badge ${badgeCls}" style="font-size:0.68rem;">${escapeHtml(item.badge_label || 'Alert')}</span>
                            ${unreadDot}
                        </div>
                        <span class="text-muted" style="font-size:0.7rem;">${escapeHtml(item.formatted_date || '')}</span>
                    </div>
                    <div class="fw-bold text-dark small mb-1">${escapeHtml(item.title)}</div>
                    <p class="text-secondary small mb-0" style="white-space:pre-line;line-height:1.35;">${escapeHtml(item.message)}</p>
                    ${thumbHtml}
                </a>`;
        }).join('');

        listEl.querySelectorAll('.mk-notif-card').forEach((card) => {
            card.addEventListener('click', (e) => {
                e.preventDefault();
                const targetHref = card.getAttribute('href') || (baseUrl + '/index.php');
                const nid = card.dataset.notifId;
                const sid = card.dataset.subId;
                const key = card.dataset.notifKey;

                if (nid && navigator.sendBeacon) {
                    const payload = new Blob([JSON.stringify({
                        notification_id: parseInt(nid, 10),
                        subscription_id: sid ? parseInt(sid, 10) : null
                    })], { type: 'application/json' });
                    navigator.sendBeacon(baseUrl + '/api/push/track_click.php', payload);
                }

                if (key && card.classList.contains('unread')) {
                    card.classList.remove('unread');
                    if (navigator.sendBeacon) {
                        const readPayload = new Blob([JSON.stringify({
                            action: 'mark_read',
                            notification_keys: [key]
                        })], { type: 'application/json' });
                        navigator.sendBeacon(baseUrl + '/api/push/user_notifications.php', readPayload);
                    } else {
                        markNotificationsRead([key]);
                    }
                }

                const navigateToTarget = () => {
                    if (targetHref && targetHref !== '#') {
                        const resolvedTarget = new URL(targetHref, window.location.href);
                        if (resolvedTarget.pathname === window.location.pathname && resolvedTarget.search === window.location.search && resolvedTarget.hash) {
                            window.location.hash = resolvedTarget.hash;
                            const anchorEl = document.querySelector(resolvedTarget.hash);
                            if (anchorEl) {
                                anchorEl.scrollIntoView({ behavior: 'smooth', block: 'start' });
                            }
                        } else {
                            window.location.href = resolvedTarget.href;
                        }
                    }
                };

                const modalEl = document.getElementById('notificationCenterModal');
                const bsModal = (modalEl && typeof bootstrap !== 'undefined') ? bootstrap.Modal.getInstance(modalEl) : null;
                if (bsModal) {
                    let navigated = false;
                    const goOnce = () => {
                        if (navigated) return;
                        navigated = true;
                        navigateToTarget();
                    };
                    modalEl.addEventListener('hidden.bs.modal', goOnce, { once: true });
                    bsModal.hide();
                    setTimeout(goOnce, 250);
                } else {
                    navigateToTarget();
                }
            });
        });
    }

    async function refreshHeaderNotifications() {
        try {
            const endpoint = await getCurrentSubscriptionEndpoint();
            const qs = endpoint ? ('?endpoint=' + encodeURIComponent(endpoint)) : '';
            const res = await fetch(baseUrl + '/api/push/user_notifications.php' + qs, { cache: 'no-store' });
            if (!res.ok) return;
            const json = await res.json();
            if (json.success && json.data) {
                renderHeaderNotifications(json.data.notifications, json.data.unread_count);
            }
        } catch (e) {
            // Non-blocking header feed
        }
    }

    async function markNotificationsRead(keys) {
        try {
            const endpoint = await getCurrentSubscriptionEndpoint();
            const res = await fetch(baseUrl + '/api/push/user_notifications.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action: 'mark_read',
                    endpoint: endpoint,
                    notification_keys: keys || []
                })
            });
            if (!res.ok) return;
            const json = await res.json();
            if (json.success && json.data) {
                renderHeaderNotifications(json.data.notifications, json.data.unread_count);
            }
        } catch (e) {
            // Non-blocking
        }
    }

    function getBellAudio(customUrl) {
        const src = customUrl || DEFAULT_SOUND_URL;
        if (!bellAudio || (customUrl && bellAudio.dataset && bellAudio.dataset.src !== src)) {
            bellAudio = new Audio(src);
            bellAudio.preload = 'auto';
            bellAudio.dataset.src = src;
        }
        return bellAudio;
    }

    function playNotificationSound(customUrl) {
        try {
            const audio = getBellAudio(customUrl);
            audio.currentTime = 0;
            const p = audio.play();
            if (p && typeof p.catch === 'function') {
                p.catch(() => {});
            }
        } catch (e) {
            // Audio playback skipped cleanly if blocked by browser autoplay policy
        }
    }

    window.playNotificationBellSound = playNotificationSound;

    function isWebPushSupported() {
        return ('serviceWorker' in navigator) && ('PushManager' in window) && ('Notification' in window);
    }

    function isIosDevice() {
        const ua = navigator.userAgent || '';
        return /iPad|iPhone|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    }

    function isStandalonePwa() {
        return window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
    }

    function urlBase64ToUint8Array(base64String) {
        const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
        const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
        const rawData = window.atob(base64);
        const outputArray = new Uint8Array(rawData.length);
        for (let i = 0; i < rawData.length; ++i) {
            outputArray[i] = rawData.charCodeAt(i);
        }
        return outputArray;
    }

    async function fetchPublicKey() {
        if (cachedPublicKey) {
            return cachedPublicKey;
        }
        const res = await fetch(baseUrl + '/api/push/public_key.php', { cache: 'no-store' });
        if (!res.ok) {
            throw new Error('Unable to load push configuration.');
        }
        const json = await res.json();
        if (!json.success || !json.data || !json.data.is_configured || !json.data.vapid_public_key) {
            throw new Error('Web push notifications are not configured on the server.');
        }
        cachedPublicKey = json.data.vapid_public_key;
        return cachedPublicKey;
    }

    async function getOrRegisterServiceWorker() {
        if (swRegistration) {
            return swRegistration;
        }
        const scope = baseUrl ? (baseUrl + '/') : '/';
        const reg = await navigator.serviceWorker.register(baseUrl + '/service-worker.js', { scope: scope });
        swRegistration = await navigator.serviceWorker.ready;
        return swRegistration;
    }

    async function sendSubscriptionToBackend(subscription) {
        const res = await fetch(baseUrl + '/api/push/subscribe.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ subscription: subscription.toJSON() })
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            throw new Error(data.message || 'Could not save notification subscription.');
        }
        if (cfg.customerId) {
            localStorage.setItem(STORAGE_SYNCED_UID_KEY, String(cfg.customerId));
        }
        return data;
    }

    async function subscribeBrowserToPush() {
        const publicKey = await fetchPublicKey();
        const reg = await getOrRegisterServiceWorker();
        let sub = await reg.pushManager.getSubscription();
        if (!sub) {
            sub = await reg.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: urlBase64ToUint8Array(publicKey)
            });
        }
        await sendSubscriptionToBackend(sub);
        return sub;
    }

    async function unsubscribeBrowserFromPush() {
        if (!isWebPushSupported()) return;
        const reg = await getOrRegisterServiceWorker();
        const sub = await reg.pushManager.getSubscription();
        if (sub) {
            const endpoint = sub.endpoint;
            await sub.unsubscribe();
            await fetch(baseUrl + '/api/push/unsubscribe.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ endpoint: endpoint })
            }).catch(() => {});
        }
        localStorage.setItem(STORAGE_DECISION_KEY, 'unsubscribed');
        localStorage.removeItem(STORAGE_SYNCED_UID_KEY);
    }

    function setPopupMessage(type, text) {
        const feedbackEl = document.getElementById('mkPushFeedback');
        if (!feedbackEl) return;
        feedbackEl.className = 'mk-push-feedback mt-3 alert mb-0 py-2 px-3 small ' +
            (type === 'success' ? 'alert-success' : (type === 'warning' ? 'alert-warning' : 'alert-danger'));
        feedbackEl.innerHTML = text;
        feedbackEl.classList.remove('d-none');
    }

    function hidePermissionPopup(decision) {
        const popupEl = document.getElementById('mkPushPromptPopup');
        if (!popupEl) return;
        popupEl.classList.remove('show');
        setTimeout(() => {
            popupEl.classList.add('d-none');
        }, 260);
        if (decision) {
            localStorage.setItem(STORAGE_DECISION_KEY, decision);
        }
    }

    function showPermissionPopup() {
        const popupEl = document.getElementById('mkPushPromptPopup');
        if (!popupEl) return;
        popupEl.classList.remove('d-none');
        requestAnimationFrame(() => {
            popupEl.classList.add('show');
        });
    }

    async function handleEnableClick(triggerBtn, source) {
        if (!isWebPushSupported()) {
            return;
        }
        if (triggerBtn) {
            triggerBtn.disabled = true;
            triggerBtn.dataset.origHtml = triggerBtn.innerHTML;
            triggerBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Enabling...';
        }

        try {
            // Native permission request ONLY triggered explicitly from user click
            const permission = await Notification.requestPermission();

            if (permission === 'granted') {
                await subscribeBrowserToPush();
                localStorage.setItem(STORAGE_DECISION_KEY, 'granted');
                playNotificationSound();

                if (source === 'popup') {
                    setPopupMessage('success', '<i class="bi bi-check-circle-fill me-1"></i> Notifications enabled! You will receive temple trip &amp; yatra updates.');
                    const actions = document.getElementById('mkPushPopupActions');
                    if (actions) actions.classList.add('d-none');
                    setTimeout(() => hidePermissionPopup('granted'), 2100);
                }
                await refreshNotificationCenterStatus();
                await refreshProfileNotificationSettings();
            } else if (permission === 'denied') {
                localStorage.setItem(STORAGE_DECISION_KEY, 'denied');
                const deniedHint = '<i class="bi bi-shield-exclamation me-1"></i> Notifications are blocked in your browser. To enable later, open <strong>Browser Site Settings</strong> (lock/info icon in address bar) &rarr; allow <strong>Notifications</strong>.';
                if (source === 'popup') {
                    setPopupMessage('warning', deniedHint);
                    const enableBtn = document.getElementById('mkPushEnableBtn');
                    if (enableBtn) enableBtn.classList.add('d-none');
                    const laterBtn = document.getElementById('mkPushLaterBtn');
                    if (laterBtn) laterBtn.textContent = 'Close';
                }
                await refreshNotificationCenterStatus();
                await refreshProfileNotificationSettings();
            } else {
                // User dismissed native dialog without deciding
                if (source === 'popup') {
                    hidePermissionPopup('dismissed');
                }
                await refreshNotificationCenterStatus();
                await refreshProfileNotificationSettings();
            }
        } catch (err) {
            if (source === 'popup') {
                setPopupMessage('danger', '<i class="bi bi-exclamation-circle me-1"></i> ' + (err.message || 'Unable to enable notifications right now.'));
                if (triggerBtn) {
                    triggerBtn.disabled = false;
                    triggerBtn.innerHTML = triggerBtn.dataset.origHtml || 'Enable Notifications';
                }
            }
        }
    }

    async function refreshNotificationCenterStatus() {
        const panel = document.getElementById('mkPushCenterStatusCard');
        if (!panel) return;

        if (!isWebPushSupported()) {
            if (isIosDevice() && !isStandalonePwa()) {
                panel.innerHTML = `
                    <div class="d-flex align-items-start gap-2">
                        <i class="bi bi-phone text-warning fs-5 mt-1"></i>
                        <div>
                            <div class="fw-bold text-dark small">iPhone / iPad Safari Notice</div>
                            <div class="text-muted small">To receive Web Push alerts on iOS (16.4+), tap <strong>Share &rarr; Add to Home Screen</strong> first, then open the app and enable notifications.</div>
                        </div>
                    </div>`;
            } else {
                panel.innerHTML = `
                    <div class="d-flex align-items-start gap-2">
                        <i class="bi bi-info-circle text-secondary fs-5 mt-1"></i>
                        <div>
                            <div class="fw-bold text-dark small">Browser Alerts Unavailable</div>
                            <div class="text-muted small">Your current browser does not support background Web Push notifications. You will still receive SMS &amp; WhatsApp updates for bookings.</div>
                        </div>
                    </div>`;
            }
            return;
        }

        const perm = Notification.permission;
        if (perm === 'denied') {
            panel.innerHTML = `
                <div class="d-flex align-items-start gap-2">
                    <i class="bi bi-bell-slash-fill text-danger fs-5 mt-1"></i>
                    <div>
                        <div class="fw-bold text-dark small">Browser Notifications Blocked</div>
                        <div class="text-muted small mb-0">You previously blocked alerts. To re-enable anytime, click the lock/settings icon in your browser's address bar and set <strong>Notifications</strong> to <strong>Allow</strong>.</div>
                    </div>
                </div>`;
            return;
        }

        let sub = null;
        try {
            const reg = await getOrRegisterServiceWorker();
            sub = await reg.pushManager.getSubscription();
        } catch (e) {
            sub = null;
        }

        if (perm === 'granted' && sub) {
            panel.innerHTML = `
                <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap">
                    <div class="d-flex align-items-center gap-2">
                        <span class="badge bg-success rounded-pill"><i class="bi bi-check-circle me-1"></i>Subscribed</span>
                        <span class="small fw-semibold text-dark">Instant Yatra Alerts Active</span>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-warning text-dark rounded-pill" id="mkPushTestSoundBtn" title="Play Temple Bell Notification Sound">
                        <i class="bi bi-volume-up-fill me-1"></i>Test Sound
                    </button>
                </div>`;
            const testSoundBtn = document.getElementById('mkPushTestSoundBtn');
            if (testSoundBtn) {
                testSoundBtn.addEventListener('click', () => playNotificationSound());
            }
        } else {
            panel.innerHTML = `
                <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap">
                    <div>
                        <div class="fw-bold text-dark small">Trip &amp; Departure Alerts</div>
                        <div class="text-muted small">Receive instant updates even when closed.</div>
                    </div>
                    <button type="button" class="btn btn-sm btn-danger rounded-pill fw-bold px-3" id="mkPushCenterEnableBtn">
                        <i class="bi bi-bell-fill me-1"></i>Enable
                    </button>
                </div>`;
            const enableBtn = document.getElementById('mkPushCenterEnableBtn');
            if (enableBtn) {
                enableBtn.addEventListener('click', () => handleEnableClick(enableBtn, 'center'));
            }
        }
    }

    async function refreshProfileNotificationSettings() {
        const panel = document.getElementById('mkProfilePushStatusBody');
        if (!panel) return;

        if (!isWebPushSupported()) {
            if (isIosDevice() && !isStandalonePwa()) {
                panel.innerHTML = `
                    <div class="text-muted small">
                        On iOS Safari (16.4+), tap <strong>Share &rarr; Add to Home Screen</strong> first, then open the app to manage Web Push alerts.
                    </div>`;
            } else {
                panel.innerHTML = `
                    <div class="text-muted small">
                        Browser push notifications are not supported on this browser. SMS &amp; WhatsApp booking alerts remain active.
                    </div>`;
            }
            return;
        }

        const perm = Notification.permission;
        if (perm === 'denied') {
            panel.innerHTML = `
                <div class="d-flex align-items-start gap-2">
                    <i class="bi bi-bell-slash-fill text-danger fs-5"></i>
                    <div class="text-muted small">
                        Notifications are currently blocked in your browser settings. To enable alerts, click the lock/settings icon in the address bar and allow <strong>Notifications</strong>.
                    </div>
                </div>`;
            return;
        }

        let sub = null;
        try {
            const reg = await getOrRegisterServiceWorker();
            sub = await reg.pushManager.getSubscription();
        } catch (e) {
            sub = null;
        }

        if (perm === 'granted' && sub) {
            panel.innerHTML = `
                <div class="d-flex justify-content-between align-items-center gap-3 flex-wrap">
                    <div>
                        <div class="d-flex align-items-center gap-2 mb-1">
                            <span class="badge bg-success rounded-pill"><i class="bi bi-check-circle me-1"></i>Alerts Active</span>
                            <span class="fw-semibold text-dark small">Push notifications enabled on this device</span>
                        </div>
                        <div class="text-muted small">Pause anytime if you prefer not to receive browser alerts on this device.</div>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <button type="button" class="btn btn-sm btn-outline-warning text-dark rounded-pill" id="mkProfileTestSoundBtn" title="Test Notification Sound">
                            <i class="bi bi-volume-up-fill me-1"></i>Test Sound
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-danger rounded-pill fw-semibold px-3" id="mkProfilePauseBtn">
                            <i class="bi bi-bell-slash me-1"></i>Pause Alerts
                        </button>
                    </div>
                </div>`;

            const testBtn = document.getElementById('mkProfileTestSoundBtn');
            if (testBtn) {
                testBtn.addEventListener('click', () => playNotificationSound());
            }
            const pauseBtn = document.getElementById('mkProfilePauseBtn');
            if (pauseBtn) {
                pauseBtn.addEventListener('click', async () => {
                    pauseBtn.disabled = true;
                    pauseBtn.textContent = 'Pausing...';
                    await unsubscribeBrowserFromPush();
                    await refreshNotificationCenterStatus();
                    await refreshProfileNotificationSettings();
                });
            }
        } else {
            const isPaused = localStorage.getItem(STORAGE_DECISION_KEY) === 'unsubscribed';
            panel.innerHTML = `
                <div class="d-flex justify-content-between align-items-center gap-3 flex-wrap">
                    <div>
                        <div class="d-flex align-items-center gap-2 mb-1">
                            <span class="badge bg-secondary rounded-pill">${isPaused ? 'Alerts Paused' : 'Not Subscribed'}</span>
                            <span class="fw-semibold text-dark small">Temple trips, departures &amp; announcements</span>
                        </div>
                        <div class="text-muted small">Enable browser alerts to get notified instantly on this device.</div>
                    </div>
                    <button type="button" class="btn btn-sm btn-danger rounded-pill fw-bold px-3" id="mkProfileEnableBtn">
                        <i class="bi bi-bell-fill me-1"></i>${isPaused ? 'Resume Alerts' : 'Enable Alerts'}
                    </button>
                </div>`;

            const enableBtn = document.getElementById('mkProfileEnableBtn');
            if (enableBtn) {
                enableBtn.addEventListener('click', () => handleEnableClick(enableBtn, 'profile'));
            }
        }
    }

    async function initWebPush() {
        if ('serviceWorker' in navigator) {
            navigator.serviceWorker.addEventListener('message', (event) => {
                if (event.data && event.data.type === 'MK_PUSH_RECEIVED') {
                    playNotificationSound(event.data.sound || DEFAULT_SOUND_URL);
                    refreshHeaderNotifications();
                }
            });
        }

        const notifModalEl = document.getElementById('notificationCenterModal');
        if (notifModalEl) {
            notifModalEl.addEventListener('show.bs.modal', async () => {
                await refreshHeaderNotifications();
                const unreadKeys = latestHeaderNotifications
                    .filter((n) => !n.is_read)
                    .map((n) => n.notification_key);
                if (unreadKeys.length > 0) {
                    setTimeout(() => markNotificationsRead(unreadKeys), 1200);
                }
            });
        }

        const markAllBtn = document.getElementById('mkHeaderMarkAllReadBtn');
        if (markAllBtn) {
            markAllBtn.addEventListener('click', () => markNotificationsRead([]));
        }

        await refreshNotificationCenterStatus();
        await refreshProfileNotificationSettings();
        await refreshHeaderNotifications();

        if (!isWebPushSupported()) {
            return;
        }

        // Silent user_id sync if permission already granted and subscription exists
        if (Notification.permission === 'granted') {
            try {
                const reg = await getOrRegisterServiceWorker();
                const sub = await reg.pushManager.getSubscription();
                const syncedUid = localStorage.getItem(STORAGE_SYNCED_UID_KEY);
                const curUid = cfg.customerId ? String(cfg.customerId) : '';
                if (sub && curUid && syncedUid !== curUid) {
                    await sendSubscriptionToBackend(sub);
                }
            } catch (e) {
                // Silent non-blocking sync
            }
            return;
        }

        // First-visit popup only on landing page when permission is 'default' and user has not decided yet
        if (!cfg.isHomePage || Notification.permission !== 'default') {
            return;
        }
        if (localStorage.getItem(STORAGE_DECISION_KEY)) {
            return;
        }

        try {
            // Ensure VAPID is configured on backend and verify not already subscribed
            await fetchPublicKey();
            const existingReg = await navigator.serviceWorker.getRegistration(baseUrl ? (baseUrl + '/') : '/');
            if (existingReg) {
                const existingSub = await existingReg.pushManager.getSubscription();
                if (existingSub) {
                    localStorage.setItem(STORAGE_DECISION_KEY, 'granted');
                    return;
                }
            }
        } catch (e) {
            return; // Backend push not configured or HTTPS unavailable
        }

        const enableBtn = document.getElementById('mkPushEnableBtn');
        const laterBtn = document.getElementById('mkPushLaterBtn');
        const closeBtn = document.getElementById('mkPushCloseBtn');

        if (enableBtn) {
            enableBtn.addEventListener('click', () => handleEnableClick(enableBtn, 'popup'));
        }
        if (laterBtn) {
            laterBtn.addEventListener('click', () => hidePermissionPopup('dismissed'));
        }
        if (closeBtn) {
            closeBtn.addEventListener('click', () => hidePermissionPopup('dismissed'));
        }

        setTimeout(() => {
            if (Notification.permission === 'default' && !localStorage.getItem(STORAGE_DECISION_KEY)) {
                showPermissionPopup();
            }
        }, 1800);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initWebPush);
    } else {
        initWebPush();
    }
})();
