(function () {
    'use strict';

    function rows(scope) {
        return Array.from(scope?.querySelectorAll('[data-stock-in-row]') || []);
    }

    function updateRow(row) {
        const source = row?.querySelector('[data-stock-in-material]');
        const quantity = row?.querySelector('[data-stock-in-quantity]');
        const unitText = row?.querySelector('[data-stock-in-unit]');
        const feedback = row?.querySelector('[data-stock-limit-warning]');
        const option = source?.options[source.selectedIndex];
        const unit = option?.dataset.materialUnit || 'Unit';
        const wholeNumber = option?.dataset.wholeNumber === 'true';
        if (unitText) unitText.textContent = unit;
        if (quantity) {
            quantity.min = wholeNumber ? '1' : '0.01';
            quantity.step = wholeNumber ? '1' : '0.01';
        }
        if (feedback) {
            const current = Number(option?.dataset.currentStock || 0);
            const maximum = Number(option?.dataset.maximumStock || 0);
            const incoming = Number(quantity?.value || 0);
            const projected = current + incoming;
            feedback.textContent = maximum > 0 && incoming > 0 && projected > maximum
                ? 'Warning: projected stock is ' + projected.toLocaleString() + ' ' + unit + ', above the ' + maximum.toLocaleString() + ' maximum.'
                : '';
        }
    }

    function refreshRemoveButtons(scope) {
        const currentRows = rows(scope);
        currentRows.forEach(function (row) {
            const button = row.querySelector('[data-stock-in-row-remove]');
            if (!button) return;
            button.disabled = currentRows.length <= 1;
            button.hidden = currentRows.length <= 1;
        });
    }

    function rowHasValue(row) {
        return Boolean(row?.querySelector('[data-stock-in-material]')?.value)
            || String(row?.querySelector('[data-stock-in-quantity]')?.value || '').trim() !== '';
    }

    function removeRow(settings) {
        const row = settings?.row;
        const scope = settings?.scope;
        const button = settings?.button;
        if (!row || !scope || rows(scope).length <= 1) return;
        const remove = function () {
            row.remove();
            refreshRemoveButtons(scope);
            settings.afterRemove?.();
        };
        if (rowHasValue(row) && typeof settings.confirmRemove === 'function') {
            settings.confirmRemove(row, remove, button);
            return;
        }
        remove();
    }

    function validate(scope, showAll) {
        const currentRows = rows(scope);
        const used = new Map();
        currentRows.forEach(function (row) {
            const source = row.querySelector('[data-stock-in-material]');
            if (source?.value) used.set(source.value, (used.get(source.value) || 0) + 1);
        });

        let valid = currentRows.length > 0;
        currentRows.forEach(function (row) {
            const source = row.querySelector('[data-stock-in-material]');
            const quantity = row.querySelector('[data-stock-in-quantity]');
            const feedback = row.querySelector('[data-stock-limit-warning]');
            const option = source?.options[source.selectedIndex];
            const materialError = !source?.value
                ? 'Select a material.'
                : (option?.dataset.pendingVerification === 'true'
                    ? 'This material is pending Clerk verification.'
                    : (used.get(source.value) > 1 ? 'Do not add the same material twice.' : ''));
            source?.setCustomValidity(materialError);
            const materialErrorBox = row.querySelector('[data-stock-in-material-error]');
            const showMaterial = Boolean(showAll) || window.EdgeValidationTiming.shouldShow(source);
            if (materialErrorBox) {
                materialErrorBox.textContent = showMaterial ? materialError : '';
                materialErrorBox.hidden = !showMaterial || materialError === '';
            }
            row.querySelector('[data-material-combobox-input]')?.classList.toggle('shared-field-invalid', showMaterial && materialError !== '');

            const value = Number(quantity?.value || 0);
            let quantityError = '';
            if (!quantity?.value || !Number.isFinite(value) || value <= 0) quantityError = 'Enter a valid quantity greater than zero.';
            else if (value > Number(quantity.max)) quantityError = 'Quantity is above the allowed limit.';
            else if (option?.dataset.wholeNumber === 'true' && !Number.isInteger(value)) quantityError = 'Use a whole number for ' + (option.dataset.materialUnit || 'this unit') + '.';
            else if (option?.dataset.wholeNumber !== 'true' && quantity.validity.stepMismatch) quantityError = 'Use up to 2 decimal places.';
            quantity?.setCustomValidity(quantityError);
            const showQuantity = Boolean(showAll) || window.EdgeValidationTiming.shouldShow(quantity);
            row.querySelector('.material-quantity-control')?.classList.toggle('shared-field-invalid', showQuantity && quantityError !== '');
            if (quantityError !== '' && showQuantity) {
                if (feedback) feedback.textContent = quantityError;
            } else if (quantityError !== '' && feedback) {
                feedback.textContent = '';
            }
            valid = valid && materialError === '' && quantityError === '';
        });
        return valid;
    }

    function bind(settings) {
        const scope = settings?.scope;
        const container = settings?.container;
        const template = settings?.template;
        const addButton = settings?.addButton;
        const maximumRows = Number(settings?.maximumRows || 50);
        if (!scope || !container || !template || !addButton) return null;

        function changed() {
            rows(container).forEach(updateRow);
            refreshRemoveButtons(container);
            validate(container, false);
            addButton.disabled = rows(container).length >= maximumRows;
            if (typeof settings.onChange === 'function') settings.onChange();
        }

        rows(container).forEach(function (row) {
            window.EdgeMaterialSuggestions?.bind(row);
            bindValidationTiming(row);
            updateRow(row);
        });
        refreshRemoveButtons(container);

        addButton.addEventListener('click', function () {
            if (rows(container).length >= maximumRows) return;
            const fragment = template.content.cloneNode(true);
            const row = fragment.querySelector('[data-stock-in-row]');
            container.appendChild(fragment);
            window.EdgeMaterialSuggestions?.bind(row);
            bindValidationTiming(row);
            changed();
            row?.querySelector('[data-material-combobox-input]')?.focus();
        });
        function bindValidationTiming(row) {
            const source = row?.querySelector('[data-stock-in-material]');
            const input = row?.querySelector('[data-material-combobox-input]');
            const quantity = row?.querySelector('[data-stock-in-quantity]');
            window.EdgeValidationTiming.bind(quantity, changed);
            if (input && input.dataset.deliveryValidationBound !== 'true') {
                input.dataset.deliveryValidationBound = 'true';
                input.addEventListener('blur', function () {
                    window.EdgeValidationTiming.mark(source);
                    changed();
                });
            }
        }
        container.addEventListener('change', function (event) {
            if (event.target.matches('[data-stock-in-material]')) window.EdgeValidationTiming.mark(event.target);
            changed();
        });
        container.addEventListener('input', function (event) {
            updateRow(event.target.closest('[data-stock-in-row]'));
            validate(container, false);
            if (typeof settings.onChange === 'function') settings.onChange();
        });
        container.addEventListener('click', function (event) {
            const button = event.target.closest('[data-stock-in-row-remove]');
            if (!button || button.disabled) return;
            removeRow({
                row: button.closest('[data-stock-in-row]'),
                scope: container,
                button: button,
                confirmRemove: settings.confirmRemove,
                afterRemove: changed,
            });
        });

        changed();
        return { validate: function (showAll) { return validate(container, showAll); }, refresh: changed };
    }

    window.EdgeMaterialDeliveryRows = {
        bind: bind,
        updateRow: updateRow,
        refreshRemoveButtons: refreshRemoveButtons,
        validate: validate,
        rowHasValue: rowHasValue,
        removeRow: removeRow,
    };
}());
