document.addEventListener('DOMContentLoaded', function () {
    'use strict';
    var output = document.getElementById('result');
    try {
        var opener = document.querySelector('[data-add-asset-open]');
        var modal = document.querySelector('[data-add-asset-modal]');
        var type = document.getElementById('asset_entry_type');
        var quantity = document.getElementById('quantity');
        opener.click();
        document.querySelector('[data-entry-choice="new"]').click();
        if (modal.hidden || type.value !== 'new' || !quantity.disabled) throw new Error('New asset flow failed.');
        document.querySelector('[data-add-asset-close]').click();
        opener.click();
        document.querySelector('[data-entry-choice="existing"]').click();
        if (modal.hidden || type.value !== 'existing' || quantity.disabled || !quantity.required) throw new Error('Existing asset flow failed.');
        var event = new Event('submit', { bubbles: true, cancelable: true });
        document.getElementById('addAssetForm').dispatchEvent(event);
        if (!event.defaultPrevented || !document.getElementById('asset_name').classList.contains('is-invalid')) throw new Error('Required name validation failed.');
        output.textContent = 'PASS';
    } catch (error) {
        output.textContent = 'FAIL: ' + error.message;
    }
});
