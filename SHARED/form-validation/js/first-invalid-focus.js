/* Simple shared focus para makita agad ang unang maling field. */
(function () {
    'use strict';

    const focus = function (field) {
        if (!field) return null;
        field.scrollIntoView({ behavior: 'smooth', block: 'center' });
        window.setTimeout(function () {
            field.focus({ preventScroll: true });
        }, 180);
        return field;
    };

    const resolveVisibleField = function (field) {
        const selector = field?.dataset.invalidFocusTarget;
        if (!selector) return field;
        return field.closest('[data-invalid-focus-scope]')?.querySelector(selector) || field;
    };

    const focusFirstInvalid = function (form) {
        return focus(resolveVisibleField(form?.querySelector(':invalid:not(:disabled)')));
    };

    window.EdgeFormValidation = Object.freeze({
        ...(window.EdgeFormValidation || {}),
        focus,
        focusFirstInvalid,
    });
}());
