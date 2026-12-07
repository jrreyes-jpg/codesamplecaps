(function () {
    var storageKey = 'shared-toast-pending-navigation';

    function readPendingToast() {
        try {
            var raw = window.sessionStorage.getItem(storageKey);
            return raw ? JSON.parse(raw) : null;
        } catch (error) {
            return null;
        }
    }

    function clearPendingToast(expectedId) {
        var pending = readPendingToast();
        if (!pending || !expectedId || pending.id === expectedId) {
            try {
                window.sessionStorage.removeItem(storageKey);
            } catch (error) {
                // Storage may be blocked by the browser.
            }
        }
    }

    function toastMessage(toast) {
        var copy = toast.cloneNode(true);
        copy.querySelectorAll('[data-shared-toast-close], .shared-toast__progress').forEach(function (element) {
            element.remove();
        });
        return copy.textContent.trim();
    }

    function restorePendingToast() {
        var pending = readPendingToast();
        var remaining = Number(pending?.expiresAt) - Date.now();
        var navigation = window.performance?.getEntriesByType?.('navigation')?.[0];
        if (!pending || remaining <= 0 || !pending.message || navigation?.type === 'reload') {
            clearPendingToast();
            return null;
        }

        var toast = createToast(pending.message, pending.type, remaining);
        toast.dataset.sharedToastId = pending.id;
        if (pending.action) {
            bindToastAction(toast, null, pending.action);
        }
        document.body.appendChild(toast);
        startToast(toast, remaining, pending.duration, pending.expiresAt);
        return toast;
    }

    function createToast(message, type, delay) {
        var safeType = ['success', 'error', 'warning', 'info', 'neutral'].includes(type) ? type : 'success';
        var toast = document.createElement('div');
        var text = document.createElement('span');
        var closeButton = document.createElement('button');
        var progress = document.createElement('span');

        toast.className = 'shared-toast shared-toast--' + safeType;
        if (delay === 3000) {
            toast.classList.add('shared-toast--duration-3s');
        }
        toast.setAttribute('data-shared-toast', '');
        toast.setAttribute('data-dynamic-toast', '');
        toast.setAttribute('role', safeType === 'error' ? 'alert' : 'status');
        text.textContent = String(message || '');
        closeButton.type = 'button';
        closeButton.className = 'shared-toast__close';
        closeButton.setAttribute('data-shared-toast-close', '');
        closeButton.setAttribute('aria-label', 'Close notification');
        closeButton.textContent = '\u00d7';
        progress.className = 'shared-toast__progress';
        progress.setAttribute('aria-hidden', 'true');
        toast.append(text, closeButton, progress);
        return toast;
    }

    function closeToast(toast) {
        if (!toast || toast.classList.contains('is-hiding')) {
            return;
        }

        clearPendingToast(toast.dataset.sharedToastId);
        toast.classList.add('is-hiding');
        window.setTimeout(function () {
            toast.remove();
        }, 220);
    }

    function startToast(toast, delay, originalDuration, expiresAt) {
        if (toast.hasAttribute('data-shared-toast-ready')) {
            return;
        }

        toast.setAttribute('data-shared-toast-ready', '');
        toast.dataset.sharedToastId = toast.dataset.sharedToastId || String(Date.now()) + '-' + Math.random().toString(36).slice(2);
        var duration = Number(originalDuration) || delay;
        var endTime = Number(expiresAt) || Date.now() + delay;
        var remaining = Math.max(0, endTime - Date.now());
        toast.dataset.sharedToastExpiresAt = String(endTime);
        toast.dataset.sharedToastDuration = String(duration);
        toast.style.setProperty('--shared-toast-duration', duration + 'ms');
        toast.style.setProperty('--shared-toast-elapsed', '-' + Math.max(0, duration - remaining) + 'ms');
        var closeButton = toast.querySelector('[data-shared-toast-close]');

        closeButton?.addEventListener('click', function (event) {
            event.stopPropagation();
            closeToast(toast);
        });

        toast._sharedToastTimer = window.setTimeout(function () {
            closeToast(toast);
        }, remaining);
    }

    function bindToastAction(toast, callback, action) {
        if (typeof callback !== 'function' && !action) return;
        if (action) toast.dataset.sharedToastAction = action;
        else toast.dataset.sharedToastPersist = 'false';
        toast.classList.add('shared-toast--clickable');
        toast.setAttribute('role', 'button');
        toast.setAttribute('tabindex', '0');

        function runAction() {
            if (typeof callback === 'function') callback();
            else document.dispatchEvent(new CustomEvent('edge:toast-action', { detail: { action: action } }));
            closeToast(toast);
        }

        toast.addEventListener('click', runAction);
        toast.addEventListener('keydown', function (event) {
            if (event.target !== toast) return;
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                runAction();
            }
        });
    }

    window.showToast = function (message, type, options) {
        var safeType = ['success', 'error', 'warning', 'info', 'neutral'].includes(type) ? type : 'success';
        var settings = options || {};
        var requestedDuration = Number(settings.duration);
        var delay = Number.isFinite(requestedDuration) && requestedDuration >= 1000
            ? requestedDuration
            : (safeType === 'error' ? 8000 : 5000);
        var toast = createToast(message, safeType, delay);
        toast.dataset.sharedToastId = String(Date.now()) + '-' + Math.random().toString(36).slice(2);
        if (settings.mergeOnLogout === true) toast.dataset.sharedToastMergeOnLogout = 'true';
        bindToastAction(toast, settings.onClick, settings.action);

        var previousToast = document.querySelector('[data-shared-toast][data-dynamic-toast]');
        if (previousToast) {
            window.clearTimeout(previousToast._sharedToastTimer);
            clearPendingToast(previousToast.dataset.sharedToastId);
            previousToast.remove();
        }
        document.body.appendChild(toast);
        startToast(toast, delay);
        return toast;
    };

    document.addEventListener('DOMContentLoaded', function () {
        var existingToasts = document.querySelectorAll('[data-shared-toast]');
        if (existingToasts.length) {
            var pending = readPendingToast();
            var isLogout = new URLSearchParams(window.location.search).get('logout') === '1';
            var existingText = existingToasts[0].querySelector('span:not(.shared-toast__progress)');
            if (isLogout && pending?.mergeOnLogout && Number(pending.expiresAt) > Date.now() && existingText) {
                existingText.textContent = pending.message + ' ' + existingText.textContent;
            }
            clearPendingToast();
        } else {
            restorePendingToast();
        }

        document.querySelectorAll('[data-shared-toast]').forEach(function (toast) {
            var delay = toast.classList.contains('shared-toast--error') ? 8000 : 5000;
            if (toast.classList.contains('shared-toast--warning')) delay = 8000;
            if (toast.classList.contains('shared-toast--duration-3s')) delay = 3000;
            startToast(toast, delay);
        });
    });

    window.addEventListener('pagehide', function () {
        var toast = Array.from(document.querySelectorAll('[data-shared-toast]')).reverse().find(function (item) {
            return !item.classList.contains('is-hiding') && item.dataset.sharedToastPersist !== 'false';
        });
        if (!toast) return;

        var remaining = Number(toast.style.getPropertyValue('--shared-toast-duration').replace('ms', ''));
        var timerRemaining = toast._sharedToastTimer
            ? Math.max(0, Number(toast.dataset.sharedToastExpiresAt) - Date.now())
            : remaining;
        var message = toastMessage(toast);
        if (!message || timerRemaining <= 0) return;

        try {
            window.sessionStorage.setItem(storageKey, JSON.stringify({
                id: toast.dataset.sharedToastId,
                message: message,
                type: Array.from(toast.classList).find(function (name) { return name.indexOf('shared-toast--') === 0 && name !== 'shared-toast--clickable' && name !== 'shared-toast--duration-3s'; })?.replace('shared-toast--', '') || 'success',
                expiresAt: Number(toast.dataset.sharedToastExpiresAt),
                duration: Number(toast.dataset.sharedToastDuration) || timerRemaining,
                action: toast.dataset.sharedToastAction || '',
                mergeOnLogout: toast.dataset.sharedToastMergeOnLogout === 'true',
            }));
        } catch (error) {
            // Storage may be blocked by the browser.
        }
    });
})();
