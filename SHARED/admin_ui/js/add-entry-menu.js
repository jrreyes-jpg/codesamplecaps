// Shared menu para sa pagpili ng bagong o existing na record.
(function () {
    'use strict';

    window.SharedAddEntryMenu = {
        init: function (menu, trigger, options, onSelect) {
            if (!menu || !trigger || !options) return;

            function close(restoreFocus) {
                options.hidden = true;
                trigger.setAttribute('aria-expanded', 'false');
                if (restoreFocus) trigger.focus();
            }

            trigger.addEventListener('click', function () {
                var opening = options.hidden;
                options.hidden = !opening;
                trigger.setAttribute('aria-expanded', opening ? 'true' : 'false');
                if (opening) options.querySelector('button')?.focus();
            });

            options.querySelectorAll('[data-entry-choice]').forEach(function (button) {
                button.addEventListener('click', function () {
                    close(false);
                    onSelect(button.getAttribute('data-entry-choice'), trigger);
                });
            });

            document.addEventListener('click', function (event) {
                if (!options.hidden && !menu.contains(event.target)) close(false);
            });
            menu.addEventListener('keydown', function (event) {
                if (event.key === 'Escape' && !options.hidden) {
                    event.preventDefault();
                    close(true);
                }
            });
        }
    };
}());
