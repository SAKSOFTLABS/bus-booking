/**
 * My Kshethra Yathra - PWA Install App Controller (Mobile Burger Menu)
 * Captures browser beforeinstallprompt and handles native install or iOS/browser instructions.
 */
(function () {
    'use strict';

    const baseUrl = (typeof BASE_URL !== 'undefined' ? BASE_URL : '').replace(/\/$/, '');
    let deferredPrompt = null;

    function isStandaloneMode() {
        return window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
    }

    function isIosDevice() {
        const ua = navigator.userAgent || '';
        return /iPad|iPhone|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    }

    function hideInstallMenuItem() {
        const item = document.getElementById('mkMobileInstallMenuItem');
        if (item) {
            item.classList.add('d-none');
        }
    }

    function renderFallbackGuide() {
        const body = document.getElementById('mkInstallGuideBody');
        if (!body) return;

        if (isIosDevice()) {
            body.innerHTML = `
                <p class="text-muted small mb-3">Install <strong>My Kshethra Yathra</strong> on your iPhone or iPad home screen for quick access like a native app:</p>
                <div class="d-flex flex-column gap-2 small">
                    <div class="p-3 rounded-3 bg-light border d-flex align-items-center gap-3">
                        <span class="badge rounded-pill text-white fs-6" style="background:#881337;">1</span>
                        <div>Tap the <strong>Share</strong> button <i class="bi bi-box-arrow-up text-primary fs-6 mx-1"></i> in Safari's toolbar.</div>
                    </div>
                    <div class="p-3 rounded-3 bg-light border d-flex align-items-center gap-3">
                        <span class="badge rounded-pill text-white fs-6" style="background:#881337;">2</span>
                        <div>Scroll down and tap <strong>Add to Home Screen</strong> <i class="bi bi-plus-square text-dark fs-6 mx-1"></i>, then tap <strong>Add</strong>.</div>
                    </div>
                </div>`;
        } else {
            body.innerHTML = `
                <p class="text-muted small mb-3">Add <strong>My Kshethra Yathra</strong> to your home screen for one-tap access and fast ticket lookup:</p>
                <div class="d-flex flex-column gap-2 small">
                    <div class="p-3 rounded-3 bg-light border d-flex align-items-center gap-3">
                        <span class="badge rounded-pill text-white fs-6" style="background:#881337;">1</span>
                        <div>Open your browser menu (<i class="bi bi-three-dots-vertical"></i> or <strong>Menu</strong>) in the top corner.</div>
                    </div>
                    <div class="p-3 rounded-3 bg-light border d-flex align-items-center gap-3">
                        <span class="badge rounded-pill text-white fs-6" style="background:#881337;">2</span>
                        <div>Tap <strong>Install app</strong> or <strong>Add to Home screen</strong> and confirm.</div>
                    </div>
                </div>`;
        }
    }

    function initSplashScreen() {
        const splash = document.getElementById('mkWebAppSplash');
        if (!splash) return;

        let hidden = false;
        const hideSplash = () => {
            if (hidden) return;
            hidden = true;
            try {
                sessionStorage.setItem('mk_splash_shown', '1');
            } catch (e) {}
            splash.classList.add('fade-out');
            setTimeout(() => {
                splash.remove();
            }, 400);
        };

        splash.addEventListener('click', hideSplash);
        window.addEventListener('load', () => setTimeout(hideSplash, 1100), { once: true });
        // Failsafe if images/subresources take longer
        setTimeout(hideSplash, 2100);
    }

    function initPwaInstall() {
        initSplashScreen();

        // Hide if app is already installed & running standalone
        if (isStandaloneMode()) {
            hideInstallMenuItem();
            return;
        }

        // Register Service Worker passively (required for browser PWA installability; never prompts notifications)
        if ('serviceWorker' in navigator) {
            const scope = baseUrl ? (baseUrl + '/') : '/';
            navigator.serviceWorker.register(baseUrl + '/service-worker.js', { scope: scope }).catch(() => {});
        }

        window.addEventListener('beforeinstallprompt', (e) => {
            e.preventDefault();
            deferredPrompt = e;
        });

        window.addEventListener('appinstalled', () => {
            deferredPrompt = null;
            hideInstallMenuItem();
            if (typeof showToast === 'function') {
                showToast('App Installed', 'My Kshethra Yathra has been added to your home screen.', 'success');
            }
        });

        const installBtn = document.getElementById('mkInstallAppMenuBtn');
        if (!installBtn) return;

        installBtn.addEventListener('click', async () => {
            // Close mobile burger menu drawer first
            const offcanvasEl = document.getElementById('mobileMenuOffcanvas');
            if (offcanvasEl && typeof bootstrap !== 'undefined') {
                const offcanvasInst = bootstrap.Offcanvas.getInstance(offcanvasEl);
                if (offcanvasInst) {
                    offcanvasInst.hide();
                }
            }

            if (deferredPrompt) {
                try {
                    await deferredPrompt.prompt();
                    const choice = await deferredPrompt.userChoice;
                    deferredPrompt = null;
                    if (choice && choice.outcome === 'accepted') {
                        hideInstallMenuItem();
                    }
                    return;
                } catch (err) {
                    deferredPrompt = null;
                }
            }

            // Fallback guidance modal (iOS Safari or browsers where native prompt is not ready)
            renderFallbackGuide();
            const guideModalEl = document.getElementById('mkInstallGuideModal');
            if (guideModalEl && typeof bootstrap !== 'undefined') {
                const modal = bootstrap.Modal.getOrCreateInstance(guideModalEl);
                modal.show();
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initPwaInstall);
    } else {
        initPwaInstall();
    }
})();
