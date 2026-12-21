(function () {
    'use strict';

    function range() {
        const parts = new Intl.DateTimeFormat('en-CA', {
            timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit',
            day: '2-digit', hour: '2-digit', hourCycle: 'h23'
        }).formatToParts(new Date()).reduce(function (result, part) {
            if (part.type !== 'literal') result[part.type] = part.value;
            return result;
        }, {});
        const today = parts.year + '-' + parts.month + '-' + parts.day;
        function addDays(days) {
            const values = today.split('-').map(Number);
            return new Date(Date.UTC(values[0], values[1] - 1, values[2] + days)).toISOString().slice(0, 10);
        }
        const min = Number(parts.hour) >= 17 ? addDays(1) : today;
        const max = addDays(30);
        return { min: min, max: max };
    }

    function sync(input) {
        if (!input) return;
        const dates = range();
        const min = dates.min;
        const max = dates.max;
        if (input.min !== min) input.min = min;
        if (input.max !== max) input.max = max;
    }

    function state(input, dates) {
        if (input.validity.badInput) return 'invalid';
        if (!input.value) return 'missing';
        const limits = dates || input;
        return input.value < limits.min || input.value > limits.max ? 'range' : 'valid';
    }

    window.EdgeInspectionDate = { sync: sync, state: state, range: range };
}());
