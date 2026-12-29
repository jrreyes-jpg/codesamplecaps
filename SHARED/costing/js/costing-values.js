(function () {
    'use strict';

    window.SharedCostingValues = Object.freeze({
        raw: function (value) {
            return String(value ?? '').replace(/,/g, '').trim();
        },
        formatMoneyField: function (field) {
            if (!field) return;
            const raw = String(field.value).replace(/,/g, '').trim();
            if (raw === '' || !/^(?:0|[1-9]\d*)(?:\.\d{1,2})?$/.test(raw)) return;
            field.value = new Intl.NumberFormat('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number(raw));
        },
        formatQuantityField: function (field) {
            if (!field) return;
            const raw = String(field.value).replace(/,/g, '').trim();
            if (!/^\d+(?:\.\d{1,2})?$/.test(raw)) return;
            field.value = new Intl.NumberFormat('en-PH', { maximumFractionDigits: 2 }).format(Number(raw));
        },
        formatWhileTyping: function (field, options = {}) {
            if (!field) return false;
            const originalValue = field.value;
            const originalCursor = field.selectionStart ?? originalValue.length;
            const logicalCursor = originalValue.slice(0, originalCursor).replace(/,/g, '').length;
            let cleanValue = originalValue.replace(/,/g, '').replace(options.wholeOnly ? /\D/g : /[^\d.]/g, '');
            if (options.maxRawLength) cleanValue = cleanValue.slice(0, options.maxRawLength);
            const parts = cleanValue.split('.');
            const whole = parts.shift() || '';
            const decimal = parts.join('').slice(0, 2);
            const hasDecimalPoint = cleanValue.includes('.');
            const normalizedWhole = whole === '' && hasDecimalPoint ? '0' : whole;
            const normalizedRaw = `${normalizedWhole}${hasDecimalPoint ? `.${decimal}` : ''}`;
            const formattedWhole = normalizedWhole.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
            const formattedValue = `${formattedWhole}${hasDecimalPoint ? `.${decimal}` : ''}`;
            field.value = formattedValue;
            let nextCursor = 0;
            let logicalCount = 0;
            while (nextCursor < formattedValue.length && logicalCount < logicalCursor) {
                if (formattedValue[nextCursor] !== ',') logicalCount += 1;
                nextCursor += 1;
            }
            field.setSelectionRange(nextCursor, nextCursor);
            return originalValue.replace(/,/g, '') !== normalizedRaw;
        },
        editableUnitCost: function (value) {
            const text = String(value ?? '').trim();
            if (text === '' || !Number.isFinite(Number(text)) || Number(text) === 0) {
                return '';
            }

            return text;
        },
    });
})();
