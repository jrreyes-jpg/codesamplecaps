(function () {
    'use strict';

    const touched = new WeakSet();
    const bound = new WeakSet();

    function mark(field) {
        if (field) touched.add(field);
    }

    function bind(field) {
        if (!field || bound.has(field)) return;
        bound.add(field);
        field.addEventListener('blur', function () { mark(field); });
    }

    function shouldShow(field) {
        return Boolean(field && touched.has(field));
    }

    window.EdgeValidationTiming = Object.freeze({ bind, mark, shouldShow });
})();
