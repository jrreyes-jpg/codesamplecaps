(function () {
    'use strict';
    var menu = document.getElementById('menu');
    var trigger = document.getElementById('trigger');
    var options = document.getElementById('options');
    var result = document.getElementById('result');
    var selected = '';
    try {
        window.SharedAddEntryMenu.init(menu, trigger, options, function (choice) { selected = choice; });
        trigger.click();
        if (options.hidden || trigger.getAttribute('aria-expanded') !== 'true') throw new Error('Menu did not open.');
        options.querySelector('[data-entry-choice="existing"]').click();
        if (!options.hidden || selected !== 'existing' || trigger.getAttribute('aria-expanded') !== 'false') throw new Error('Choice failed.');
        trigger.click();
        document.body.click();
        if (!options.hidden) throw new Error('Outside click failed.');
        trigger.click();
        menu.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        if (!options.hidden || document.activeElement !== trigger) throw new Error('Escape failed.');
        trigger.click();
        options.querySelector('[data-entry-choice="new"]').click();
        if (selected !== 'new') throw new Error('New choice failed.');
        result.textContent = 'PASS';
    } catch (error) {
        result.textContent = 'FAIL: ' + error.message;
    }
}());
