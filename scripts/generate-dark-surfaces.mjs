#!/usr/bin/env node
/**
 * Generates public/css/dark-surfaces.css.
 *
 * Many customer pages ship their own light-only palette (hard-coded hex values
 * in per-page <style> partials and a few public/css files), so in dark mode the
 * shell goes dark while cards, inputs and tabs stay white and body text stays
 * near-black on a near-black canvas. Pages that were converted by hand carry
 * their own `.dark-layout` block and are left alone (SKIP_IF_HAS_DARK).
 *
 * For every other source this script reads each CSS rule, and for each
 * declaration that carries a literal colour it emits a `html.dark-layout`
 * counterpart whose colour is re-derived from the shell's dark tokens
 * (resources/scss/base/tokens/_dark.scss). Nothing here replaces a source rule
 * and nothing is applied in light mode.
 *
 * Run from the repository root after changing any scanned style:
 *     node scripts/generate-dark-surfaces.mjs
 * `--check` exits non-zero when the committed file is out of date.
 *
 * Dependency-free on purpose (no postcss): the CSS in these partials is plain.
 */
import { readFileSync, writeFileSync, readdirSync, statSync, existsSync } from 'node:fs';
import { join, relative } from 'node:path';

const ROOT = process.cwd();
const OUT = join(ROOT, 'public/css/dark-surfaces.css');

const BLADE_DIRS = ['resources/views/customer', 'resources/views/components/notice-styles.blade.php'];
const CSS_FILES = [
    'public/css/crm/mgx-contacts.css',
    'public/css/email/settings-redesign.css',
    'public/css/crm/mgx-conversations.css',
    'public/css/forms/forms-redesign.css',
    'public/css/newsletters.css',
    'public/css/outreach/outreach.css',
    'public/css/phone-messaging.css',
];
// Never auto-theme: print/PDF/public documents, and the email/website *content* canvas that must stay light.
const EXCLUDE = [
    /Accounts\/(invoice|print)\.blade\.php$/,
    /Contacts\/(subscribe|unsubscribe)_form\.blade\.php$/,
    /Developers\//,
    /agency\/seo-report\.blade\.php$/,
    /documents\/editor-preview\.blade\.php$/,
    /website\/studio\//,
    /onboarding\/google\/preview\.blade\.php$/,   // a mock of the customer's own site/app: keeps its light look
];
const SKIP_IF_HAS_DARK = /dark-layout|html\.dark\b/;

// ---------------------------------------------------------------- colour maths
const NAMED = { white: '#ffffff', black: '#000000' };

function parseColor(raw) {
    let s = raw.trim().toLowerCase();
    if (NAMED[s]) s = NAMED[s];
    let m = /^#([0-9a-f]{3,8})$/.exec(s);
    if (m) {
        let h = m[1];
        if (h.length === 3 || h.length === 4) h = [...h].map((c) => c + c).join('');
        if (h.length !== 6 && h.length !== 8) return null;
        return {
            r: parseInt(h.slice(0, 2), 16), g: parseInt(h.slice(2, 4), 16), b: parseInt(h.slice(4, 6), 16),
            a: h.length === 8 ? parseInt(h.slice(6, 8), 16) / 255 : 1,
        };
    }
    m = /^rgba?\(\s*([\d.]+)[\s,]+([\d.]+)[\s,]+([\d.]+)(?:\s*[,/]\s*([\d.]+%?))?\s*\)$/.exec(s);
    if (m) {
        let a = 1;
        if (m[4] !== undefined) a = m[4].endsWith('%') ? parseFloat(m[4]) / 100 : parseFloat(m[4]);
        return { r: +m[1], g: +m[2], b: +m[3], a };
    }
    return null;
}

function toHsl({ r, g, b }) {
    r /= 255; g /= 255; b /= 255;
    const max = Math.max(r, g, b), min = Math.min(r, g, b), l = (max + min) / 2;
    let h = 0, s = 0;
    if (max !== min) {
        const d = max - min;
        s = l > 0.5 ? d / (2 - max - min) : d / (max + min);
        if (max === r) h = (g - b) / d + (g < b ? 6 : 0);
        else if (max === g) h = (b - r) / d + 2;
        else h = (r - g) / d + 4;
        h *= 60;
    }
    return { h, s, l };
}

