(function () {
    'use strict';

    const touched = new WeakSet();
    const bound = new WeakSet();

    function mark(field) {
        if (field) touched.add(field);
    }

    function bind(field, onBlur) {
        if (!field || bound.has(field)) return;
        bound.add(field);
        field.addEventListener('blur', function () {
            mark(field);
            if (typeof onBlur === 'function') onBlur(field);
        });
    }

    function shouldShow(field) {
        return Boolean(field && touched.has(field));
    }

    function clear(field) {
        if (field) touched.delete(field);
    }

    window.EdgeValidationTiming = Object.freeze({ bind, mark, shouldShow, clear });
})();
