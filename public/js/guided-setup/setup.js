/*
 * Guided setup: every action is a normal form. This only submits it in place, swaps the panel, and refreshes
 * while a website or file is being read.
 */
(function () {
    'use strict';

    var panel = document.getElementById('setup-panel');

    if (!panel || !window.fetch || !window.DOMParser) {
        return;
    }

    var busy = false;
    var timer = null;

    function swap(html, keepInput) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var source = doc.getElementById('setup-panel') || doc.body;
        var typed = panel.querySelector('#gs-text');
        var draft = typed ? typed.value : '';
        var focused = document.activeElement === typed;
        var open = Array.prototype.map.call(panel.querySelectorAll('details[open][data-keep]'), function (d) {
            return d.getAttribute('data-keep');
        });

        panel.innerHTML = source.innerHTML;

        open.forEach(function (key) {
            var again = panel.querySelector('details[data-keep="' + key + '"]');

            if (again) {
                again.open = true;
            }
        });

        var input = panel.querySelector('#gs-text');

        if (input) {
            if (keepInput) {
                input.value = draft;
            }

            if (focused) {
                input.focus();
            }
        }

        ready();
    }

    function ready() {
        var chat = panel.querySelector('[data-chat]');

        if (chat) {
            chat.scrollTop = chat.scrollHeight;
        }

        var zone = panel.querySelector('[data-guess-timezone]');

        if (zone && !zone.value && window.Intl) {
            zone.value = Intl.DateTimeFormat().resolvedOptions().timeZone || '';
        }

        clearTimeout(timer);

        if (panel.querySelector('[data-working="1"]')) {
            timer = setTimeout(poll, 3000);
        }
    }

    function poll() {
        var active = document.activeElement;
        // Never replace a field somebody is filling in (the chat box is preserved separately).
        var editing = active && panel.contains(active) && active.id !== 'gs-text' && /^(INPUT|TEXTAREA|SELECT)$/.test(active.tagName);

        if (busy || editing) {
            timer = setTimeout(poll, 3000);

            return;
        }

        fetch(panel.getAttribute('data-panel-url'), { credentials: 'same-origin', headers: { 'X-Setup-Partial': '1' } })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error(String(response.status));
                }

                return response.text();
            })
            .then(function (html) { swap(html, true); })
            .catch(function () { timer = setTimeout(poll, 8000); });
    }

    panel.addEventListener('submit', function (event) {
        var form = event.target;

        if (!form.hasAttribute('data-setup-form')) {
            return;
        }

        event.preventDefault();

        if (busy) {
            return;
        }

        busy = true;
        var button = form.querySelector('button:not([type="button"])');

        if (button) {
            button.disabled = true;
        }

        var keep = !form.hasAttribute('data-chat-form');

        fetch(form.action, {
            method: 'POST',
            body: new FormData(form),
            credentials: 'same-origin',
            headers: { 'X-Setup-Partial': '1' }
        })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error(String(response.status));
                }

                return response.text();
            })
            .then(function (html) { swap(html, keep); })
            .catch(function () {
                // Session expired, rate limit or network: let the browser submit it and show what the server says.
                HTMLFormElement.prototype.submit.call(form);
            })
            .then(function () {
                busy = false;

                if (button) {
                    button.disabled = false;
                }
            });
    });

    ready();
}());