function parseAny(v) {
    const m = /^hsl\((\d+)\s+(\d+)%\s+(\d+)%\)$/.exec(v.trim());
    if (!m) return parseColor(v);
    const h = +m[1], sat = +m[2] / 100, l = +m[3] / 100, k = (n) => (n + h / 30) % 12;
    const a = sat * Math.min(l, 1 - l), f = (n) => Math.round(255 * (l - a * Math.max(-1, Math.min(k(n) - 3, Math.min(9 - k(n), 1)))));
    return { r: f(0), g: f(8), b: f(4), a: 1 };
}
const lum = ({ r, g, b }) => [r, g, b].map((v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; }).reduce((t, v, i) => t + v * [0.2126, 0.7152, 0.0722][i], 0);
const contrast = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
const hsl = (h, s, l) => `hsl(${Math.round(h)} ${Math.round(s * 100)}% ${Math.round(l * 100)}%)`;
const hex = (n) => '#' + n.toString(16).padStart(6, '0');
const lerp = (a, b, t) => a + (b - a) * t;

function ramp(stops, l) {
    // stops: [[lightness, 0xRRGGBB], ...] sorted by lightness descending
    if (l >= stops[0][0]) return hex(stops[0][1]);
    for (let i = 1; i < stops.length; i++) {
        if (l >= stops[i][0]) {
            const [l0, c0] = stops[i - 1], [l1, c1] = stops[i];
            const t = (l0 - l) / (l0 - l1);
            const ch = (sh) => Math.round(lerp((c0 >> sh) & 255, (c1 >> sh) & 255, t));
            return hex((ch(16) << 16) | (ch(8) << 8) | ch(0));
        }
    }
    return hex(stops[stops.length - 1][1]);
}

// Neutral light -> the shell's dark surface ladder (_dark.scss).
const BG_RAMP = [[1.0, 0x262625], [0.975, 0x2b2b29], [0.95, 0x2f2e2c], [0.92, 0x32312f], [0.88, 0x3a3936], [0.8, 0x42413d], [0.65, 0x5a5853]];
const BORDER_RAMP = [[1.0, 0x2e2d2b], [0.93, 0x34332f], [0.88, 0x3a3936], [0.8, 0x42413d], [0.7, 0x5a5853]];
// Neutral dark text -> the shell's dark text ladder.
const TEXT_RAMP = [[0.0, 0xecebe7], [0.15, 0xecebe7], [0.25, 0xe0ded9], [0.4, 0xbdbbb5], [0.55, 0xa09e97], [0.7, 0x8e8c85]];
const textRamp = (l) => {
    for (let i = 1; i < TEXT_RAMP.length; i++) {
        if (l <= TEXT_RAMP[i][0]) {
            const [l0, c0] = TEXT_RAMP[i - 1], [l1, c1] = TEXT_RAMP[i];
            const t = (l - l0) / (l1 - l0);
            const ch = (sh) => Math.round(lerp((c0 >> sh) & 255, (c1 >> sh) & 255, t));
            return hex((ch(16) << 16) | (ch(8) << 8) | ch(0));
        }
    }
    return hex(TEXT_RAMP[TEXT_RAMP.length - 1][1]);
};

const chroma = ({ r, g, b }) => (Math.max(r, g, b) - Math.min(r, g, b)) / 255;
const SURFACE_NEUTRAL = 0.055; // warm creams (#FBF9F7, #F1EDE9) are neutrals; brand/status tints (#F8E9E6, #E3F3EA) are not
const TEXT_NEUTRAL = 0.09;

