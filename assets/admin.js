(function () {
    'use strict';

    var data = window.asgwData || {};
    var root = document.querySelector('.asgw');
    if (!root) {
        return;
    }

    // ── Tabs ────────────────────────────────────────────────────────────────
    var tabs = root.querySelectorAll('.asgw-tabs .nav-tab');
    var panels = root.querySelectorAll('.asgw-panel');
    var savebar = root.querySelector('.asgw-savebar');

    function showTab(name) {
        var found = false;
        tabs.forEach(function (tab) {
            var active = tab.getAttribute('data-tab') === name;
            tab.classList.toggle('nav-tab-active', active);
            found = found || active;
        });
        if (!found) {
            name = 'connection';
            tabs[0].classList.add('nav-tab-active');
        }
        panels.forEach(function (panel) {
            panel.classList.toggle('is-active', panel.getAttribute('data-panel') === name);
        });
        if (savebar) {
            savebar.classList.toggle('is-hidden', name === 'test');
        }
        // Return to the same tab after "Save settings"
        var referer = root.querySelector('input[name="_wp_http_referer"]');
        if (referer) {
            referer.value = referer.value.split('#')[0] + '#' + name;
        }
    }

    tabs.forEach(function (tab) {
        tab.addEventListener('click', function (event) {
            event.preventDefault();
            var name = tab.getAttribute('data-tab');
            history.replaceState(null, '', '#' + name);
            showTab(name);
        });
    });
    showTab(location.hash.replace('#', '') || 'connection');

    // ── API key: show / hide ─────────────────────────────────────────────────
    var keyInput = root.querySelector('#asgw_api_key');
    var toggleKey = root.querySelector('.asgw-toggle-key');
    if (keyInput && toggleKey) {
        toggleKey.addEventListener('click', function () {
            var hidden = keyInput.type === 'password';
            keyInput.type = hidden ? 'text' : 'password';
            toggleKey.textContent = hidden ? 'Hide' : 'Show';
        });
    }

    // ── Connection status ────────────────────────────────────────────────────
    var pill = root.querySelector('.asgw-connection');
    var pillText = root.querySelector('.asgw-connection-text');
    var checkButton = root.querySelector('.asgw-check');

    function setConnection(result) {
        pill.setAttribute('data-state', result.state);
        pillText.textContent = result.state === 'checking' ? 'Checking connection…' : result.message;
    }

    function checkConnection(useTypedKey) {
        setConnection({ state: 'checking' });
        var body = new URLSearchParams();
        body.append('action', 'asgw_check');
        body.append('_ajax_nonce', data.nonce);
        if (useTypedKey && keyInput) {
            body.append('api_key', keyInput.value);
        }
        fetch(data.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (response) { return response.json(); })
            .then(function (json) {
                setConnection(json && json.success ? json.data : { state: 'error', message: 'Connection check failed.' });
            })
            .catch(function () {
                setConnection({ state: 'error', message: 'Connection check failed.' });
            });
    }

    if (checkButton) {
        checkButton.addEventListener('click', function () {
            checkConnection(true);
        });
    }
    if (data.cached) {
        setConnection(data.cached);
    } else {
        checkConnection(false);
    }

    // ── Switch cards ─────────────────────────────────────────────────────────
    root.querySelectorAll('.asgw-toggle-card').forEach(function (card) {
        var input = card.querySelector('.asgw-card-head .asgw-switch input');
        if (!input) {
            return;
        }
        input.addEventListener('change', function () {
            card.classList.toggle('is-off', !input.checked);
        });
    });

    // ── SMS preview + length counter ─────────────────────────────────────────
    var GSM = '@£$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !"#¤%&\'()*+,-./0123456789:;<=>?' +
        '¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà';
    var GSM_EXT = '^{}\\[~]|€';

    function smsInfo(text) {
        var gsm = true;
        var units = 0;
        for (var i = 0; i < text.length; i++) {
            var ch = text.charAt(i);
            if (GSM.indexOf(ch) !== -1) {
                units += 1;
            } else if (GSM_EXT.indexOf(ch) !== -1) {
                units += 2;
            } else {
                gsm = false;
                break;
            }
        }
        if (!gsm) {
            units = Array.from(text).length;
        }
        var single = gsm ? 160 : 70;
        var multi = gsm ? 153 : 67;
        var parts = units === 0 ? 0 : (units <= single ? 1 : Math.ceil(units / multi));
        return { units: units, parts: parts, gsm: gsm };
    }

    function fill(template) {
        var sample = data.sample || {};
        return template.replace(/\{[a-z_]+\}/g, function (tag) {
            return Object.prototype.hasOwnProperty.call(sample, tag) ? sample[tag] : tag;
        });
    }

    function update(textarea) {
        var editor = textarea.closest('.asgw-editor');
        var text = fill(textarea.value);
        var info = smsInfo(text);
        editor.querySelector('.asgw-bubble').textContent = text;
        var counter = editor.querySelector('.asgw-counter');
        counter.textContent = info.units + ' characters · ' + info.parts + ' SMS' +
            (info.gsm ? '' : ' · special characters (70 per SMS)') + ' · example values';
        counter.classList.toggle('is-long', info.parts > 1);
    }

    var lastTextarea = null;
    root.querySelectorAll('.asgw-template').forEach(function (textarea) {
        textarea.addEventListener('input', function () { update(textarea); });
        textarea.addEventListener('focus', function () { lastTextarea = textarea; });
        update(textarea);
    });

    // ── Placeholder chips ────────────────────────────────────────────────────
    root.querySelectorAll('.asgw-chip').forEach(function (chip) {
        // Keep the textarea focus and caret position while clicking a chip
        chip.addEventListener('mousedown', function (event) { event.preventDefault(); });
        chip.addEventListener('click', function () {
            var textarea = lastTextarea;
            if (!textarea || textarea.offsetParent === null) {
                textarea = Array.prototype.find.call(root.querySelectorAll('.asgw-template'), function (t) {
                    return t.offsetParent !== null;
                });
            }
            if (!textarea) {
                return;
            }
            var tag = chip.getAttribute('data-tag');
            var start = textarea.selectionStart;
            var end = textarea.selectionEnd;
            textarea.value = textarea.value.slice(0, start) + tag + textarea.value.slice(end);
            textarea.focus();
            textarea.selectionStart = textarea.selectionEnd = start + tag.length;
            lastTextarea = textarea;
            update(textarea);
        });
    });
})();
