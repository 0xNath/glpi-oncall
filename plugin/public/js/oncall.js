/**
 * glpi-oncall - Strict-CSP client controller for Schedule & Config views.
 * Zero inline scripts or event handlers; binds strictly via data-* attributes.
 */
(function () {
    'use strict';

    function initCopyHandover() {
        var copyButtons = document.querySelectorAll('[data-oncall-action="copy-handover"]');
        var sourceEl = document.querySelector('[data-oncall-handover-source]');
        if (!copyButtons.length || !sourceEl) {
            return;
        }

        copyButtons.forEach(function (btn) {
            btn.addEventListener('click', function () {
                var markdown = sourceEl.textContent || '';
                if (!markdown) {
                    return;
                }

                var onCopied = function () {
                    var labelEl = btn.querySelector('[data-oncall-copy-label]');
                    if (labelEl) {
                        var original = labelEl.getAttribute('data-original-label') || labelEl.textContent;
                        labelEl.setAttribute('data-original-label', original);
                        labelEl.textContent = 'Copied!';
                        window.setTimeout(function () {
                            labelEl.textContent = original;
                        }, 2000);
                    }
                };

                if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
                    navigator.clipboard.writeText(markdown).then(onCopied).catch(function () {
                        fallbackCopy(markdown, onCopied);
                    });
                } else {
                    fallbackCopy(markdown, onCopied);
                }
            });
        });
    }

    function fallbackCopy(text, callback) {
        var textarea = document.createElement('textarea');
        textarea.value = text;
        textarea.setAttribute('readonly', 'readonly');
        textarea.className = 'visually-hidden';
        document.body.appendChild(textarea);
        textarea.select();
        try {
            document.execCommand('copy');
            if (typeof callback === 'function') {
                callback();
            }
        } catch (_err) {
            // Fail-open if clipboard is restricted
        }
        document.body.removeChild(textarea);
    }

    function initTimelineFilter() {
        var filterInput = document.querySelector('[data-oncall-filter="timeline"]');
        var rows = document.querySelectorAll('[data-oncall-timeline-row]');
        if (!filterInput || !rows.length) {
            return;
        }

        filterInput.addEventListener('input', function () {
            var query = (filterInput.value || '').trim().toLowerCase();
            rows.forEach(function (row) {
                var haystack = (row.getAttribute('data-oncall-search') || '').toLowerCase();
                var matches = query === '' || haystack.indexOf(query) !== -1;
                row.classList.toggle('d-none', !matches);
            });
        });
    }

    function initHandoverToggle() {
        var toggleBtn = document.querySelector('[data-oncall-action="toggle-handover"]');
        var panel = document.querySelector('[data-oncall-handover-panel]');
        if (!toggleBtn || !panel) {
            return;
        }

        toggleBtn.addEventListener('click', function () {
            var hidden = panel.classList.toggle('d-none');
            toggleBtn.setAttribute('aria-expanded', hidden ? 'false' : 'true');
        });
    }

    function initConfigSecretHints() {
        var clearCheckboxes = document.querySelectorAll('[data-oncall-clear-secret]');
        clearCheckboxes.forEach(function (checkbox) {
            checkbox.addEventListener('change', function () {
                var targetName = checkbox.getAttribute('data-oncall-clear-secret');
                if (!targetName) {
                    return;
                }
                var input = document.querySelector('input[name="' + targetName + '"]');
                if (input) {
                    input.disabled = checkbox.checked;
                    if (checkbox.checked) {
                        input.value = '';
                    }
                }
            });
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        initCopyHandover();
        initTimelineFilter();
        initHandoverToggle();
        initConfigSecretHints();
    });
})();
