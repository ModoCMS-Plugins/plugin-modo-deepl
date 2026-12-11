/* Modo DeepL – admin UI helpers. No external dependencies. */
(function () {
    'use strict';

    var l10n = window.ModoDeepLAdmin || {};

    document.addEventListener('click', function (event) {
        var target = event.target;
        if (!target || typeof target.closest !== 'function') {
            return;
        }

        var confirmTarget = target.closest('[data-confirm]');
        if (confirmTarget) {
            var message = confirmTarget.getAttribute('data-confirm') || l10n.confirm || '';
            if (message && !window.confirm(message)) {
                event.preventDefault();
                event.stopPropagation();
            }
            return;
        }

        var copyButton = target.closest('[data-copy]');
        if (copyButton) {
            var selector = copyButton.getAttribute('data-copy');
            var input = selector ? document.querySelector(selector) : null;
            if (!input) {
                return;
            }

            var value = input.value || '';
            var done = function () {
                var original = copyButton.textContent;
                copyButton.textContent = l10n.copied || 'Copied';
                window.setTimeout(function () {
                    copyButton.textContent = original;
                }, 1600);
            };

            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(value).then(done).catch(function () {
                    input.select();
                    try { document.execCommand('copy'); done(); } catch (e) { /* ignore */ }
                });
            } else {
                input.select();
                try {
                    document.execCommand('copy');
                    done();
                } catch (e) {
                    /* The field is selected, so the user can copy it manually. */
                }
            }
        }
    });

    document.addEventListener('change', function (event) {
        var target = event.target;
        if (!target || target.id !== 'mdl-select-all') {
            return;
        }

        var checked = !!target.checked;
        var rows = document.querySelectorAll('.mdl-row-check');
        for (var i = 0; i < rows.length; i++) {
            rows[i].checked = checked;
        }
    });

    document.addEventListener('change', function (event) {
        var target = event.target;
        if (!target || !target.classList || !target.classList.contains('mdl-row-check')) {
            return;
        }

        var all = document.getElementById('mdl-select-all');
        if (!all) {
            return;
        }

        var rows = document.querySelectorAll('.mdl-row-check');
        var checked = 0;
        for (var i = 0; i < rows.length; i++) {
            if (rows[i].checked) {
                checked++;
            }
        }

        all.checked = checked > 0 && checked === rows.length;
        all.indeterminate = checked > 0 && checked < rows.length;
    });
})();
