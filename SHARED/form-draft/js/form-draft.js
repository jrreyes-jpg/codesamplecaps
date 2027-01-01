(function () {
    'use strict';

    function storageFor(options) {
        return options?.storage === 'session' ? window.sessionStorage : window.localStorage;
    }

    window.SharedFormDraft = {
        read: function (key, options) {
            if (!key) return null;
            const settings = options || {};
            try {
                const storage = storageFor(settings);
                const raw = storage.getItem(key);
                if (!raw) return null;
                const draft = JSON.parse(raw);
                const savedAt = Number(draft?.saved_at || 0);
                const lifetime = Number(settings.lifetime || 0);
                const expired = lifetime > 0 && (!Number.isFinite(savedAt) || Date.now() - savedAt > lifetime);
                if (expired || (settings.validate && !settings.validate(draft))) {
                    storage.removeItem(key);
                    return null;
                }
                return draft;
            } catch (error) {
                return null;
            }
        },
        save: function (key, draft, options) {
            if (!key || !draft) return false;
            try {
                storageFor(options).setItem(key, JSON.stringify(draft));
                return true;
            } catch (error) {
                return false;
            }
        },
        remove: function (key, options) {
            if (!key) return;
            try {
                storageFor(options).removeItem(key);
            } catch (error) {
                // Tuloy lang kapag hindi available ang browser storage.
            }
        },
    };
}());
