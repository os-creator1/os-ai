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
 *     layout,             // optional 'newsletter': the redesigned Newsletters editor (composer / block list / inbox preview)
 *     previewRoot,        // newsletter layout: element the preview is mounted into
 *     senderName,         // newsletter layout: name shown on the inbox-style preview header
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
        var NL = opts.layout === 'newsletter';
        var content = opts.content && opts.content.mode ? opts.content : { mode: 'simple', body: '' };
        if (content.mode === 'designed') { content.theme = Object.assign({}, DEFAULT_THEME, content.theme || {}); content.blocks = content.blocks || []; }
        var device = 'desktop';
        var previewTimer = null;
        var notice = h('div', { class: NL ? 'nl-notice' : 'small text-danger mb-1', role: 'alert', 'data-role': 'ee-notice' });
        var open = {};      // newsletter layout: ids of the blocks whose form is expanded
        var selected = null; // newsletter layout: the block outlined in the preview
        var index = {};     // newsletter layout: id -> block, for the live row labels
        var drag = null, brandPaint = null, mail = null, mailBody = null;
        var body = h('div', { 'data-role': 'ee-body' });
        // No scripts ever run in the frame. The newsletter layout adds allow-same-origin only to read the content height.
        var preview = h('iframe', { class: NL ? '' : 'ee-frame', title: 'Email preview', sandbox: NL ? 'allow-same-origin' : '', 'data-role': 'ee-frame' });
        var mailSubject = h('span', {}, '');
        var previewWrap = h('div', { class: 'ee-preview', 'data-role': 'ee-preview' });
        var previewNote = h('div', { class: 'small text-muted' });

        function changed() {
            if (opts.onChange) opts.onChange(content);
            if (NL) refreshLabels();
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
                body: JSON.stringify(Object.assign({ content: content }, meta, NL ? { mark_blocks: true } : {}))
            }).then(function (r) { return r.json(); }).then(function (j) {
                if (j.html) { preview.srcdoc = j.html; previewNote.textContent = ''; if (NL) mailSubject.textContent = j.subject || meta.subject || '(no subject)'; }
                else previewNote.textContent = j.message || 'Preview unavailable.';
            }).catch(function () { previewNote.textContent = 'Preview unavailable.'; });
        }

        function setDevice(d) {
            device = d;
            if (NL) { nlSetDevice(d); return; }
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
                    return h('div', { class: 'ee-col', 'data-col': i }, [h('div', { class: 'ee-label' }, 'Column ' + (i + 1) + ' (stacks on mobile)'), (NL ? nlList : list)(b.columns[i], true)]);
                })));
            }
            if (b.type !== 'divider' && b.type !== 'spacer' && b.type !== 'columns' && !inColumn) f.push(spacing(p));
            return f;
        }

        function addMenu(arr, inColumn) {
            var types = Object.keys(TYPES).filter(function (t) { return !(inColumn && t === 'columns'); });
            var sel = h('select', { class: 'form-select form-select-sm ee-add', 'aria-label': 'Add block', 'data-role': 'ee-add', disabled: !editable }, [h('option', { value: '' }, '+ Add block')].concat(types.map(function (t) { return h('option', { value: t }, TYPES[t]); })));
            sel.addEventListener('change', function () { if (!sel.value) return; var nb = defaults(sel.value); arr.push(nb); if (!inColumn) open = {}; open[nb.id] = true; selected = nb.id; build(); changed(); });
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

        function themeFields() {
            var t = content.theme;
            return [
                h('div', { class: 'ee-row' }, [field('Page background', color(t, 'background', DEFAULT_THEME.background)), field('Email background', color(t, 'content_background', '#ffffff')), field('Text', color(t, 'text_color', '#1f2937')), field('Headings', color(t, 'heading_color', '#111827')), field('Accent / buttons', color(t, 'accent', '#2563eb'))]),
                h('div', { class: 'ee-row' }, [field('Font', select(t, 'font', FONTS.map(function (x) { return [x, x.split(',')[0].replace(/"/g, '')]; }))), field('Width (px)', bind(t, 'width', 'input', { type: 'number', min: 480, max: 700 }))])
            ];
        }
        function themeForm() {
            return h('details', { class: 'ee-theme', 'data-role': 'ee-theme' }, [h('summary', {}, 'Brand colours, font and width')].concat(themeFields()));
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


        /* ---------- newsletter layout ---------- */
        var SVGNS = 'http://www.w3.org/2000/svg';
        var TYPE_ICON = { text: 'lines', heading: 'heading', image: 'image', button: 'button', divider: 'divider', spacer: 'spacer', columns: 'columns' };
        var PALETTE = [['heading', 'Heading'], ['text', 'Text'], ['image', 'Image'], ['button', 'Button'], ['columns', 'Columns'], ['divider', 'Divider']];

        function ic(name) {
            var svg = document.createElementNS(SVGNS, 'svg'), use = document.createElementNS(SVGNS, 'use');
            svg.setAttribute('class', 'nl-i'); svg.setAttribute('aria-hidden', 'true');
            use.setAttribute('href', '#nl-i-' + name); svg.appendChild(use);
            return svg;
        }

        function blockSummary(b) {
            var p = b.props || {};
            if (b.type === 'heading') return p.text || 'No headline yet';
            if (b.type === 'text') { var n = String(p.text || '').split(/\n+/).filter(function (x) { return x.trim(); }).length; return n + (n === 1 ? ' paragraph' : ' paragraphs'); }
            if (b.type === 'image') return p.alt || (p.asset_uid ? 'Image chosen' : 'No image chosen');
            if (b.type === 'button') return p.label || 'No label yet';
            if (b.type === 'columns') { var c = (b.columns || []).reduce(function (a, col) { return a + col.length; }, 0); return c + (c === 1 ? ' block' : ' blocks'); }
            if (b.type === 'spacer') return (p.height || 24) + 'px';
            return '';
        }
        function rowText(b) { var t = blockSummary(b); return TYPES[b.type] + (t ? ' · ' + t : ''); }

        function refreshLabels() {
            [].forEach.call(body.querySelectorAll('.nl-block[data-id]'), function (row) {
                var b = index[row.getAttribute('data-id')], l = row.querySelector('.nl-block__label');
                if (b && l) l.textContent = rowText(b);
            });
            if (brandPaint) brandPaint();
        }

        function modeSeg() {
            if (!opts.convertUrl) return null;
            return h('div', { class: 'nl-seg', role: 'group', 'aria-label': 'Editing mode' }, [['simple', 'lines', 'Simple'], ['designed', 'columns', 'Designed']].map(function (m) {
                var on = content.mode === m[0];
                return h('button', { type: 'button', class: on ? 'is-on' : '', 'aria-pressed': String(on), 'data-role': 'ee-mode-' + m[0], disabled: !editable, onclick: function () { switchMode(m[0]); } }, [ic(m[1]), m[2]]);
            }));
        }

        // The saved body stays plain text; {{contact.first_name|there}} is shown as a chip and written back byte for byte.
        var NAME_TOKEN = /\{\{\s*contact\.first_name\s*(?:\|[^}]*)?\}\}/g;
        var FIRST_NAME = '{{contact.first_name|there}}';

        function chipEl(token) {
            var m = /\|\s*([^}]*?)\s*\}\}$/.exec(token), fb = m && m[1] ? m[1] : '';
            return h('span', { class: 'nl-chip-name', contenteditable: 'false', 'data-token': token, title: fb ? 'First name, or “' + fb + '” if the contact has none' : 'First name' }, 'first name');
        }
        // Same shape SafeEmailMarkup (the sender) turns into a link; anything else stays plain text.
        var PART = new RegExp('(\\[([^\\[\\]\\r\\n]{1,200})\\]\\((https?:\\/\\/[^\\s()<>"\']{1,1000}|mailto:[^\\s()<>"\']{3,200})\\))|(' + NAME_TOKEN.source + ')', 'gi');
        function linkEl(md, label, url) {
            return h('a', { class: 'nl-link', contenteditable: 'false', 'data-md': md, href: url, title: url + ' · click to edit or remove', role: 'button' }, label);
        }
        function fillEditor(ed, text) {
            ed.textContent = '';
            var last = 0, m;
            PART.lastIndex = 0;
            while ((m = PART.exec(text))) {
                if (m.index > last) ed.appendChild(document.createTextNode(text.slice(last, m.index)));
                ed.appendChild(m[1] ? linkEl(m[1], m[2], m[3]) : chipEl(m[4])); last = m.index + m[0].length;
            }
            if (last < text.length) ed.appendChild(document.createTextNode(text.slice(last)));
            ed.appendChild(document.createElement('br')); // keeps a trailing newline visible
        }
        function readNode(node, ed) {
            var out = '';
            [].forEach.call(node.childNodes, function (c) {
                if (c.nodeType === 3) out += c.nodeValue;
                else if (c.nodeType === 1) {
                    if (c.getAttribute('data-token') || c.getAttribute('data-md')) out += c.getAttribute('data-token') || c.getAttribute('data-md');
                    else if (c.nodeName === 'BR') { if (!(ed && c === ed.lastChild)) out += '\n'; }
                    else { if (out && out.slice(-1) !== '\n') out += '\n'; out += readNode(c, null); }
                }
            });
            return out;
        }

        function composerCard() {
            var ed = h('div', { class: 'nl-composer__body', 'data-role': 'ee-simple-body', role: 'textbox', 'aria-multiline': 'true', 'aria-label': 'Message', contenteditable: editable ? 'true' : 'false', spellcheck: 'true', 'data-placeholder': 'Hi first name,\n\nWrite your message…' });
            fillEditor(ed, content.body || '');
            function sync() { ed.toggleAttribute('data-empty', readNode(ed, ed) === ''); }
            function read() { return readNode(ed, ed); }
            function range() {
                var sel = window.getSelection();
                if (sel.rangeCount && ed.contains(sel.anchorNode)) return sel.getRangeAt(0);
                var r = document.createRange(); r.selectNodeContents(ed); r.setEndBefore(ed.lastChild); r.collapse(false); return r;
            }
            function place(r, node) {
                r.deleteContents(); r.insertNode(node);
                var after = document.createRange(); after.setStartAfter(node); after.collapse(true);
                var sel = window.getSelection(); sel.removeAllRanges(); sel.addRange(after);
                if (!ed.lastChild || ed.lastChild.nodeName !== 'BR') ed.appendChild(document.createElement('br'));
                content.body = read(); sync(); changed();
            }
            function insertText(text) { ed.focus(); var r = range(); place(r, document.createTextNode(text)); }
            function wrap(left, right, fallback) {
                ed.focus(); var r = range(), picked = readNode(r.cloneContents(), null);
                place(r, document.createTextNode(left + (picked || fallback) + right));
            }
            sync();
            ed.addEventListener('input', function () {
                if (!ed.lastChild || ed.lastChild.nodeName !== 'BR') ed.appendChild(document.createElement('br'));
                content.body = read(); sync(); changed();
            });
            ed.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.isComposing) { e.preventDefault(); insertText('\n'); } });
            // Keyboard / menu formatting (Ctrl+B, Ctrl+I, ...) would insert <b>/<i> that the stored text cannot hold: apply the stored syntax instead.
            ed.addEventListener('beforeinput', function (e) {
                if (!/^format/.test(e.inputType || '')) return;
                e.preventDefault();
                if (!editable) return;
                if (e.inputType === 'formatBold') wrap('**', '**', 'text');
                else if (e.inputType === 'formatItalic') wrap('_', '_', 'text');
            });
            // Copy / cut put the stored syntax on the clipboard, so a moved chip or link keeps its token and destination.
            function clip(e, cut) {
                var sel = window.getSelection();
                if (!sel.rangeCount || sel.isCollapsed || !ed.contains(sel.anchorNode) || !ed.contains(sel.focusNode)) return;
                var r = sel.getRangeAt(0);
                e.clipboardData.setData('text/plain', readNode(r.cloneContents(), null));
                e.preventDefault();
                if (cut && editable) { r.deleteContents(); if (!ed.lastChild || ed.lastChild.nodeName !== 'BR') ed.appendChild(document.createElement('br')); content.body = read(); sync(); changed(); }
            }
            ed.addEventListener('copy', function (e) { clip(e, false); });
            ed.addEventListener('cut', function (e) { clip(e, true); });
            ed.addEventListener('paste', function (e) { e.preventDefault(); insertText((e.clipboardData || window.clipboardData).getData('text/plain').replace(/\r\n?/g, '\n')); });
            ed.addEventListener('click', function (e) {
                var a = e.target.closest && e.target.closest('a.nl-link'); if (!a || !editable) return;
                e.preventDefault();
                var label = a.textContent, url = a.getAttribute('href');
                var nl = prompt('Link text', label); if (nl === null) return;
                var nu = prompt('Link address (https://…). Leave empty to remove the link.', url); if (nu === null) return;
                nl = nl.trim() || label; nu = nu.trim();
                var md = '[' + nl + '](' + nu + ')', next;
                if (!nu) next = document.createTextNode(nl);
                else { PART.lastIndex = 0; var m = PART.exec(md); next = m && m[0] === md && m[1] ? linkEl(md, m[2], m[3]) : document.createTextNode(md); }
                a.replaceWith(next); content.body = read(); sync(); changed();
            });
            ed.addEventListener('blur', function () {
                // A token or link typed or pasted as plain text becomes a chip / styled link once you leave the field.
                var typed = [].some.call(ed.childNodes, function (c) { if (c.nodeType !== 3) return false; PART.lastIndex = 0; return PART.test(c.nodeValue); });
                if (typed) fillEditor(ed, read());
            });
            function tb(attrs, kids, fn) {
                var b = h('button', Object.assign({ type: 'button', class: 'nl-tb', disabled: !editable, onclick: fn }, attrs), kids);
                b.addEventListener('mousedown', function (e) { e.preventDefault(); }); // keep the caret / selection in the message
                return b;
            }
            var bar = h('div', { class: 'nl-toolbar' }, [
                tb({ 'aria-label': 'Bold', title: 'Bold' }, 'B', function () { wrap('**', '**', 'text'); }),
                tb({ 'aria-label': 'Italic', title: 'Italic', style: 'font-style:italic' }, 'I', function () { wrap('_', '_', 'text'); }),
                tb({ 'data-role': 'ee-link' }, [ic('link'), 'Link'], function () { var u = prompt('Link address (https://…)'); if (u) wrap('[', '](' + u + ')', 'text'); }),
                h('span', { class: 'nl-toolbar__sep' }),
                tb({ 'data-role': 'ee-insert-name', title: 'Insert the contact\'s first name, with “there” if it is missing' }, [ic('people'), 'Insert name'], function () { ed.focus(); place(range(), chipEl(FIRST_NAME)); }),
                h('span', { class: 'nl-toolbar__spacer' }),
                modeSeg()
            ]);
            return h('section', { class: 'nl-card nl-composer' }, [bar, ed, h('div', { class: 'nl-composer__hint nl-muted' }, 'No first name? It shows “there” instead.')]);
        }

        function paletteCard() {
            return h('section', { class: 'nl-card nl-panel' }, [
                h('div', { class: 'nl-panel__head' }, [h('b', {}, 'Add a block'), modeSeg()]),
                h('div', { class: 'nl-palette' }, PALETTE.map(function (t) {
                    return h('button', { type: 'button', class: 'nl-blk', 'data-role': 'ee-add-' + t[0], disabled: !editable, onclick: function () {
                        var nb = defaults(t[0]); content.blocks.push(nb); open = {}; open[nb.id] = true; selected = nb.id; build(); changed();
                    } }, [ic(TYPE_ICON[t[0]]), t[1]]);
                }))
            ]);
        }

        function nlRow(arr, i, b, inColumn) {
            var isOpen = !!open[b.id];
            var move = function (d) { return function () { var j = i + d; if (j < 0 || j >= arr.length) return; arr.splice(j, 0, arr.splice(i, 1)[0]); build(); changed(); }; };
            var label = h('button', { type: 'button', class: 'nl-block__label', 'data-role': 'ee-label', 'aria-expanded': String(isOpen), title: isOpen ? 'Close this block' : 'Edit this block', onclick: function () { var was = !!open[b.id]; if (!inColumn) open = {}; open[b.id] = !was; selected = !was ? b.id : null; build(); } }, rowText(b));
            var kids = [];
            var row = h('div', { class: 'nl-block' + (isOpen ? ' is-selected' : ''), 'data-type': b.type, 'data-id': b.id });
            if (editable) {
                var grip = h('span', { class: 'nl-block__grip', draggable: 'true', title: 'Drag to reorder', 'aria-hidden': 'true' }, [ic('grip')]);
                grip.addEventListener('dragstart', function (e) { drag = { arr: arr }; drag.i = i; e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', b.id); if (e.dataTransfer.setDragImage) e.dataTransfer.setDragImage(row, 16, 16); });
                grip.addEventListener('dragend', function () { drag = null; });
                row.addEventListener('dragover', function (e) { if (drag && drag.arr === arr) { e.preventDefault(); row.classList.add('is-dragover'); } });
                row.addEventListener('dragleave', function () { row.classList.remove('is-dragover'); });
                row.addEventListener('drop', function (e) {
                    row.classList.remove('is-dragover');
                    if (!drag || drag.arr !== arr) return;
                    e.preventDefault();
                    var from = drag.i; drag = null;
                    if (from !== i) { arr.splice(i, 0, arr.splice(from, 1)[0]); build(); changed(); }
                });
                kids.push(grip);
            }
            kids.push(h('span', { class: 'nl-block__ic' }, [ic(TYPE_ICON[b.type])]), label);
            if (editable) {
                var menu = h('details', { class: 'nl-menu' });
                var item = function (text, role, icon, fn, dis, cls) {
                    return h('button', { type: 'button', class: 'nl-menu__item' + (cls || ''), 'data-role': role, disabled: dis === true, onclick: function () { menu.removeAttribute('open'); fn(); } }, [ic(icon), text]);
                };
                menu.appendChild(h('summary', { class: 'nl-ib nl-ib--bare nl-ib--sm', 'aria-label': 'Block actions', title: 'Block actions' }, [ic('dots')]));
                menu.appendChild(h('div', { class: 'nl-menu__panel' }, [
                    item('Move up', 'ee-up', 'up', move(-1), i === 0),
                    item('Move down', 'ee-down', 'down', move(1), i === arr.length - 1),
                    item('Duplicate', 'ee-dup', 'copy', function () { var c = clone(b); if (!inColumn) open = {}; open[c.id] = true; selected = c.id; arr.splice(i + 1, 0, c); build(); changed(); }),
                    inColumn ? null : item('Add space below', 'ee-space', 'spacer', function () { arr.splice(i + 1, 0, defaults('spacer')); build(); changed(); }),
                    item('Delete', 'ee-del', 'trash', function () { arr.splice(i, 1); if (selected === b.id) selected = null; build(); changed(); }, false, ' is-danger')
                ]));
                kids.push(menu);
            }
            row.appendChild(h('div', { class: 'nl-block__row' }, kids));
            if (isOpen) row.appendChild(h('div', { class: 'nl-block__form' }, blockForm(b, inColumn)));
            return row;
        }

        function nlList(arr, inColumn) {
            var wrap = h('div', { class: 'nl-blocks' + (inColumn ? ' nl-blocks--nested' : '') });
            arr.forEach(function (b, i) { index[b.id] = b; wrap.appendChild(nlRow(arr, i, b, inColumn)); });
            if (inColumn && editable) wrap.appendChild(addMenu(arr, true));
            return wrap;
        }

        function blocksCard() {
            return h('section', { class: 'nl-card nl-panel nl-panel--tight' }, [
                h('div', { class: 'nl-panel__head' }, [h('b', {}, 'Your email'), h('span', { class: 'nl-muted' }, editable ? 'Drag to reorder' : '')]),
                content.blocks.length ? nlList(content.blocks, false) : h('p', { class: 'nl-muted', style: 'margin:0' }, 'No blocks yet. Add one above to start your email.')
            ]);
        }

        function brandCard() {
            var t = content.theme;
            var sw = h('span', { class: 'nl-brand__sw', 'aria-hidden': 'true' }, [h('i'), h('i'), h('i')]);
            var meta = h('span', { class: 'nl-muted' });
            var panel = h('div', { class: 'nl-brand__panel', hidden: true }, themeFields());
            var edit = h('button', { type: 'button', class: 'nl-step__act', 'aria-expanded': 'false', 'data-role': 'ee-theme', onclick: function () {
                var show = panel.hidden; panel.hidden = !show; edit.setAttribute('aria-expanded', String(show)); edit.textContent = show ? 'Done' : 'Edit';
            } }, 'Edit');
            brandPaint = function () {
                [t.accent, t.heading_color, t.background].forEach(function (c, k) { sw.children[k].style.background = c || '#fff'; });
                meta.textContent = String(t.font || '').split(',')[0].replace(/"/g, '') + ' · ' + t.width + 'px wide';
            };
            brandPaint();
            return h('section', { class: 'nl-card nl-brand' }, [h('div', { class: 'nl-brand__row' }, [ic('palette'), h('b', {}, 'Brand'), sw, meta, edit]), panel]);
        }

        function nlBuild() {
            body.innerHTML = ''; index = {}; brandPaint = null;
            body.appendChild(notice);
            if (content.mode === 'designed') { body.appendChild(paletteCard()); body.appendChild(blocksCard()); body.appendChild(brandCard()); }
            else body.appendChild(composerCard());
            markSelected();
        }

        function nlPreview() {
            var who = opts.senderName || 'Your business';
            var initials = who.split(/\s+/).filter(Boolean).slice(0, 2).map(function (w) { return w.charAt(0).toUpperCase(); }).join('') || 'M';
            var time = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', hour12: false });
            mailBody = h('div', { class: 'nl-mail__body' }, [preview]);
            mail = h('div', { class: 'nl-mail', 'data-device': 'desktop' }, [
                h('div', { class: 'nl-mail__head' }, [h('span', { class: 'nl-mail__av' }, initials), h('span', { class: 'nl-mail__who' }, [h('b', {}, who), mailSubject]), h('span', { class: 'nl-muted' }, time)]),
                mailBody
            ]);
            var seg = h('div', { class: 'nl-seg', role: 'group', 'aria-label': 'Preview size' }, [['desktop', 'Desktop', 'ee-desktop'], ['mobile', 'Mobile', 'ee-mobile']].map(function (d) {
                return h('button', { type: 'button', class: d[0] === 'desktop' ? 'is-on' : '', 'aria-pressed': String(d[0] === 'desktop'), 'data-device-btn': d[0], 'data-role': d[2], onclick: function () { setDevice(d[0]); } }, [ic(d[0]), d[1]]);
            }));
            preview.addEventListener('load', function () { markSelected(); fitPreview(); });
            if (window.ResizeObserver) new ResizeObserver(fitPreview).observe(mail);
            return h('div', { class: 'nl-preview', 'data-role': 'ee-preview' }, [
                h('div', { class: 'nl-preview__head' }, [h('b', {}, 'Preview'), seg]),
                h('div', { class: 'nl-canvas' }, [mail, h('div', { class: 'nl-canvas__note' }, 'This is what your subscribers receive. MotionGrove adds the unsubscribe link.')]),
                previewNote
            ]);
        }

        // The email is laid out at a real device width (so columns behave as they will for the reader) and scaled to fit the card.
        function fitPreview() {
            if (!mail) return;
            var d = null, ch = 0;
            try { d = preview.contentDocument; } catch (e) { d = null; }
            if (d && d.documentElement) { preview.style.height = '0px'; ch = d.documentElement.scrollHeight; }
            ch = ch || 480;
            preview.style.height = ch + 'px';
            var avail = mailBody.clientWidth, natural = device === 'mobile' ? 375 : 680, k = Math.min(1, avail / natural);
            preview.style.transform = k < 1 ? 'scale(' + k + ')' : '';
            mailBody.style.height = Math.ceil(ch * k) + 'px';
        }

        // Outline the selected block INSIDE the preview frame. The marker attributes exist only in preview HTML
        // (mark_blocks), and this DOM is never read back: saved content and outgoing email never contain any of it.
        function markSelected() {
            var d = null;
            try { d = preview.contentDocument; } catch (e) { d = null; }
            if (!d || !d.body) return;
            [].forEach.call(d.querySelectorAll('[data-nl-selected]'), function (n) { n.removeAttribute('data-nl-selected'); });
            [].forEach.call(d.querySelectorAll('.nl-sel-tag'), function (n) { n.parentNode.removeChild(n); });
            if (!d.getElementById('nl-sel-style')) {
                var st = d.createElement('style'); st.id = 'nl-sel-style';
                st.textContent = '[data-nl-selected]{outline:2px solid #B4514A;outline-offset:-2px;border-radius:6px;position:relative}.nl-sel-tag{position:absolute;top:0;right:10px;z-index:2;background:#B4514A;color:#fff;font:700 10.5px/1.4 Arial,sans-serif;padding:2px 7px;border-radius:0 0 6px 6px}';
                d.head.appendChild(st);
            }
            if (!selected) return;
            var el = d.querySelector('[data-nl-block="' + selected + '"]');
            if (!el) return;
            el.setAttribute('data-nl-selected', '');
            var tag = d.createElement('span'); tag.className = 'nl-sel-tag'; tag.textContent = TYPES[el.getAttribute('data-nl-type')] || '';
            el.appendChild(tag);
        }

        function nlSetDevice(d) {
            device = d;
            if (!mail) return;
            mail.setAttribute('data-device', d);
            [].forEach.call(mail.parentNode.parentNode.querySelectorAll('[data-device-btn]'), function (b) {
                var on = b.getAttribute('data-device-btn') === d;
                b.classList.toggle('is-on', on); b.setAttribute('aria-pressed', String(on));
            });
            fitPreview();
        }

        if (NL) {
            // One listener closes any open block menu when clicking elsewhere.
            document.addEventListener('click', function (e) {
                [].forEach.call(root.querySelectorAll('.nl-menu[open]'), function (m) { if (!m.contains(e.target)) m.removeAttribute('open'); });
            });
        }

        function build() {
            if (NL) { nlBuild(); return; }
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
                if (res.body && res.body.content) { selected = null; open = {}; content = res.body.content; if (content.mode === 'designed') content.theme = Object.assign({}, DEFAULT_THEME, content.theme); build(); changed(); if (opts.onModeChange) opts.onModeChange(content); }
                else notice.textContent = (res.body && res.body.message) || 'Could not switch modes.';
            });
        }

        root.classList.add('ee-root');
        if (NL) {
            root.appendChild(body);
            if (opts.previewRoot) opts.previewRoot.appendChild(nlPreview());
        } else {
            root.appendChild(h('div', { class: 'ee-grid' }, [h('div', { class: 'ee-edit' }, [body]), previewWrap]));
        }
        build(); setDevice(NL && window.innerWidth < 576 ? 'mobile' : 'desktop'); renderPreview();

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
