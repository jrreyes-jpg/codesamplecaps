(function () {
    'use strict';

    const normalize = function (value) {
        return String(value || '').trim().replace(/\s+/g, ' ').toLocaleLowerCase();
    };

    const close = function (component) {
        const list = component?.querySelector('[data-text-suggestion-list]');
        if (list) list.hidden = true;
    };

    const render = function (component, showAll) {
        const input = component.querySelector('[data-text-suggestion-input]');
        const source = component.querySelector('[data-text-suggestion-source]');
        const list = component.querySelector('[data-text-suggestion-list]');
        if (!input || !source || !list) return;
        const query = showAll ? '' : normalize(input.value);
        const matches = Array.from(source.options).filter(function (option) {
            return option.value !== '' && (query === '' || normalize(option.value).includes(query));
        }).slice(0, 8);
        list.replaceChildren();
        if (matches.length === 0) {
            const empty = document.createElement('span');
            empty.className = 'shared-text-suggestion__empty';
            empty.textContent = 'No matching supplier.';
            list.appendChild(empty);
        } else {
            matches.forEach(function (option) {
                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = option.value;
                button.addEventListener('click', function () {
                    input.value = option.value;
                    close(component);
                    input.dispatchEvent(new Event('input', { bubbles: true }));
                    input.dispatchEvent(new Event('change', { bubbles: true }));
                    input.focus();
                });
                list.appendChild(button);
            });
        }
        list.hidden = false;
    };

    const bind = function (component) {
        if (!component || component.dataset.textSuggestionBound === 'true') return;
        component.dataset.textSuggestionBound = 'true';
        const input = component.querySelector('[data-text-suggestion-input]');
        const toggle = component.querySelector('[data-text-suggestion-toggle]');
        input?.addEventListener('input', function () { render(component, false); });
        input?.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') close(component);
        });
        toggle?.addEventListener('click', function () {
            const list = component.querySelector('[data-text-suggestion-list]');
            if (list && !list.hidden) return close(component);
            input?.focus();
            render(component, true);
        });
    };

    document.querySelectorAll('[data-text-suggestion]').forEach(bind);

    document.addEventListener('click', function (event) {
        document.querySelectorAll('[data-text-suggestion]').forEach(function (component) {
            if (!component.contains(event.target)) close(component);
        });
    });

    window.EdgeTextSuggestions = { bind: bind };
}());
