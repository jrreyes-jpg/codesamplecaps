document.addEventListener('DOMContentLoaded', function () {
    'use strict';
    var output = document.getElementById('result');
    var phaseKey = 'edge:test:asset-refresh-phase';
    var helperKey = 'edge:test:shared-draft-storage';
    try {
        var phase = sessionStorage.getItem(phaseKey) || 'start';
        var modal = document.querySelector('[data-add-asset-modal]');
        var name = document.getElementById('asset_name');
        var category = document.getElementById('asset_category');
        var quantity = document.getElementById('quantity');
        if (phase === 'start') {
            window.SharedFormDraft.save(helperKey, { value: 'local' });
            window.SharedFormDraft.save(helperKey, { value: 'session' }, { storage: 'session' });
            if (window.SharedFormDraft.read(helperKey).value !== 'local' || window.SharedFormDraft.read(helperKey, { storage: 'session' }).value !== 'session') throw new Error('Draft storage isolation failed.');
            window.SharedFormDraft.remove(helperKey);
            window.SharedFormDraft.remove(helperKey, { storage: 'session' });
            document.querySelector('[data-add-asset-open]').click();
            document.querySelector('[data-entry-choice="existing"]').click();
            name.value = 'Drill'; name.dispatchEvent(new Event('input', { bubbles: true }));
            category.value = 'tool'; category.dispatchEvent(new Event('change', { bubbles: true }));
            quantity.value = '0'; quantity.dispatchEvent(new Event('blur'));
            if (!quantity.classList.contains('is-invalid')) throw new Error('Invalid quantity was not marked.');
            sessionStorage.setItem(phaseKey, 'restore');
            location.reload();
        } else if (phase === 'restore') {
            if (modal.hidden || name.value !== 'Drill' || category.value !== 'tool' || quantity.value !== '0' || !quantity.classList.contains('is-invalid')) throw new Error('Draft or error not restored.');
            quantity.value = '2'; quantity.dispatchEvent(new Event('input', { bubbles: true }));
            if (quantity.classList.contains('is-invalid')) throw new Error('Corrected error did not clear.');
            name.value = ''; name.dispatchEvent(new Event('input', { bubbles: true }));
            category.value = ''; category.dispatchEvent(new Event('change', { bubbles: true }));
            quantity.value = ''; quantity.dispatchEvent(new Event('input', { bubbles: true }));
            sessionStorage.setItem(phaseKey, 'empty');
            location.reload();
        } else {
            if (!modal.hidden) throw new Error('Empty modal reopened.');
            sessionStorage.removeItem(phaseKey);
            output.textContent = 'PASS';
        }
    } catch (error) {
        sessionStorage.removeItem(phaseKey);
        output.textContent = 'FAIL: ' + error.message;
    }
});
