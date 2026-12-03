/**
 * My Kshethra Yathra - Web Push Service Worker
 * Handles background push notifications, click tracking, and safe URL navigation.
 */

function getScopeBase() {
    if (self.registration && self.registration.scope) {
        return self.registration.scope.replace(/\/$/, '');
    }
    return self.location.origin;
}

function resolveSafeUrl(rawUrl) {
    const scopeBase = getScopeBase();
    const fallbackUrl = scopeBase + '/index.php';
    if (!rawUrl || typeof rawUrl !== 'string') {
        return fallbackUrl;
    }

    const trimmed = rawUrl.trim();
    if (!trimmed || /^(javascript|data|vbscript):/i.test(trimmed)) {
        return fallbackUrl;
    }

    try {
        const baseForParse = trimmed.startsWith('/') ? self.location.origin : (scopeBase + '/');
        const resolved = new URL(trimmed, baseForParse);
        if (resolved.protocol !== 'http:' && resolved.protocol !== 'https:') {
            return fallbackUrl;
        }
        return resolved.href;
    } catch (e) {
        return fallbackUrl;
    }
}

self.addEventListener('install', (event) => {
    event.waitUntil(self.skipWaiting());
});

self.addEventListener('activate', (event) => {
    event.waitUntil(self.clients.claim());
});

self.addEventListener('push', (event) => {
    const scopeBase = getScopeBase();
    const defaultIcon = scopeBase + '/assets/images/logo.png';

    let payload = {};
    if (event.data) {
        try {
            payload = event.data.json();
        } catch (err) {
            payload = {
                title: 'My Kshethra Yathra',
                body: event.data.text()
            };
        }
    }

    const title = payload.title || 'My Kshethra Yathra';
    const targetUrl = resolveSafeUrl(payload.url || 'index.php');
    const soundUrl = payload.sound || (scopeBase + '/assets/audio/notification-bell.mp3');

    const options = {
        body: payload.body || 'You have a new pilgrimage update from My Kshethra Yathra.',
        icon: payload.icon || defaultIcon,
        badge: payload.badge || defaultIcon,
        sound: soundUrl,
        silent: false,
        tag: payload.notification_id ? ('mk-yathra-' + payload.notification_id) : 'mk-yathra-update',
        renotify: true,
        data: {
            url: targetUrl,
            sound: soundUrl,
            notification_id: payload.notification_id || null,
            subscription_id: payload.subscription_id || null,
            track_click_url: payload.track_click_url || (scopeBase + '/api/push/track_click.php')
        }
    };

    if (payload.image) {
        options.image = payload.image;
    }

    const notifyOpenTabs = self.clients.matchAll({
        type: 'window',
        includeUncontrolled: true
    }).then((windowClients) => {
        for (const client of windowClients) {
            client.postMessage({
                type: 'MK_PUSH_RECEIVED',
                title: title,
                body: options.body,
                sound: soundUrl,
                url: targetUrl
            });
        }
    }).catch(() => {});

    event.waitUntil(Promise.all([
        self.registration.showNotification(title, options),
        notifyOpenTabs
    ]));
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();

    const scopeBase = getScopeBase();
    const notifData = event.notification.data || {};
    const targetUrl = resolveSafeUrl(notifData.url || 'index.php');

    const trackPromise = (notifData.notification_id && notifData.track_click_url)
        ? fetch(notifData.track_click_url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                notification_id: notifData.notification_id,
                subscription_id: notifData.subscription_id || null
            }),
            keepalive: true
        }).catch(() => {})
        : Promise.resolve();

    const navPromise = self.clients.matchAll({
        type: 'window',
        includeUncontrolled: true
    }).then((windowClients) => {
        // 1. Focus an existing tab already showing the exact target URL
        for (const client of windowClients) {
            if (client.url === targetUrl && 'focus' in client) {
                return client.focus();
            }
        }

        // 2. Focus an existing site tab and navigate it if supported, otherwise open new tab
        for (const client of windowClients) {
            if (client.url.startsWith(scopeBase) && 'focus' in client) {
                if (typeof client.navigate === 'function') {
                    return client.navigate(targetUrl).then((navigated) => {
                        return navigated ? navigated.focus() : (self.clients.openWindow ? self.clients.openWindow(targetUrl) : client.focus());
                    }).catch(() => {
                        if (self.clients.openWindow) {
                            return self.clients.openWindow(targetUrl);
                        }
                        return client.focus();
                    });
                }
                if (self.clients.openWindow) {
                    return self.clients.openWindow(targetUrl);
                }
                return client.focus();
            }
        }

        // 3. Otherwise open a fresh browser window/tab
        if (self.clients.openWindow) {
            return self.clients.openWindow(targetUrl);
        }
    });

    event.waitUntil(Promise.all([trackPromise, navPromise]));
});

self.addEventListener('pushsubscriptionchange', (event) => {
    const scopeBase = getScopeBase();

    const resubscribe = async () => {
        let appServerKey = event.oldSubscription && event.oldSubscription.options
            ? event.oldSubscription.options.applicationServerKey
            : null;

        if (!appServerKey) {
            const resp = await fetch(scopeBase + '/api/push/public_key.php', { cache: 'no-store' });
            const cfg = await resp.json();
            if (!cfg.success || !cfg.data || !cfg.data.vapid_public_key) {
                return;
            }
            const base64 = cfg.data.vapid_public_key.replace(/-/g, '+').replace(/_/g, '/');
            const pad = '='.repeat((4 - (base64.length % 4)) % 4);
            const raw = atob(base64 + pad);
            const arr = new Uint8Array(raw.length);
            for (let i = 0; i < raw.length; i++) {
                arr[i] = raw.charCodeAt(i);
            }
            appServerKey = arr;
        }

        const newSub = await self.registration.pushManager.subscribe({
            userVisibleOnly: true,
            applicationServerKey: appServerKey
        });

        await fetch(scopeBase + '/api/push/subscribe.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ subscription: newSub.toJSON() })
        });
    };

    event.waitUntil(resubscribe().catch(() => {}));
});
