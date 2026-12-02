/*
 * MotionGrove email editor — shared by Newsletters and the Automations "Send email" action.
 *
 *   MGEmailEditor.mount(el, {
 *     content,            // saved content: {mode:'simple',body} | {mode:'designed',theme,blocks}
 *     editable,           // false = read-only
 *     assets,             // [{uid,url,alt}] the business image library
 *     renderUrl, csrf,    // POST renderUrl {content, subject, preview_text, ...} -> {html, text}
 *     convertUrl,         // optional POST for mode switching (Newsletters)
 *     getMeta,            // () => ({subject, preview_text, contact_group_id}) for previews
 *     onChange,           // (content) => void
 *   })
 *
 * Everything is stored as plain JSON; the server (EmailContent / EmailRenderer) is the
 * authority on validation and on the HTML/plain text that is actually sent.
 */
(function (w) {
    'use strict';

    var TYPES = { text: 'Text', heading: 'Heading', image: 'Image', button: 'Button', divider: 'Divider', spacer: 'Spacer', columns: 'Two columns' };
    var DEFAULT_THEME = { background: '#f4f4f5', content_background: '#ffffff', text_color: '#1f2937', heading_color: '#111827', muted_color: '#6b7280', accent: '#2563eb', font: 'Arial, Helvetica, sans-serif', width: 600 };
    var FONTS = ['Arial, Helvetica, sans-serif', 'Georgia, "Times New Roman", serif', 'Verdana, Geneva, sans-serif', '"Trebuchet MS", Helvetica, sans-serif'];

    function h(tag, attrs, kids) {
        var el = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (k) {
            var v = attrs[k];
            if (k === 'class') el.className = v;
            else if (k.slice(0, 2) === 'on') el.addEventListener(k.slice(2), v);
            else if (k === 'value') el.value = v;
            else if (v === true) el.setAttribute(k, '');
            else if (v !== false && v != null) el.setAttribute(k, v);
        });
        [].concat(kids || []).forEach(function (c) { if (c != null) el.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
        return el;
    }

    function uid() { return 'b' + Math.random().toString(36).slice(2, 9); }

    function defaults(type) {
        var d = {
            text: { text: 'Write your message here.', align: 'left' },
            heading: { text: 'Your headline', level: '1', align: 'center' },
            image: { asset_uid: '', src: '', alt: '', align: 'center', link: '' },
            button: { label: 'Book now', url: 'https://', align: 'center' },
            divider: { color: '#e5e7eb', thickness: 1 },
            spacer: { height: 24 },
            columns: {}
        }[type];
        var b = { id: uid(), type: type, props: d };
        if (type === 'columns') b.columns = [[], []];
        return b;
    }

    function clone(b) {
        var c = JSON.parse(JSON.stringify(b));
        (function re(x) { x.id = uid(); (x.columns || []).forEach(function (col) { col.forEach(re); }); })(c);
        return c;
    }

    function mount(root, opts) {
        var editable = opts.editable !== false;
        var content = opts.content && opts.content.mode ? opts.content : { mode: 'simple', body: '' };
        if (content.mode === 'designed') { content.theme = Object.assign({}, DEFAULT_THEME, content.theme || {}); content.blocks = content.blocks || []; }
        var device = 'desktop';
        var previewTimer = null;
        var notice = h('div', { class: 'small text-danger mb-1', role: 'alert', 'data-role': 'ee-notice' });
        var body = h('div', { 'data-role': 'ee-body' });
        var preview = h('iframe', { class: 'ee-frame', title: 'Email preview', sandbox: '', 'data-role': 'ee-frame' });
        var previewWrap = h('div', { class: 'ee-preview', 'data-role': 'ee-preview' });
        var previewNote = h('div', { class: 'small text-muted' });

        function changed() {
            if (opts.onChange) opts.onChange(content);
            schedulePreview();
        }

        function schedulePreview() {
            clearTimeout(previewTimer);
            previewTimer = setTimeout(renderPreview, 350);
        }

        function renderPreview() {
            var meta = opts.getMeta ? opts.getMeta() : {};
            fetch(opts.renderUrl, {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': opts.csrf },
                body: JSON.stringify(Object.assign({ content: content }, meta))
            }).then(function (r) { return r.json(); }).then(function (j) {
                if (j.html) { preview.srcdoc = j.html; previewNote.textContent = ''; }
                else previewNote.textContent = j.message || 'Preview unavailable.';
            }).catch(function () { previewNote.textContent = 'Preview unavailable.'; });
        }

        function setDevice(d) {
            device = d;
            // Desktop renders at a real desktop width (above the 620px stacking breakpoint) whatever the pane width.
            preview.style.width = d === 'mobile' ? '375px' : '680px';
            preview.setAttribute('data-device', d);
            [].forEach.call(previewWrap.querySelectorAll('[data-device-btn]'), function (b) {
                b.classList.toggle('active', b.getAttribute('data-device-btn') === d);
            });
        }

        previewWrap.appendChild(h('div', { class: 'd-flex align-items-center gap-1 mb-1' }, [
            h('strong', {}, 'Preview'),
            h('div', { class: 'btn-group btn-group-sm ms-auto', role: 'group', 'aria-label': 'Preview size' }, [
                h('button', { type: 'button', class: 'btn btn-outline-secondary active', 'data-device-btn': 'desktop', 'data-role': 'ee-desktop', onclick: function () { setDevice('desktop'); } }, 'Desktop'),
                h('button', { type: 'button', class: 'btn btn-outline-secondary', 'data-device-btn': 'mobile', 'data-role': 'ee-mobile', onclick: function () { setDevice('mobile'); } }, 'Mobile')
            ])
        ]));
        previewWrap.appendChild(h('div', { class: 'ee-frame-wrap' }, [preview]));
        previewWrap.appendChild(previewNote);

        /* ---------- field helpers ---------- */
        function field(label, input) { return h('label', { class: 'ee-field' }, [h('span', { class: 'ee-label' }, label), input]); }
        function bind(props, key, tag, attrs) {
            var el = h(tag, Object.assign({ class: tag === 'select' ? 'form-select form-select-sm' : 'form-control form-control-sm', disabled: !editable }, attrs || {}));
            if (tag !== 'select') el.value = props[key] == null ? '' : props[key];
            el.addEventListener('input', function () { props[key] = el.type === 'number' ? Number(el.value) : el.value; changed(); });
            return el;
        }
        function select(props, key, options) {
            var el = h('select', { class: 'form-select form-select-sm', disabled: !editable }, options.map(function (o) {
                return h('option', { value: o[0], selected: String(props[key]) === String(o[0]) }, o[1]);
            }));
            el.addEventListener('change', function () { props[key] = el.value; changed(); });
            return el;
        }
        function color(props, key, fallback) {
            var el = h('input', { type: 'color', class: 'form-control form-control-color', disabled: !editable, value: props[key] || fallback });
            el.addEventListener('input', function () { props[key] = el.value; changed(); });
            return el;
        }
        var ALIGN = [['left', 'Left'], ['center', 'Center'], ['right', 'Right']];

        function spacing(p) {
            return h('div', { class: 'ee-row' }, [
                field('Space above', bind(p, 'padding_top', 'input', { type: 'number', min: 0, max: 120, placeholder: '8' })),
                field('Space below', bind(p, 'padding_bottom', 'input', { type: 'number', min: 0, max: 120, placeholder: '8' })),
                field('Background', color(p, 'background', '#ffffff'))
            ]);
        }

        /* ---------- block bodies ---------- */
        function blockForm(b, inColumn) {
            var p = b.props, f = [];
            if (b.type === 'text') {
                f.push(field('Text (blank line = new paragraph; **bold**, _italic_, [label](https://link))', bind(p, 'text', 'textarea', { rows: 5, maxlength: 20000, 'data-field': 'text' })));
                f.push(h('div', { class: 'ee-row' }, [field('Align', select(p, 'align', ALIGN)), field('Size', bind(p, 'size', 'input', { type: 'number', min: 12, max: 28, placeholder: '16' })), field('Colour', color(p, 'color', content.theme ? content.theme.text_color : '#1f2937'))]));
            } else if (b.type === 'heading') {
                f.push(field('Headline', bind(p, 'text', 'input', { 'data-field': 'headline' })));
                f.push(h('div', { class: 'ee-row' }, [field('Size', select(p, 'level', [['1', 'Large'], ['2', 'Medium'], ['3', 'Small']])), field('Align', select(p, 'align', ALIGN)), field('Colour', color(p, 'color', content.theme.heading_color))]));
            } else if (b.type === 'image') {
                var grid = h('div', { class: 'ee-assets', 'data-role': 'ee-assets' }, (opts.assets || []).map(function (a) {
                    var img = h('img', { src: a.url, alt: a.alt || '', class: 'ee-asset' + (p.asset_uid === a.uid ? ' is-selected' : ''), 'data-asset': a.uid, title: a.alt || 'Use this image' });
                    img.addEventListener('click', function () { if (!editable) return; p.asset_uid = a.uid; p.src = a.url; if (!p.alt) p.alt = a.alt || ''; build(); changed(); });
                    return img;
                }));
                f.push((opts.assets || []).length ? field('Choose from your image library', grid) : h('p', { class: 'small text-muted' }, 'Your image library is empty. Upload images to your website gallery first.'));
                f.push(field('Describe the image (alt text)', bind(p, 'alt', 'input')));
                f.push(h('div', { class: 'ee-row' }, [field('Align', select(p, 'align', ALIGN)), field('Link (optional)', bind(p, 'link', 'input', { placeholder: 'https://' }))]));
            } else if (b.type === 'button') {
                f.push(h('div', { class: 'ee-row' }, [field('Button text', bind(p, 'label', 'input', { 'data-field': 'label' })), field('Link', bind(p, 'url', 'input', { placeholder: 'https://', 'data-field': 'url' }))]));
                f.push(h('div', { class: 'ee-row' }, [field('Align', select(p, 'align', ALIGN)), field('Button colour', color(p, 'bg', content.theme.accent)), field('Text colour', color(p, 'color', '#ffffff'))]));
            } else if (b.type === 'divider') {
                f.push(h('div', { class: 'ee-row' }, [field('Colour', color(p, 'color', '#e5e7eb')), field('Thickness', bind(p, 'thickness', 'input', { type: 'number', min: 1, max: 8 }))]));
            } else if (b.type === 'spacer') {
                f.push(field('Height (px)', bind(p, 'height', 'input', { type: 'number', min: 4, max: 160 })));
            } else if (b.type === 'columns') {
                f.push(h('div', { class: 'ee-cols' }, [0, 1].map(function (i) {
                    return h('div', { class: 'ee-col', 'data-col': i }, [h('div', { class: 'ee-label' }, 'Column ' + (i + 1) + ' (stacks on mobile)'), list(b.columns[i], true)]);
                })));
            }
            if (b.type !== 'divider' && b.type !== 'spacer' && b.type !== 'columns' && !inColumn) f.push(spacing(p));
            return f;
        }

        function addMenu(arr, inColumn) {
            var types = Object.keys(TYPES).filter(function (t) { return !(inColumn && t === 'columns'); });
            var sel = h('select', { class: 'form-select form-select-sm ee-add', 'aria-label': 'Add block', 'data-role': 'ee-add', disabled: !editable }, [h('option', { value: '' }, '+ Add block')].concat(types.map(function (t) { return h('option', { value: t }, TYPES[t]); })));
            sel.addEventListener('change', function () { if (!sel.value) return; arr.push(defaults(sel.value)); build(); changed(); });
            return sel;
        }

        function list(arr, inColumn) {
            var wrap = h('div', { class: 'ee-list' });
            arr.forEach(function (b, i) {
                var move = function (d) { return function () { var j = i + d; if (j < 0 || j >= arr.length) return; arr.splice(j, 0, arr.splice(i, 1)[0]); build(); changed(); }; };
                var btn = function (label, role, fn, dis) { return h('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', 'data-role': role, 'aria-label': label, title: label, disabled: !editable || dis, onclick: fn }, label); };
                wrap.appendChild(h('div', { class: 'ee-block', 'data-type': b.type, 'data-id': b.id }, [
                    h('div', { class: 'ee-block-head' }, [
                        h('strong', {}, TYPES[b.type]),
                        h('span', { class: 'ms-auto d-inline-flex gap-1' }, [
                            btn('↑', 'ee-up', move(-1), i === 0), btn('↓', 'ee-down', move(1), i === arr.length - 1),
                            btn('Duplicate', 'ee-dup', function () { arr.splice(i + 1, 0, clone(b)); build(); changed(); }),
                            btn('Delete', 'ee-del', function () { arr.splice(i, 1); build(); changed(); })
                        ])
                    ]),
                    h('div', { class: 'ee-block-body' }, blockForm(b, inColumn))
                ]));
            });
            wrap.appendChild(addMenu(arr, inColumn));
            return wrap;
        }

        function themeForm() {
            var t = content.theme;
            return h('details', { class: 'ee-theme', 'data-role': 'ee-theme' }, [
                h('summary', {}, 'Brand colours, font and width'),
                h('div', { class: 'ee-row' }, [field('Page background', color(t, 'background', DEFAULT_THEME.background)), field('Email background', color(t, 'content_background', '#ffffff')), field('Text', color(t, 'text_color', '#1f2937')), field('Headings', color(t, 'heading_color', '#111827')), field('Accent / buttons', color(t, 'accent', '#2563eb'))]),
                h('div', { class: 'ee-row' }, [field('Font', select(t, 'font', FONTS.map(function (x) { return [x, x.split(',')[0].replace(/"/g, '')]; }))), field('Width (px)', bind(t, 'width', 'input', { type: 'number', min: 480, max: 700 }))])
            ]);
        }

        /* ---------- simple mode ---------- */
        function simpleForm() {
            var ta = h('textarea', { class: 'form-control', rows: 12, maxlength: 20000, 'data-role': 'ee-simple-body', disabled: !editable, placeholder: 'Hi {{contact.first_name|there}},\n\nWrite your message…' });
            ta.value = content.body || '';
            ta.addEventListener('input', function () { content.body = ta.value; changed(); });
            function wrapSel(l, r) {
                var s = ta.selectionStart, e = ta.selectionEnd, v = ta.value;
                ta.value = v.slice(0, s) + l + (v.slice(s, e) || 'text') + r + v.slice(e);
                ta.dispatchEvent(new Event('input')); ta.focus();
            }
            var bar = h('div', { class: 'd-flex gap-1 mb-1 flex-wrap' }, [
                h('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', disabled: !editable, onclick: function () { wrapSel('**', '**'); } }, 'Bold'),
                h('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', disabled: !editable, onclick: function () { wrapSel('_', '_'); } }, 'Italic'),
                h('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', disabled: !editable, 'data-role': 'ee-link', onclick: function () { var u = prompt('Link address (https://…)'); if (u) wrapSel('[', '](' + u + ')'); } }, 'Link')
            ]);
            return h('div', {}, [bar, ta, h('p', { class: 'small text-muted mb-0 mt-50' }, 'Add a fallback for missing names like {{contact.first_name|there}}.')]);
        }

        function build() {
            body.innerHTML = '';
            var modeBar = h('div', { class: 'btn-group btn-group-sm mb-2', role: 'group', 'aria-label': 'Editing mode' }, ['simple', 'designed'].map(function (m) {
                return h('button', { type: 'button', class: 'btn btn-outline-primary' + (content.mode === m ? ' active' : ''), 'data-role': 'ee-mode-' + m, disabled: !editable, onclick: function () { switchMode(m); } }, m === 'simple' ? 'Simple email' : 'Designed email');
            }));
            if (opts.convertUrl && !opts.hideModeBar) body.appendChild(modeBar);
            body.appendChild(notice);
            if (content.mode === 'designed') { body.appendChild(themeForm()); body.appendChild(list(content.blocks, false)); }
            else body.appendChild(simpleForm());
        }

        function switchMode(m) {
            if (m === content.mode) return;
            notice.textContent = '';
            var send = function (confirmDiscard) {
                return fetch(opts.convertUrl, {
                    method: 'POST', credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': opts.csrf },
                    body: JSON.stringify({ mode: m, content: content, confirm_discard: !!confirmDiscard })
                }).then(function (r) { return r.json().then(function (j) { return { status: r.status, body: j }; }); });
            };
            send(false).then(function (res) {
                if (res.status === 409 && res.body.needs_confirmation) {
                    if (!confirm(res.body.message + '\n\nSwitch anyway?')) return null;
                    return send(true);
                }
                return res;
            }).then(function (res) {
                if (!res) return;
                if (res.body && res.body.content) { content = res.body.content; if (content.mode === 'designed') content.theme = Object.assign({}, DEFAULT_THEME, content.theme); build(); changed(); if (opts.onModeChange) opts.onModeChange(content); }
                else notice.textContent = (res.body && res.body.message) || 'Could not switch modes.';
            });
        }

        root.classList.add('ee-root');
        root.appendChild(h('div', { class: 'ee-grid' }, [h('div', { class: 'ee-edit' }, [body]), previewWrap]));
        build(); setDevice('desktop'); renderPreview();

        return { requestMode: switchMode, getContent: function () { return content; }, refresh: renderPreview, setContent: function (c) { content = c; build(); renderPreview(); } };
    }

    var css = '.ee-grid{display:grid;grid-template-columns:minmax(0,1.1fr) minmax(0,1fr);gap:1rem}@media(max-width:991.98px){.ee-grid{grid-template-columns:1fr}}' +
        '.ee-block{border:1px solid var(--bs-border-color,#ebe9f1);border-radius:.5rem;margin-bottom:.625rem;background:var(--bs-card-bg,#fff)}.ee-block-head{display:flex;align-items:center;padding:.375rem .625rem;border-bottom:1px solid var(--bs-border-color,#ebe9f1)}.ee-block-body{padding:.625rem}' +
        '.ee-row{display:flex;flex-wrap:wrap;gap:.5rem}.ee-row .ee-field{flex:1 1 7rem}.ee-field{display:block;margin-bottom:.5rem}.ee-label{display:block;font-size:.75rem;color:var(--bs-secondary-color,#6e6b7b);margin-bottom:.125rem}' +
        '.ee-cols{display:grid;grid-template-columns:1fr 1fr;gap:.5rem}@media(max-width:575.98px){.ee-cols{grid-template-columns:1fr}}.ee-col{border:1px dashed var(--bs-border-color,#d8d6de);border-radius:.5rem;padding:.5rem}' +
        '.ee-assets{display:flex;flex-wrap:wrap;gap:.375rem;max-height:9rem;overflow:auto}.ee-asset{width:64px;height:64px;object-fit:cover;border:2px solid transparent;border-radius:.375rem;cursor:pointer}.ee-asset.is-selected{border-color:var(--bs-primary,#2563eb)}' +
        '.ee-frame{display:inline-block;max-width:none;width:680px;height:640px;border:1px solid var(--bs-border-color,#ebe9f1);border-radius:.5rem;background:#fff}.ee-frame-wrap{display:block;text-align:center;background:rgba(0,0,0,.04);padding:.5rem;border-radius:.5rem;overflow:auto}.ee-theme{margin-bottom:.75rem}.ee-add{max-width:12rem}';
    var st = document.createElement('style'); st.textContent = css; document.head.appendChild(st);

    w.MGEmailEditor = { mount: mount };
})(window);
