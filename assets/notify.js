(function () {
    'use strict';

    var cfg = window.juslintekNotifyConfig || {};
    if (!cfg.latestUrl || !cfg.subscribeUrl) {
        return;
    }

    var STORAGE_CLIENT = 'juslintek_notify_client_id';
    var STORAGE_DISMISSED = 'juslintek_notify_dismissed';
    var STORAGE_LAST_SEEN = 'juslintek_notify_last_seen';
    var pollTimer = null;
    var polling = false;
    var swRegistration = null;

    function getClientId() {
        try {
            var existing = window.localStorage.getItem(STORAGE_CLIENT);
            if (existing && /^[A-Za-z0-9_-]{8,64}$/.test(existing)) {
                return existing;
            }
            var generated = '';
            if (window.crypto && typeof window.crypto.randomUUID === 'function') {
                generated = window.crypto.randomUUID();
            } else {
                generated = 'jltek-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10);
            }
            window.localStorage.setItem(STORAGE_CLIENT, generated);
            return generated;
        } catch (e) {
            return 'jltek-' + Date.now().toString(36);
        }
    }

    function urlBase64ToUint8Array(base64String) {
        var padding = '='.repeat((4 - (base64String.length % 4)) % 4);
        var base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
        var rawData = window.atob(base64);
        var outputArray = new Uint8Array(rawData.length);
        for (var i = 0; i < rawData.length; i += 1) {
            outputArray[i] = rawData.charCodeAt(i);
        }
        return outputArray;
    }

    function safeHttpUrl(rawUrl) {
        if (!rawUrl || typeof rawUrl !== 'string') {
            return '';
        }
        try {
            var parsed = new URL(rawUrl, window.location.origin);
            if (parsed.protocol === 'http:' || parsed.protocol === 'https:') {
                return parsed.href;
            }
        } catch (e) {
            return '';
        }
        return '';
    }

    function registerServiceWorker() {
        if (!('serviceWorker' in navigator) || !cfg.swUrl) {
            return Promise.resolve(null);
        }
        if (swRegistration) {
            return Promise.resolve(swRegistration);
        }
        return navigator.serviceWorker
            .register(cfg.swUrl)
            .then(function (reg) {
                swRegistration = reg;
                return reg;
            })
            .catch(function () {
                return null;
            });
    }

    function postSubscription(payload) {
        return window.fetch(cfg.subscribeUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify(payload),
        }).catch(function () {
            return null;
        });
    }

    function subscribeClient(reg) {
        if (reg && reg.pushManager && cfg.vapidPublicKey) {
            return reg.pushManager
                .subscribe({
                    userVisibleOnly: true,
                    applicationServerKey: urlBase64ToUint8Array(cfg.vapidPublicKey),
                })
                .then(function (subscription) {
                    var json = subscription.toJSON ? subscription.toJSON() : {};
                    if (json && json.endpoint) {
                        return postSubscription({
                            endpoint: json.endpoint,
                            type: 'push',
                            keys: json.keys || {},
                        });
                    }
                    return postSubscription({ client_id: getClientId(), type: 'poll' });
                })
                .catch(function () {
                    return postSubscription({ client_id: getClientId(), type: 'poll' });
                });
        }
        return postSubscription({ client_id: getClientId(), type: 'poll' });
    }

    function showToast(item) {
        var existing = document.querySelector('.juslintek-notify-toast');
        if (existing) {
            existing.remove();
        }

        var toast = document.createElement('div');
        toast.className = 'juslintek-notify-toast';
        toast.setAttribute('role', 'status');
        toast.setAttribute('aria-live', 'polite');

        var header = document.createElement('div');
        header.className = 'juslintek-notify-toast__header';

        var title = document.createElement('strong');
        title.className = 'juslintek-notify-toast__title';
        title.textContent = String(item.title || '');
        header.appendChild(title);

        var closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'juslintek-notify-toast__close';
        closeBtn.setAttribute('aria-label', (cfg.i18n && cfg.i18n.close) || 'Dismiss notification');
        closeBtn.textContent = '×';
        closeBtn.addEventListener('click', function () {
            toast.remove();
        });
        header.appendChild(closeBtn);
        toast.appendChild(header);

        if (item.body) {
            var body = document.createElement('p');
            body.className = 'juslintek-notify-toast__body';
            body.textContent = String(item.body);
            toast.appendChild(body);
        }

        var safeLink = safeHttpUrl(item.url);
        if (safeLink) {
            var link = document.createElement('a');
            link.className = 'juslintek-notify-toast__link';
            link.href = safeLink;
            link.textContent = (cfg.i18n && cfg.i18n.view) || 'View';
            toast.appendChild(link);
        }

        document.body.appendChild(toast);
    }

    function deliverNotification(item, reg) {
        if (!item || !item.title || !item.time) {
            return;
        }
        var itemTime = Number(item.time);
        if (!itemTime) {
            return;
        }

        var lastSeen = 0;
        try {
            lastSeen = Number(window.localStorage.getItem(STORAGE_LAST_SEEN) || 0);
        } catch (e) {
            lastSeen = 0;
        }
        if (itemTime <= lastSeen) {
            return;
        }

        try {
            window.localStorage.setItem(STORAGE_LAST_SEEN, String(itemTime));
        } catch (e) {
            // Ignore storage errors in private browsing.
        }

        var safeUrl = safeHttpUrl(item.url);
        if ('Notification' in window && window.Notification.permission === 'granted') {
            if (reg && typeof reg.showNotification === 'function') {
                reg.showNotification(String(item.title), {
                    body: String(item.body || ''),
                    data: { url: safeUrl },
                    tag: 'juslintek-notify-' + String(itemTime),
                }).catch(function () {});
            } else {
                try {
                    var n = new window.Notification(String(item.title), {
                        body: String(item.body || ''),
                        tag: 'juslintek-notify-' + String(itemTime),
                    });
                    if (safeUrl) {
                        n.onclick = function () {
                            window.open(safeUrl, '_blank', 'noopener');
                        };
                    }
                } catch (e) {
                    // Browser blocked direct Notification constructor; toast still renders.
                }
            }
        }

        showToast(item);
    }

    function pollLatest() {
        if (polling) {
            return;
        }
        polling = true;
        window.fetch(cfg.latestUrl, {
            method: 'GET',
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        })
            .then(function (res) {
                return res.ok ? res.json() : null;
            })
            .then(function (data) {
                if (data && typeof data === 'object') {
                    deliverNotification(data, swRegistration);
                }
            })
            .catch(function () {})
            .finally(function () {
                polling = false;
            });
    }

    function startPolling() {
        registerServiceWorker().then(function () {
            pollLatest();
            if (pollTimer) {
                window.clearInterval(pollTimer);
            }
            var interval = Math.max(10000, Number(cfg.pollIntervalMs || 30000));
            pollTimer = window.setInterval(pollLatest, interval);
        });
    }

    function showPrompt() {
        try {
            if (window.localStorage.getItem(STORAGE_DISMISSED) === '1') {
                return;
            }
        } catch (e) {
            // Ignore storage errors.
        }

        if (document.querySelector('.juslintek-notify-prompt')) {
            return;
        }

        var dialog = document.createElement('div');
        dialog.className = 'juslintek-notify-prompt';
        dialog.setAttribute('role', 'dialog');
        dialog.setAttribute('aria-label', (cfg.i18n && cfg.i18n.dialog) || 'Notification opt-in prompt');

        var text = document.createElement('p');
        text.className = 'juslintek-notify-prompt__text';
        text.textContent = String(cfg.promptText || 'Get notified of new posts?');
        dialog.appendChild(text);

        var actions = document.createElement('div');
        actions.className = 'juslintek-notify-prompt__actions';

        var allowBtn = document.createElement('button');
        allowBtn.type = 'button';
        allowBtn.className = 'juslintek-notify-prompt__allow';
        allowBtn.textContent = (cfg.i18n && cfg.i18n.allow) || 'Allow';
        allowBtn.addEventListener('click', function () {
            if (!('Notification' in window)) {
                dialog.remove();
                return;
            }
            window.Notification.requestPermission().then(function (permission) {
                dialog.remove();
                if (permission === 'granted') {
                    try {
                        window.localStorage.removeItem(STORAGE_DISMISSED);
                    } catch (e) {
                        // Ignore storage errors.
                    }
                    registerServiceWorker().then(function (reg) {
                        subscribeClient(reg).then(function () {
                            startPolling();
                        });
                    });
                }
            });
        });
        actions.appendChild(allowBtn);

        var dismissBtn = document.createElement('button');
        dismissBtn.type = 'button';
        dismissBtn.className = 'juslintek-notify-prompt__dismiss';
        dismissBtn.textContent = (cfg.i18n && cfg.i18n.dismiss) || 'No thanks';
        dismissBtn.addEventListener('click', function () {
            try {
                window.localStorage.setItem(STORAGE_DISMISSED, '1');
            } catch (e) {
                // Ignore storage errors.
            }
            dialog.remove();
        });
        actions.appendChild(dismissBtn);

        dialog.appendChild(actions);
        document.body.appendChild(dialog);
    }

    function init() {
        if (!('Notification' in window)) {
            return;
        }
        if (window.Notification.permission === 'granted') {
            startPolling();
            return;
        }
        if (window.Notification.permission === 'default') {
            var delay = Math.max(0, Number(cfg.promptDelayMs || 5000));
            window.setTimeout(showPrompt, delay);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