/** @returns {string|null} dark replacement, or null to leave the colour untouched */
function mapColor(role, c) {
    if (c.a < 0.04) return null;
    const { h, s, l } = toHsl(c);
    const neutral = chroma(c) < (role === 'text' ? TEXT_NEUTRAL : SURFACE_NEUTRAL);
    // Translucent white is an overlay designed for dark fills (spinners, glass, hover wash): already right.
    if (c.r > 245 && c.g > 245 && c.b > 245) {
        // a mostly-opaque white fill is a light page surface (a footer strip), not an overlay: give it a faint light wash
        if (role === 'bg' && c.a >= 0.5 && c.a < 1) return `rgb(255 255 255 / ${(c.a * 0.12).toFixed(3)})`;
        if (c.a < 1 || role === 'border') return null;
    }
    // Translucent dark wash (hover/zebra rows): invert to a translucent light wash.
    if (role === 'bg' && c.a <= 0.12 && neutral && l < 0.3) return `rgb(255 255 255 / ${Math.min(0.14, c.a * 1.2).toFixed(3)})`;
    const wrap = (out) => (c.a < 1 ? `color-mix(in srgb, ${out} ${Math.round(c.a * 100)}%, transparent)` : out);

    if (role === 'bg') {
        if (neutral) return l >= 0.65 ? wrap(ramp(BG_RAMP, l)) : null;     // dark neutrals (black buttons, tooltips) stay
        if (l >= 0.78) return wrap(hsl(h, Math.min(s, 0.5) * 0.8, 0.21));  // pale tint (status chips, brand wash) -> deep tint
        return null;                                                       // saturated fills (buttons, bars) stay
    }
    if (role === 'border') {
        if (neutral) return l >= 0.7 ? wrap(ramp(BORDER_RAMP, l)) : (l <= 0.35 ? wrap('#5a5853') : null);
        if (l >= 0.7) return wrap(hsl(h, Math.min(s, 0.5) * 0.6, 0.32));
        return null;
    }
    // text / icon colour
    if (neutral) {
        if (l >= 0.78) return null;                       // already light text (sits on a dark or brand fill)
        return wrap(textRamp(l));
    }
    if (l >= 0.78) return null;
    if (l <= 0.62) return wrap(hsl(h, Math.min(1, s * 0.95), Math.max(0.66, Math.min(0.76, 1 - l))));
    return null;
}

// -------------------------------------------------------------- value rewriting
const COLOR_RE = /#[0-9a-fA-F]{3,8}\b|rgba?\([^()]*\)|\b(?:white|black)\b/g;

function rewriteValue(role, value) {
    // never touch url(...) or the fallback inside var(...)
    const masked = [];
    const safe = value.replace(/url\([^)]*\)|var\((?:[^()]|\([^()]*\))*\)/g, (m) => { masked.push(m); return `\u0000${masked.length - 1}\u0000`; });
    let changed = false;
    const out = safe.replace(COLOR_RE, (tok) => {
        const c = parseColor(tok);
        if (!c) return tok;
        const mapped = mapColor(role, c);
        if (mapped === null) return tok;
        changed = true;
        return mapped;
    });
    if (!changed) return null;
    return out.replace(/\u0000(\d+)\u0000/g, (_, i) => masked[+i]);
}

function roleOfProperty(prop) {
    if (/^--/.test(prop)) return roleOfVariable(prop);
    if (/^(background(-color|-image)?|fill-bg)$/.test(prop)) return 'bg';
    if (/^(color|fill|stroke|caret-color|-webkit-text-fill-color|text-decoration-color|accent-color)$/.test(prop)) return 'text';
    if (/^(border|outline)(-(top|right|bottom|left|block|inline)(-(start|end))?)?(-color)?$/.test(prop) || /^column-rule(-color)?$/.test(prop)) return 'border';
    return null; // box-shadow, filters etc. are left to the shell
}

// How each custom property is actually used, across every scanned source (filled by collectUsage()).
const usage = new Map();   // --name -> Set('bg' | 'text' | 'border')
const defs = new Map();    // --name -> literal colour of its first definition
const mixed = new Set();   // used as more than one role (e.g. a brand ink that is a link colour AND a hover fill)
const inline = new Map();  // --name -> Set(role) for uses in inline style="" attributes, which this script cannot rewrite

