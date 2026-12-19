/* Settings → Tags. Presentation only: filtering, selection and the dialogs. Every rule is enforced server-side (TagManager). */
(function () {
    var root = document.getElementById('mg-tags');
    if (!root) { return; }

    var $ = function (sel, ctx) { return (ctx || root).querySelector(sel); };
    var $$ = function (sel, ctx) { return Array.prototype.slice.call((ctx || document).querySelectorAll(sel)); };
    var rows = $$('[data-role="tag-row"]', root);
    var filter = 'active';
    var DEFAULT_COLOR = '#B4514A';

    function modal(id) { return window.bootstrap.Modal.getOrCreateInstance(document.getElementById(id)); }
    function plural(n, one, many) { return n + ' ' + (n === 1 ? one : many); }
    function swatchTint(hex) { return hex; }

    /* ---- tabs + search ---- */
    function visible() {
        var q = (document.getElementById('tags-search') || { value: '' }).value.trim().toLowerCase();
        return rows.filter(function (row) {
            return row.getAttribute('data-status') === filter && (q === '' || row.getAttribute('data-name').toLowerCase().indexOf(q) !== -1);
        });
    }

    function apply() {
        var shown = visible();
        rows.forEach(function (row) {
            var on = shown.indexOf(row) !== -1;
            row.hidden = !on;
            if (!on) { var box = $('[data-role="tag-select"]', row); if (box) { box.checked = false; } }
        });
        var none = $('[data-role="tags-none"]');
        if (none) {
            var q = (document.getElementById('tags-search') || { value: '' }).value.trim();
            none.hidden = shown.length > 0;
            none.textContent = q ? 'No tags match "' + q + '".' : (filter === 'active' ? 'Every tag is archived. Restore one from the Archived tab.' : 'No archived tags.');
        }
        syncBulk();
    }

    $$('[data-role="tag-tab"]', root).forEach(function (tab) {
        tab.addEventListener('click', function () {
            filter = tab.getAttribute('data-filter');
            $$('[data-role="tag-tab"]', root).forEach(function (other) { other.setAttribute('aria-selected', other === tab ? 'true' : 'false'); });
            apply();
        });
    });

    var search = document.getElementById('tags-search');
    if (search) { search.addEventListener('input', apply); }

    /* ---- selection + bulk ---- */
    function selected() { return rows.filter(function (row) { var box = $('[data-role="tag-select"]', row); return box && box.checked && !row.hidden; }); }

    function syncBulk() {
        var bar = $('[data-role="tag-bulk-bar"]');
        if (!bar) { return; }
        var picked = selected();
        bar.hidden = picked.length === 0;
        $('[data-role="tag-bulk-count"]').textContent = picked.length;
        var all = $('[data-role="tag-select-all"]');
        var shown = visible();
        if (all) { all.checked = shown.length > 0 && picked.length === shown.length; }
    }

    root.addEventListener('change', function (event) {
        if (event.target.matches('[data-role="tag-select"]')) { syncBulk(); }
        if (event.target.matches('[data-role="tag-select-all"]')) {
            var on = event.target.checked;
            visible().forEach(function (row) { $('[data-role="tag-select"]', row).checked = on; });
            syncBulk();
        }
    });

    /* ---- create / edit dialog ---- */
    var formDialog = document.getElementById('tag-form-dialog');
    var form = formDialog && $('[data-role="tag-form"]', formDialog);
    var nameInput = form && form.elements.name;
    var colorInput = form && form.elements.color;
    var custom = form && $('[data-role="tag-color-custom"]', form);
    var preview = form && $('[data-role="tag-preview"]', form);
    var swatches = form ? $$('.mg-tags-swatch', form) : [];

    function setColor(hex) {
        colorInput.value = hex || '';
        swatches.forEach(function (sw) { sw.setAttribute('aria-checked', hex && sw.getAttribute('data-color').toLowerCase() === hex.toLowerCase() ? 'true' : 'false'); });
        if (hex) { custom.value = hex; }
        renderPreview();
    }

    function renderPreview() {
        preview.textContent = nameInput.value.trim() || 'Preview';
        preview.style.setProperty('--tag', colorInput.value || '#6F6D67');
    }

    function openForm(row) {
        form.reset();
        if (row) {
            formDialog.querySelector('.modal-title').textContent = 'Edit tag';
            form.action = root.getAttribute('data-update-url').replace('__UID__', row.getAttribute('data-uid'));
            nameInput.value = row.getAttribute('data-name');
            $('[data-role="tag-form-submit"]', form).textContent = 'Save';
            setColor(row.getAttribute('data-color'));
        } else {
            formDialog.querySelector('.modal-title').textContent = 'Create tag';
            form.action = form.getAttribute('data-create-url');
            $('[data-role="tag-form-submit"]', form).textContent = 'Create tag';
            setColor(DEFAULT_COLOR);
        }
        modal('tag-form-dialog').show();
    }

    if (form) {
        swatches.forEach(function (sw) { sw.addEventListener('click', function () { setColor(sw.getAttribute('data-color')); }); });
        custom.addEventListener('input', function () { setColor(custom.value.toUpperCase()); });
        nameInput.addEventListener('input', renderPreview);
        formDialog.addEventListener('shown.bs.modal', function () { nameInput.focus(); nameInput.select(); });
        var open = $('[data-role="tag-create-open"]');
        if (open) { open.addEventListener('click', function () { openForm(null); }); }
    }

    /* ---- delete dialogs ---- */
    function blockersList(list, uses, prefix) {
        list.innerHTML = '';
        uses.forEach(function (use) {
            var li = document.createElement('li');
            li.appendChild(document.createTextNode((prefix ? prefix + ' · ' : '') + 'Automation: '));
            var a = document.createElement('a');
            a.href = use.url; a.textContent = use.name;
            li.appendChild(a);
            list.appendChild(li);
        });
        list.hidden = uses.length === 0;
    }

    function usesOf(row) { try { return JSON.parse(row.getAttribute('data-uses') || '[]'); } catch (e) { return []; } }

    function openDelete(row) {
        var dialog = document.getElementById('tag-delete-dialog');
        var f = $('[data-role="tag-delete-form"]', dialog);
        var uses = usesOf(row);
        var contacts = parseInt(row.getAttribute('data-contacts'), 10) || 0;
        var name = row.getAttribute('data-name');
        f.action = root.getAttribute('data-delete-url').replace('__UID__', row.getAttribute('data-uid'));
        var summary = $('[data-role="tag-delete-summary"]', dialog);
        var confirm = $('[data-role="tag-delete-confirm"]', dialog);

        if (uses.length) {
            summary.textContent = '"' + name + '" is still used by ' + plural(uses.length, 'automation', 'automations') + '. Update ' + (uses.length === 1 ? 'it' : 'them') + ' first, or archive the tag instead.';
            confirm.hidden = true;
        } else {
            summary.textContent = contacts > 0
                ? 'This permanently deletes "' + name + '" and removes it from ' + plural(contacts, 'contact', 'contacts') + '. The contacts, their conversations and opportunities are not deleted.'
                : 'This permanently deletes "' + name + '". No contacts use it.';
            confirm.hidden = false;
        }
        blockersList($('[data-role="tag-delete-blockers"]', dialog), uses);
        modal('tag-delete-dialog').show();
    }

    function openBulk() {
        var picked = selected();
        if (!picked.length) { return; }
        var dialog = document.getElementById('tag-bulk-dialog');
        var inputs = $('[data-role="tag-bulk-inputs"]', dialog);
        inputs.innerHTML = '';
        var contacts = 0, blockers = [];
        picked.forEach(function (row) {
            contacts += parseInt(row.getAttribute('data-contacts'), 10) || 0;
            var hidden = document.createElement('input');
            hidden.type = 'hidden'; hidden.name = 'tags[]'; hidden.value = row.getAttribute('data-uid');
            inputs.appendChild(hidden);
            usesOf(row).forEach(function (use) { blockers.push({ name: use.name, url: use.url, tag: row.getAttribute('data-name') }); });
        });
        var summary = $('[data-role="tag-bulk-summary"]', dialog);
        var confirm = $('[data-role="tag-bulk-confirm"]', dialog);
        if (blockers.length) {
            summary.textContent = 'Some of these tags are still used by automations, so nothing will be deleted. Update the automations first, or archive those tags instead.';
            confirm.hidden = true;
            var list = $('[data-role="tag-bulk-blockers"]', dialog);
            list.innerHTML = '';
            blockers.forEach(function (b) {
                var li = document.createElement('li');
                li.appendChild(document.createTextNode('"' + b.tag + '" · Automation: '));
                var a = document.createElement('a'); a.href = b.url; a.textContent = b.name; li.appendChild(a); list.appendChild(li);
            });
            list.hidden = false;
        } else {
            summary.textContent = 'This permanently deletes ' + plural(picked.length, 'tag', 'tags') + (contacts > 0 ? ' and removes ' + (picked.length === 1 ? 'it' : 'them') + ' from ' + plural(contacts, 'contact', 'contacts') : '') + '. The contacts, their conversations and opportunities are not deleted.';
            confirm.hidden = false;
            $('[data-role="tag-bulk-blockers"]', dialog).hidden = true;
        }
        modal('tag-bulk-dialog').show();
    }

    root.addEventListener('click', function (event) {
        var row = event.target.closest('[data-role="tag-row"]');
        if (event.target.closest('[data-role="tag-edit"]') && row) { openForm(row); }
        if (event.target.closest('[data-role="tag-delete"]') && row) { openDelete(row); }
        if (event.target.closest('[data-role="tag-bulk-delete"]')) { openBulk(); }
    });

    apply();
})();
