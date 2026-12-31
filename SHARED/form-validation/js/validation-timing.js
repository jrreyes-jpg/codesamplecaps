(function () {
    'use strict';

    const touched = new WeakSet();
    const bound = new WeakSet();
    const edited = new WeakSet();
    const trackedForms = new WeakSet();

    function trackEdits(form) {
        if (!form || trackedForms.has(form)) return;
        trackedForms.add(form);
        ['input', 'change'].forEach(function (eventName) {
            form.addEventListener(eventName, function (event) {
                if (event.isTrusted && event.target?.matches('input, select, textarea')) edited.add(event.target);
            });
        });
    }

    function shouldValidateOnBlur(field, emptyValue = '') {
        if (!field || field.disabled) return false;
        const value = String(field.value || '').trim();
        return edited.has(field)
            || (value !== '' && value !== emptyValue)
            || Boolean(field.validity?.badInput)
            || field.classList.contains('is-invalid')
            || field.classList.contains('is-invalid-live');
    }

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
        if (field) {
            touched.delete(field);
            edited.delete(field);
        }
    }

    function resetFormFeedback(form) {
        if (!form) return;
        form.querySelectorAll('input, select, textarea').forEach(function (field) {
            clear(field);
            delete field.dataset.touched;
            field.setCustomValidity('');
            field.classList.remove(
                'is-invalid', 'is-invalid-live', 'is-valid', 'is-valid-live',
                'is-unverified', 'is-unverified-live'
            );
            field.removeAttribute('aria-invalid');
        });
        form.querySelectorAll('.field-error, .walk-in-field-error').forEach(function (error) {
            error.textContent = '';
            error.classList.remove('is-visible', 'is-warning', 'is-info', 'is-success');
        });
    }

    window.EdgeValidationTiming = Object.freeze({ bind, mark, shouldShow, clear, resetFormFeedback, trackEdits, shouldValidateOnBlur });
})();
