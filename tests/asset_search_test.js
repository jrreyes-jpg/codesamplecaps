(function () {
    'use strict';
    var rows = document.getElementById('assetSearchRows');
    for (var i = 1; i <= 10; i += 1) {
        var row = document.createElement('tr');
        row.className = 'asset-table-row';
        row.dataset.assetStatus = i === 10 ? 'maintenance' : 'available';
        row.dataset.assetSearchText = 'asset ' + i + ' code-' + i;
        row.textContent = 'Asset ' + i;
        rows.insertBefore(row, rows.lastElementChild);
    }
    window.addEventListener('load', function () {
        var output = document.getElementById('result');
        var input = document.querySelector('[data-asset-search]');
        var clear = document.querySelector('[data-shared-list-clear]');
        var allRows = Array.from(document.querySelectorAll('.asset-table-row'));
        function check(value, message) { if (!value) throw new Error(message); }
        function fail(error) { output.textContent = 'FAIL: ' + error.message; }
        try {
            check(allRows.filter(function (row) { return !row.hidden; }).length === 8, 'First page failed.');
            document.querySelector('[data-filter="available"]').click();
            input.value = 'code-10';
            input.dispatchEvent(new Event('input', { bubbles: true }));
            setTimeout(function () {
                try {
                    check(!document.querySelector('.asset-filter-empty').hidden, 'Status filter was ignored.');
                    document.querySelector('[data-filter="all"]').click();
                    check(!allRows[9].hidden, 'Code search failed.');
                    clear.click();
                    setTimeout(function () {
                        try {
                            check(input.value === '' && clear.hidden, 'Clear failed.');
                            check(allRows.filter(function (row) { return !row.hidden; }).length === 8, 'Pagination did not reset.');
                            output.textContent = 'PASS';
                        } catch (error) { fail(error); }
                    }, 350);
                } catch (error) { fail(error); }
            }, 350);
        } catch (error) { fail(error); }
    });
}());
