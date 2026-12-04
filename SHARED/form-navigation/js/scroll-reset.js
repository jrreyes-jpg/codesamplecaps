(function () {
    'use strict';

    window.edgeFormNavigation = window.edgeFormNavigation || {};
    const scrollBindings = new Map();

    window.edgeFormNavigation.resetTop = function (container) {
        if (container && typeof container.scrollTop === 'number') {
            container.scrollTop = 0;
            window.requestAnimationFrame(function () {
                container.scrollTop = 0;
            });
            return;
        }
        window.scrollTo({ top: 0, left: 0, behavior: 'auto' });
    };

    window.edgeFormNavigation.clearSaved = function (key) {
        const binding = scrollBindings.get(key);
        if (binding) binding.active = false;
        try { window.sessionStorage.removeItem(key); } catch (error) {}
    };

    window.edgeFormNavigation.bindRefreshRestore = function (container, key, restore) {
        if (!container || !key) return;
        const target = container;
        const restoreSaved = function () {
            if (!restore) return;
            try {
                const value = Number(window.sessionStorage.getItem(key));
                if (Number.isFinite(value) && value >= 0) target.scrollTop = value;
            } catch (error) {}
        };
        let binding = scrollBindings.get(key);
        if (!binding) {
            binding = { active: true, save: null };
            binding.save = function () {
                if (!binding.active) return;
                try { window.sessionStorage.setItem(key, String(target.scrollTop)); } catch (error) {}
            };
            scrollBindings.set(key, binding);
            target.addEventListener('scroll', binding.save, { passive: true });
            window.addEventListener('pagehide', binding.save);
        }
        binding.active = true;
        if (restore) {
            const restoreWhenReady = function () {
                window.requestAnimationFrame(function () {
                    window.requestAnimationFrame(restoreSaved);
                });
            };
            restoreWhenReady();
            window.addEventListener('load', restoreSaved, { once: true });
        }
    };
})();
