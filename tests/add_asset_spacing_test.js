document.addEventListener('DOMContentLoaded', function () {
    'use strict';
    var output = document.getElementById('result');
    try {
        document.querySelector('[data-add-asset-open]').click();
        document.querySelector('[data-entry-choice="new"]').click();
        var form = document.getElementById('addAssetForm');
        var before = form.getBoundingClientRect().height;
        form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        var after = form.getBoundingClientRect().height;
        if (!document.getElementById('asset_name').classList.contains('is-invalid') || !document.getElementById('asset_category').classList.contains('is-invalid')) throw new Error('Errors missing.');
        if (Math.abs(before - after) > 1) throw new Error('Form height changed: ' + before + ' to ' + after);
        output.textContent = 'PASS';
    } catch (error) {
        output.textContent = 'FAIL: ' + error.message;
    }
});