function roleOfVariable(name) {
    const n = name.toLowerCase();
    // The brand colour itself is a fill as often as it is text (buttons, links): leave it to the runtime theme tokens.
    if (/(brand|primary|accent)$/.test(n)) return null;
    const roles = usage.get(n);
    if (roles && roles.size === 1) return [...roles][0];
    // mixed: rewritten at each use site instead (see ruleToDark) — unless an inline style="" consumer exists, which
    // can't be rewritten, so the definition follows that consumer and the other uses are restated at their site.
    if (roles && roles.size > 1) return inlinePrimary(n);
    // never referenced in a colour property: fall back to its name
    if (/(line|border|rule|ring|divider|hair|stroke|outline)/.test(n)) return 'border';
    if (/(bg|wash|soft|surface|tint|track|skel|fill|neutral|card|panel|chip|hover|tile|well|pill|zebra|stripe|bar|sunk|canvas|field)/.test(n)) return 'bg';
    return 'text';
}

function inlinePrimary(name) {
    const r = inline.get(name);
    if (!r) return null;
    return r.has('text') ? 'text' : [...r][0];
}

/** inline style="..." attributes in a Blade file's markup (the <style> blocks are handled separately) */
function collectInlineUsage(php) {
    const markup = maskBlade(php.replace(/<style\b[^>]*>[\s\S]*?<\/style>/gi, ''));
    for (const m of markup.matchAll(/\bstyle\s*=\s*(?:"([^"]*)"|'([^']*)')/gi)) {
        for (const d of splitDeclarations(m[1] ?? m[2] ?? '')) {
            const role = roleOfProperty(d.prop);
            if (!role || d.prop.startsWith('--')) continue;
            for (const v of d.value.matchAll(/var\(\s*(--[\w-]+)/g)) {
                const k = v[1].toLowerCase();
                if (!inline.has(k)) inline.set(k, new Set());
                inline.get(k).add(role);
                if (!usage.has(k)) usage.set(k, new Set());
                usage.get(k).add(role);
            }
        }
    }
}

function collectUsage(nodes) {
    for (const n of nodes) {
        if (n.children) { collectUsage(n.children); continue; }
        if (n.selector === undefined) continue;
        for (const d of splitDeclarations(n.body)) {
            if (d.prop.startsWith('--')) {
                const lit = /^(#[0-9a-fA-F]{3,8}|rgba?\([^)]*\))$/.exec(d.value.trim());
                if (lit && !defs.has(d.prop)) defs.set(d.prop, lit[1]);
                continue;
            }
            const role = roleOfProperty(d.prop);
            if (!role) continue;
            for (const m of d.value.matchAll(/var\(\s*(--[\w-]+)/g)) {
                const k = m[1].toLowerCase();
                if (!usage.has(k)) usage.set(k, new Set());
                usage.get(k).add(role);
            }
        }
    }
}

/** declarations of one rule, minus anything carrying Blade syntax */
function splitDeclarations(body) {
    const decls = [];
    let depth = 0, quote = null, cur = '';
    for (const ch of body) {
        if (quote) { cur += ch; if (ch === quote) quote = null; continue; }
        if (ch === '"' || ch === "'") { quote = ch; cur += ch; continue; }
        if (ch === '(') depth++;
        if (ch === ')') depth--;
        if (ch === ';' && depth === 0) { decls.push(cur); cur = ''; continue; }
        cur += ch;
    }
    if (cur.trim()) decls.push(cur);
    return decls
        .map((d) => {
            const i = d.indexOf(':');
            if (i < 0) return null;
            return { prop: d.slice(0, i).trim().toLowerCase(), value: d.slice(i + 1).trim() };
        })
        .filter((d) => d && d.prop && !/__BLD\d+__/.test(d.value));
}

// ------------------------------------------------------------------ css walking
function stripComments(css) { return css.replace(/\/\*[\s\S]*?\*\//g, ''); }

/** Parse a block of CSS into [{ atrule?, selector?, body?, children? }] */
function parseBlocks(css) {
    const nodes = [];
    let i = 0;
    while (i < css.length) {
        const open = css.indexOf('{', i);
        if (open < 0) break;
        const prelude = css.slice(i, open).trim();
        let depth = 1, j = open + 1;
        while (j < css.length && depth > 0) {
            if (css[j] === '{') depth++;
            else if (css[j] === '}') depth--;
            j++;
        }
        const inner = css.slice(open + 1, j - 1);
        // a stray `foo;` before the next selector (e.g. @import) belongs to the prelude tail
        const prel = prelude.includes(';') ? prelude.slice(prelude.lastIndexOf(';') + 1).trim() : prelude;
        if (prel.startsWith('@')) nodes.push({ at: prel, children: /^@(media|supports|container|layer)/i.test(prel) ? parseBlocks(inner) : null });
        else nodes.push({ selector: prel, body: inner });
        i = j;
    }
    return nodes;
}

function prefixSelector(sel) {
    // top-level comma split
    const parts = []; let depth = 0, cur = '';
    for (const ch of sel) {
        if (ch === '(' || ch === '[') depth++;
        if (ch === ')' || ch === ']') depth--;
        if (ch === ',' && depth === 0) { parts.push(cur); cur = ''; continue; }
        cur += ch;
    }
    parts.push(cur);
    return parts.map((p) => p.trim()).filter(Boolean).map((p) => {
        if (/__BLD\d+__|dark-layout|html\.dark|\biframe\b/.test(p)) return null; // iframes show the customer's own email/page: stay light
        // `html body .page-root { ...tokens }` is a page-scoped rule written with a specificity boost: keep it, re-rooted.
        if (/^(html|body)\s+\S/i.test(p) && !/^(html|body)[.#:\[]/i.test(p)) {
            const rest = p.replace(/^(?:html\s+)?(?:body\s+)?/i, '');
            return rest && !/^(html|body|:root)\b/i.test(rest) ? `html.dark-layout ${rest}` : null;
        }
        if (/^(html|body|:root)\b/.test(p)) return null; // global rules belong to the shell
        if (/^\d+%|^from$|^to$/.test(p)) return null;    // keyframe steps
        return `html.dark-layout ${p}`;
    }).filter(Boolean);
}

function ruleToDark(selector, body) {
    const selectors = prefixSelector(selector);
    if (!selectors.length) return '';
    const decls = splitDeclarations(body);
    const out = [];

    // `color:#fff` is only inverted when the same rule paints a near-black neutral fill under it
    // (otherwise white text sits on a brand/status fill and must stay white).
    const bgDecl = decls.find((d) => roleOfProperty(d.prop) === 'bg' && !d.prop.startsWith('--'));
    const bgColor = bgDecl ? [...bgDecl.value.matchAll(COLOR_RE)].map((m) => parseColor(m[0])).find(Boolean) : null;
    const hasBgFill = !!bgColor;
    // a toggle knob / dot / radio tick: round AND fixed-size on both axes (a 26px-high pill is not one)
    const px = (prop) => { const d = decls.find((x) => x.prop === prop); const m = d && /^(\d+(\.\d+)?)px$/.exec(d.value); return m ? parseFloat(m[1]) : null; };
    const decorative = decls.some((d) => d.prop === 'border-radius' && /^(50%|9{3,}px|100%)$/.test(d.value)) &&
        px('width') !== null && px('height') !== null && px('width') <= 28 && px('height') <= 28 &&
        !decls.some((d) => d.prop === 'color' || d.prop === 'font-size'); // a badge/avatar with a glyph is not a knob

    // A fill that keeps its (light) colour in dark mode — e.g. a yellow badge — keeps its dark text too.
    const lightFillStays = hasBgFill && bgColor.a >= 0.9 && toHsl(bgColor).l >= 0.5 && mapColor('bg', bgColor) === null;

    const changed = new Map(); // declaration index -> dark value
    for (const [idx, d] of decls.entries()) {
        const role = roleOfProperty(d.prop);
        if (!role) continue;
        if (role === 'text' && !d.prop.startsWith('--') && lightFillStays) continue;
        if (decorative && role === 'bg') continue; // toggle knobs, dots and radio ticks keep their colour
        const important = /\s*!important\s*$/i.test(d.value);
        const val = d.value.replace(/\s*!important\s*$/i, '');
        let rewritten = rewriteValue(role, val);
        if (!d.prop.startsWith('--')) {
            // A variable used as both a fill and a text/border colour keeps its definition; each use is re-coloured here.
            const base = rewritten === null ? val : rewritten;
            const swapped = base.replace(/var\(\s*(--[\w-]+)\s*\)/g, (m, name) => {
                const key = name.toLowerCase();
                const lit = mixed.has(key) && defs.get(key);
                const c = lit && parseColor(lit);
                if (!c) return m;
                const primary = inlinePrimary(key);
                if (primary) return role === primary ? m : (mapColor(role, c) || lit); // definition follows the inline consumer
                return mapColor(role, c) || m;
            });
            if (swapped !== base) rewritten = swapped;
        }
        if (rewritten === null) continue;
        changed.set(idx, `${d.prop}: ${rewritten}${important ? ' !important' : ''}`);
    }
    // Every generated selector gains `html.dark-layout` (+0,1,1), so an override of a base rule would outrank any source
    // rule that sets the same property and was not itself overridden (`.bk-dy.on`, or a standalone `.nt-btn-primary`
    // sitting on the same element as `.nt-btn`). Which elements share a rule cannot be known statically, so the source
    // cascade is replicated instead: in a file where a property family is overridden anywhere, every unchanged
    // declaration of that family is restated verbatim at the same raised specificity, in source order.
    if (!restating) {
        for (const text of changed.values()) touched.add(family(text.slice(0, text.indexOf(':')).trim()));
    }
    // Emit in SOURCE ORDER: a shorthand followed by a longhand (`border: 0; border-bottom: 2px solid transparent`) must
    // keep that order, so changed declarations and restated ones are interleaved exactly as they were written.
    for (const [idx, d] of decls.entries()) {
        if (changed.has(idx)) out.push(changed.get(idx));
        else if (restating && roleOfProperty(d.prop) && !d.prop.startsWith('--') && touched.has(family(d.prop))) out.push(`${d.prop}: ${d.value}`);
    }
    audit(selector, decls, out);
    return out.length ? `${selectors.join(',\n')} { ${out.join('; ')}; }` : '';
}

/** shorthand and longhand colour properties fight each other (`border` vs `border-color`): compare by family */
const family = (prop) => (/^background(-color)?$/.test(prop) ? 'background' : /^border/.test(prop) || /^outline/.test(prop) ? 'border' : prop);
let touched = new Set(); // property families that receive a dark override somewhere in the current file
let restating = false;   // pass B: unchanged declarations of those families are restated

const warnings = [];
let currentFile = '';
/** Flag a rule whose resulting text/fill pair is unreadable although the light original was fine. */
function audit(selector, decls, out) {
    const solid = (list, re) => {
        for (const d of list) {
            if (!re.test(d.prop.split(':')[0]) || /var\(/.test(d.value || '')) continue; // token-driven values are already dark-aware
            const m = (d.value || '').match(/#[0-9a-fA-F]{3,8}\b|hsl\([^)]*\)|rgba?\([^)]*\)/);
            const c = m && parseAny(m[0]);
            if (c && c.a >= 0.9) return c;
        }
        return null;
    };
    const mapped = out.map((o) => { const i = o.indexOf(':'); return { prop: o.slice(0, i).trim(), value: o.slice(i + 1).trim() }; });
    const pick = (re) => solid(mapped, re) || solid(decls, re);
    const fg = pick(/^color$/), bg = pick(/^background(-color)?$/);
    if (!fg || !bg) return;
    const before = (() => {
        const f0 = solid(decls, /^color$/), b0 = solid(decls, /^background(-color)?$/);
        return f0 && b0 ? contrast(f0, b0) : null;
    })();
    const after = contrast(fg, bg);
    if (after < 3 && (before === null || before > after + 0.5)) warnings.push(`${currentFile}: ${selector.replace(/\s+/g, ' ')} -> contrast ${after.toFixed(2)} (was ${before === null ? 'n/a' : before.toFixed(2)})`);
}

function walk(nodes, indent = '') {
    const rules = [];
    for (const n of nodes) {
        if (n.selector !== undefined) {
            const r = ruleToDark(n.selector, n.body);
            if (r) rules.push(indent + r.replace(/\n/g, '\n' + indent));
        } else if (n.children) {
            const inner = walk(n.children, indent + '    ');
            if (inner.length) rules.push(`${indent}${n.at} {\n${inner.join('\n')}\n${indent}}`);
        }
    }
    return rules;
}

// ------------------------------------------------------------------- source IO
function listFiles(dir, acc = []) {
    for (const name of readdirSync(dir)) {
        const p = join(dir, name);
        if (statSync(p).isDirectory()) listFiles(p, acc);
        else if (p.endsWith('.blade.php')) acc.push(p);
    }
    return acc;
}

function maskBlade(src) {
    let n = 0;
    return src
        .replace(/\{\{--[\s\S]*?--\}\}/g, '')
        .replace(/\{!![\s\S]*?!!\}|\{\{[\s\S]*?\}\}/g, () => `__BLD${n++}__`)
        .replace(/^\s*@(?:if|elseif|else|endif|foreach|endforeach|for|endfor|php|endphp|isset|endisset|unless|endunless|once|endonce)\b.*$/gm, '');
}

function styleBlocks(php) {
    const blocks = [];
    const re = /<style\b[^>]*>([\s\S]*?)<\/style>/gi;
    let m;
    while ((m = re.exec(php))) blocks.push(maskBlade(m[1]));
    return blocks;
}

function collect() {
    const sources = [];
    for (const d of BLADE_DIRS) {
        const p = join(ROOT, d);
        for (const f of d.endsWith('.php') ? [p] : listFiles(p)) sources.push({ file: f, kind: 'blade' });
    }
    for (const f of CSS_FILES) if (existsSync(join(ROOT, f))) sources.push({ file: join(ROOT, f), kind: 'css' });
    sources.sort((a, b) => a.file.localeCompare(b.file));
    return sources;
}

function generate() {
    const sections = [];
    const files = [];
    for (const { file, kind } of collect()) {
        const rel = relative(ROOT, file);
        if (EXCLUDE.some((re) => re.test(rel))) continue;
        const raw = readFileSync(file, 'utf8');
        if (SKIP_IF_HAS_DARK.test(raw)) continue;
        const css = kind === 'blade' ? styleBlocks(raw) : [raw];
        files.push({ rel, blocks: css.map((c) => parseBlocks(stripComments(c))) });
    }
    // pass 1: how is each custom property used?  pass 2: emit the dark counterparts
    for (const f of files) for (const b of f.blocks) collectUsage(b);
    for (const { file, kind } of collect()) if (kind === 'blade') collectInlineUsage(readFileSync(file, 'utf8'));
    for (const [name, roles] of usage) if (roles.size > 1) mixed.add(name);
    for (const { rel, blocks } of files) {
        currentFile = rel;
        touched = new Set(); restating = false;
        blocks.forEach((b) => walk(b));          // pass A: which base rules get an override (and for which properties)
        restating = true;
        const rules = blocks.flatMap((b) => walk(b));
        if (rules.length) sections.push(`/* ${rel} */\n${rules.join('\n')}`);
    }
    const header = `/*
 * GENERATED by scripts/generate-dark-surfaces.mjs — do not edit by hand.
 *
 * Dark-mode counterparts for the light-only page palettes (see the script header).
 * Every rule is prefixed with html.dark-layout, so nothing here applies in light mode.
 * Regenerate with:  node scripts/generate-dark-surfaces.mjs
 */
`;
    return header + '\n' + sections.join('\n\n') + '\n';
}

const css = generate();
if (process.argv.includes('--audit')) { console.log(warnings.join('\n') || 'no low-contrast pairs'); }
if (process.argv.includes('--check')) {
    const current = existsSync(OUT) ? readFileSync(OUT, 'utf8') : '';
    if (current !== css) { console.error('public/css/dark-surfaces.css is out of date: run node scripts/generate-dark-surfaces.mjs'); process.exit(1); }
    console.log('dark-surfaces.css is up to date');
} else {
    writeFileSync(OUT, css);
    console.log(`wrote ${relative(ROOT, OUT)} (${css.length} bytes, ${css.split('\n').length} lines)`);
}
