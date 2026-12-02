(function () {
    'use strict';

    const timers = new WeakMap();

    function clearTimer(element) {
        const timer = timers.get(element);
        if (timer) window.clearTimeout(timer);
        timers.delete(element);
    }

    function hide(element) {
        if (!element) return;
        clearTimer(element);
        element.hidden = true;
        element.textContent = '';
    }

    function show(element, message, className, duration) {
        if (!element) return;
        clearTimer(element);
        element.className = className;
        element.textContent = message;
        element.hidden = false;
        if (duration > 0) {
            timers.set(element, window.setTimeout(function () { hide(element); }, duration));
        }
    }

    window.EdgeInlineFeedback = Object.freeze({ show, hide });
})();
