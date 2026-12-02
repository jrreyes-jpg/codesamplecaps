(function () {
    'use strict';

    const controllers = new WeakMap();

    function create(options) {
        const form = options?.form;
        if (!(form instanceof HTMLFormElement)) return null;
        if (controllers.has(form)) return controllers.get(form);

        const fields = {
            receipt_no: form.elements.receipt_no,
            supplier_name: form.elements.supplier_name,
            delivery_date: form.elements.delivery_date,
            remarks: form.elements.remarks,
        };
        let duplicateValue = '';
        let timer = 0;
        let requestId = 0;

        function shouldShow(field) {
            return Boolean(options.submitAttempted?.()) || window.EdgeValidationTiming.shouldShow(field);
        }

        function errorBox(name) {
            return form.querySelector('[data-delivery-receipt-error="' + name + '"], [data-stock-in-error="' + name + '"]');
        }

        function show(field, message) {
            const visible = shouldShow(field);
            const invalid = visible && message !== '';
            const valid = visible && message === '' && String(field.value || '').trim() !== '';
            field.classList.toggle('shared-field-invalid', invalid);
            field.classList.toggle('shared-field-valid', valid);
            field.setAttribute('aria-invalid', invalid ? 'true' : 'false');
            const box = errorBox(field.name);
            if (box) {
                box.textContent = invalid ? message : '';
                box.hidden = !invalid;
            }
        }

        function validate() {
            const receipt = fields.receipt_no;
            const supplier = fields.supplier_name;
            const date = fields.delivery_date;
            const notes = fields.remarks;
            const receiptValue = receipt.value.trim();
            const supplierValue = supplier.value.trim();
            let receiptError = '';
            let supplierError = '';
            let dateError = '';

            if (receiptValue === '') receiptError = 'Enter the DR number.';
            else if (window.EdgeFormValidation.countNonSpaceCharacters(receiptValue) < 3) receiptError = 'Enter at least 3 characters.';
            else if (!/^[\p{L}\p{N}/-]+$/u.test(receiptValue) || !/[\p{L}\p{N}]/u.test(receiptValue)) receiptError = 'Use letters, numbers, dash, and slash only.';
            else if (receiptValue.toLocaleLowerCase() === duplicateValue) receiptError = 'This DR number already exists.';

            if (supplierValue === '') supplierError = 'Enter the supplier name.';
            else if (window.EdgeFormValidation.countNonSpaceCharacters(supplierValue) < 2) supplierError = 'Enter at least 2 characters.';
            else if (!/^[\p{L}\p{N} &.,-]+$/u.test(supplierValue) || !/[\p{L}\p{N}]/u.test(supplierValue)) supplierError = 'Include a letter or number. Spaces, &, period, dash, and comma are allowed.';

            if (date.value === '') dateError = 'Choose the delivery date.';
            else if ((date.min && date.value < date.min) || (date.max && date.value > date.max)) dateError = 'Choose a valid delivery date.';

            const notesError = /\p{C}/u.test(notes.value) ? 'Enter valid note text only.' : '';
            [[receipt, receiptError], [supplier, supplierError], [date, dateError], [notes, notesError]].forEach(function (entry) {
                entry[0].setCustomValidity(entry[1]);
                show(entry[0], entry[1]);
            });
            return !receiptError && !supplierError && !dateError && !notesError;
        }

        function checkDuplicate(runNow) {
            window.clearTimeout(timer);
            const value = fields.receipt_no.value.trim();
            duplicateValue = '';
            validate();
            options.onChange?.();
            if (window.EdgeFormValidation.countNonSpaceCharacters(value) < 3 || !/^[\p{L}\p{N}/-]+$/u.test(value)) return;
            const currentRequest = ++requestId;
            const run = function () {
                const query = new URLSearchParams({ receipt_no: value });
                if (options.originalReceiptNo) query.set('exclude_receipt_no', options.originalReceiptNo);
                fetch(options.endpoint + '?' + query.toString(), {
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                })
                    .then(function (response) { return response.ok ? response.json() : Promise.reject(); })
                    .then(function (result) {
                        if (currentRequest !== requestId || fields.receipt_no.value.trim() !== value) return;
                        duplicateValue = result.exists ? value.toLocaleLowerCase() : '';
                        if (result.exists) window.EdgeValidationTiming.mark(fields.receipt_no);
                        validate();
                        options.onChange?.();
                    })
                    .catch(function () {
                        // Server validation pa rin ang huling proteksyon.
                    });
            };
            if (runNow) run();
            else timer = window.setTimeout(run, 300);
        }

        Object.values(fields).forEach(function (field) {
            window.EdgeValidationTiming.bind(field, function () {
                validate();
                options.onChange?.();
            });
        });
        fields.receipt_no.addEventListener('input', function () { checkDuplicate(false); });
        fields.receipt_no.addEventListener('blur', function () { checkDuplicate(true); });

        const controller = { validate: validate, checkDuplicate: checkDuplicate };
        controllers.set(form, controller);
        return controller;
    }

    window.EdgeDeliveryReceiptValidation = { create: create };
}());
