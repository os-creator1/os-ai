#!/usr/bin/env node
/**
 * Generates public/css/mocha-surfaces.css.
 *
 * Mocha is a warm dark theme: <html> carries `dark-layout mocha-layout`, so every existing dark rule already
 * applies to it. Many of those rules hold literal neutral-charcoal colours, which would stay charcoal in Mocha.
 * This script reads every rule scoped to `.dark-layout` and restates its colour declarations under
 * `.dark-layout.mocha-layout`, with the neutrals and status tints moved to the Mocha palette.
 *
 * Every colour declaration is restated (changed or not) in the original load order and with exactly one extra
 * class, so the dark cascade keeps its relative order. Brand colours, shadows and light values are left alone.
 * Design tokens (`--color-*`) are not generated: they are hand-written in public/css/mocha.css.
 *
 *     node scripts/generate-mocha-theme.mjs           # rewrite the file
 *     node scripts/generate-mocha-theme.mjs --check   # non-zero exit when it is out of date
 *
 * Run it after scripts/generate-dark-surfaces.mjs or after editing any dark rule.
 */
import { readFileSync, writeFileSync, readdirSync, statSync, existsSync } from 'node:fs';
import { join, relative } from 'node:path';

const ROOT = process.cwd();
const OUT = join(ROOT, 'public/css/mocha-surfaces.css');

// ------------------------------------------------------------------ palette
const WARM_BG = [[0, '#0f0c0b'], [0.102, '#171312'], [0.122, '#1c1715'], [0.147, '#211b19'], [0.17, '#261f1d'], [0.195, '#2c2523'], [0.235, '#3a302d'], [0.33, '#4a3e3a'], [0.45, '#675853']];
const WARM_BORDER = [[0, '#171312'], [0.17, '#2e2624'], [0.23, '#3a302d'], [0.35, '#5a4a45'], [0.55, '#7e7570']];
const WARM_TEXT = [[0.45, '#968c86'], [0.62, '#a39a94'], [0.73, '#b9afa9'], [0.79, '#cfc6c0'], [0.86, '#ded6d1'], [0.93, '#f3eeea'], [1, '#f3eeea']];

// Status / accent families: [soft fill, border, text]
const FAMILY = {
    red: ['#3a2421', '#5a3330', '#e59a93'],
    orange: ['#3a2717', '#6a4524', '#f5a35b'],
    amber: ['#3a2d16', '#66511f', '#f2c46d'],
    green: ['#1d3328', '#2f5a45', '#7fd1ae'],
    blue: ['#1c2a36', '#2f4a62', '#9cc4e8'],
};

// ------------------------------------------------------------------ colour maths
function parse(raw) {
    const s = raw.trim().toLowerCase();
    let m = /^#([0-9a-f]{3,8})$/.exec(s);
    if (m) {
        let h = m[1];
        if (h.length < 5) h = [...h].map((c) => c + c).join('');
        if (h.length !== 6 && h.length !== 8) return null;
        const n = (i) => parseInt(h.slice(i, i + 2), 16);
        return { r: n(0), g: n(2), b: n(4), a: h.length === 8 ? n(6) / 255 : 1 };
    }
    m = /^rgba?\(\s*([\d.]+)[\s,]+([\d.]+)[\s,]+([\d.]+)(?:\s*[,/]\s*([\d.]+%?))?\s*\)$/.exec(s);
    if (m) {
        const a = m[4] === undefined ? 1 : m[4].endsWith('%') ? parseFloat(m[4]) / 100 : parseFloat(m[4]);
        return { r: +m[1], g: +m[2], b: +m[3], a };
    }
    m = /^hsl\(\s*([\d.]+)[\s,]+([\d.]+)%[\s,]+([\d.]+)%\s*\)$/.exec(s);
    if (m) {
        const h = +m[1], sat = +m[2] / 100, l = +m[3] / 100, k = (n) => (n + h / 30) % 12;
        const x = sat * Math.min(l, 1 - l), f = (n) => Math.round(255 * (l - x * Math.max(-1, Math.min(k(n) - 3, 9 - k(n), 1))));
        return { r: f(0), g: f(8), b: f(4), a: 1 };
    }
    return null;
}

function hsl({ r, g, b }) {
    r /= 255; g /= 255; b /= 255;
    const max = Math.max(r, g, b), min = Math.min(r, g, b), l = (max + min) / 2;
    if (max === min) return { h: 0, s: 0, l, chroma: 0 };
    const d = max - min, s = l > 0.5 ? d / (2 - max - min) : d / (max + min);
    const h = (max === r ? (g - b) / d + (g < b ? 6 : 0) : max === g ? (b - r) / d + 2 : (r - g) / d + 4) * 60;
    return { h, s, l, chroma: d };
}

function ramp(stops, l) {
    if (l <= stops[0][0]) return stops[0][1];
    for (let i = 1; i < stops.length; i++) {
        if (l <= stops[i][0]) {
            const [l0, c0] = stops[i - 1], [l1, c1] = stops[i], t = (l - l0) / (l1 - l0);
            const a = parse(c0), b = parse(c1), mix = (k) => Math.round(a[k] + (b[k] - a[k]) * t).toString(16).padStart(2, '0');
            return `#${mix('r')}${mix('g')}${mix('b')}`;
        }
    }
    return stops[stops.length - 1][1];
}

const family = (h) => (h < 14 || h >= 340 ? 'red' : h < 32 ? 'orange' : h < 55 ? 'amber' : h >= 90 && h < 180 ? 'green' : h >= 180 && h < 250 ? 'blue' : null);

/** @returns the Mocha colour, or null to keep the dark one */
function warm(role, c) {
    if (c.a < 0.04) return null;
    const { h, s, l, chroma } = hsl(c);
    const alpha = (out) => (c.a < 1 ? `color-mix(in srgb, ${out} ${Math.round(c.a * 100)}%, transparent)` : out);
    if (chroma < 0.075) { // neutrals
        if (role === 'bg') return l < 0.5 && !(c.a < 1 && l < 0.2) ? alpha(ramp(WARM_BG, l)) : null; // translucent blacks are scrims
        if (role === 'border') return l < 0.6 ? alpha(ramp(WARM_BORDER, l)) : null;
        return l >= 0.45 && l < 0.985 ? alpha(ramp(WARM_TEXT, l)) : null; // pure white sits on brand fills
    }
    const fam = family(h);
    if (!fam) return null;
    const [fill, border, text] = FAMILY[fam];
    if (role === 'bg') return l <= 0.3 ? alpha(fill) : null;       // deep tints only; saturated buttons/bars stay
    if (role === 'border') return l <= 0.4 ? alpha(border) : null;
    return l >= 0.6 && s > 0.2 ? alpha(text) : null;              // light accent text
}

const COLOR_RE = /#[0-9a-fA-F]{3,8}\b|rgba?\([^()]*\)|hsl\([^()]*\)/g;

function roleOf(prop, value) {
    if (prop.startsWith('--')) {
        if (/^--(color|bs-(.*-)?shadow)/.test(prop)) return null; // shell tokens are hand-written
        if (/(line|border|rule|divider|ring|stroke)/.test(prop)) return 'border';
        if (/(ink|text|mute|fg|heading|label|color$)/.test(prop) && !/bg/.test(prop)) return 'text';
        const c = parse(value);
        return c && hsl(c).l < 0.45 ? 'bg' : 'text';
    }
    if (/^background(-color|-image)?$/.test(prop)) return 'bg';
    if (/^(color|fill|stroke|caret-color|-webkit-text-fill-color|text-decoration-color|accent-color)$/.test(prop)) return 'text';
    if (/^(border|outline)(-[a-z]+)*?(-color)?$/.test(prop)) return /radius|width|style|spacing|collapse|offset/.test(prop) ? null : 'border';
    if (prop === 'box-shadow') return 'shadow';
    return null;
}

// ------------------------------------------------------------------ css walking
const stripComments = (css) => css.replace(/\/\*[\s\S]*?\*\//g, '');

function blocks(css) {
    const nodes = [];
    let i = 0;
    while (i < css.length) {
        const open = css.indexOf('{', i);
        if (open < 0) break;
        let prelude = css.slice(i, open).trim();
        if (prelude.includes(';')) prelude = prelude.slice(prelude.lastIndexOf(';') + 1).trim();
        let depth = 1, j = open + 1;
        for (; j < css.length && depth > 0; j++) depth += css[j] === '{' ? 1 : css[j] === '}' ? -1 : 0;
        const inner = css.slice(open + 1, j - 1);
        if (prelude.startsWith('@')) {
            if (/^@(media|supports|container|layer)/i.test(prelude)) nodes.push({ at: prelude, children: blocks(inner) });
        } else nodes.push({ selector: prelude, body: inner });
        i = j;
    }
    return nodes;
}

function split(text, sep) {
    const parts = [];
    let depth = 0, quote = null, cur = '';
    for (const ch of text) {
        if (quote) { cur += ch; if (ch === quote) quote = null; continue; }
        if (ch === '"' || ch === "'") quote = ch;
        if (ch === '(' || ch === '[') depth++;
        if (ch === ')' || ch === ']') depth--;
        if (ch === sep && depth === 0) { parts.push(cur); cur = ''; } else cur += ch;
    }
    parts.push(cur);
    return parts.map((p) => p.trim()).filter(Boolean);
}

function rule(selector, body) {
    const selectors = split(selector, ',')
        .filter((s) => /\.dark-layout(?![\w-])/.test(s) && !/__BLD|\biframe\b/.test(s))
        .map((s) => s.replace(/\.dark-layout(?![\w-])/, '.dark-layout.mocha-layout'));
    if (!selectors.length) return '';
    const out = [];
    for (const decl of split(body, ';')) {
        const i = decl.indexOf(':');
        if (i < 0) continue;
        const prop = decl.slice(0, i).trim().toLowerCase();
        const value = decl.slice(i + 1).trim();
        if (value.includes('__BLD')) continue;
        const role = roleOf(prop, value.replace(/\s*!important$/, ''));
        if (!role) continue;
        // url(...) is left alone; var() fallbacks are never used because the tokens exist.
        const next = role === 'shadow' ? value : value.split(/(url\([^)]*\))/).map((part) => (part.startsWith('url(') ? part : part.replace(COLOR_RE, (tok) => {
            const c = parse(tok);
            return (c && warm(role, c)) || tok;
        }))).join('');
        out.push(`${prop}: ${next}`);
    }
    return out.length ? `${selectors.join(',\n')} { ${out.join('; ')}; }` : '';
}

function walk(nodes) {
    return nodes.map((n) => {
        if (n.selector !== undefined) return rule(n.selector, n.body);
        const inner = walk(n.children);
        return inner.length ? `${n.at} {\n${inner.join('\n')}\n}` : '';
    }).filter(Boolean);
}

// ------------------------------------------------------------------ sources, in the order the page loads them
function files(dir, ext, acc = []) {
    for (const name of readdirSync(dir).sort()) {
        const p = join(dir, name);
        if (statSync(p).isDirectory()) files(p, ext, acc);
        else if (p.endsWith(ext)) acc.push(p);
    }
    return acc;
}

const maskBlade = (src) => src
    .replace(/\{\{--[\s\S]*?--\}\}/g, '')
    .replace(/\{!![\s\S]*?!!\}|\{\{[\s\S]*?\}\}/g, '__BLD__')
    .replace(/^\s*@(?:if|elseif|else|endif|foreach|endforeach|for|endfor|php|endphp|isset|endisset|unless|endunless|once|endonce)\b.*$/gm, '');

function sources() {
    const first = ['public/css/core.css', 'public/css/base/themes/dark-layout.css'];
    const last = ['public/css/overrides.css', 'public/css/style.css', 'public/css/dark-surfaces.css'];
    const pages = files(join(ROOT, 'public/css'), '.css').map((f) => relative(ROOT, f))
        .filter((f) => ![...first, ...last].includes(f) && !/mocha|semi-dark|bordered|website-|public\.css/.test(f));
    const css = [...first, ...pages].map((f) => ({ file: f }));
    const blade = files(join(ROOT, 'resources/views'), '.blade.php').map((f) => ({ file: relative(ROOT, f), blade: true }));
    return [...css, ...blade, ...last.map((f) => ({ file: f }))].filter((s) => existsSync(join(ROOT, s.file)));
}

function generate() {
    const sections = [];
    for (const { file, blade } of sources()) {
        const raw = readFileSync(join(ROOT, file), 'utf8');
        const chunks = blade ? [...raw.matchAll(/<style\b[^>]*>([\s\S]*?)<\/style>/gi)].map((m) => maskBlade(m[1])) : [raw];
        // A style block that defines its own Mocha (`mocha-layout` or `data-mg=mocha`) owns that screen's colours.
        const rules = chunks.map(stripComments).filter((c) => !(blade && /mocha-layout|data-mg=["']?mocha/.test(c)))
            .flatMap((c) => walk(blocks(c)));
        if (rules.length) sections.push(`/* ${file} */\n${rules.join('\n')}`);
    }
    return `/*
 * GENERATED by scripts/generate-mocha-theme.mjs — do not edit by hand.
 *
 * Mocha counterparts of every dark rule. Every selector requires html.mocha-layout, so nothing here applies
 * to Light or Dark. Regenerate with:  node scripts/generate-mocha-theme.mjs
 */

${sections.join('\n\n')}
`;
}

const css = generate();
if (process.argv.includes('--check')) {
    if (!existsSync(OUT) || readFileSync(OUT, 'utf8') !== css) {
        console.error('public/css/mocha-surfaces.css is out of date: run node scripts/generate-mocha-theme.mjs');
        process.exit(1);
    }
    console.log('mocha-surfaces.css is up to date');
} else {
    writeFileSync(OUT, css);
    console.log(`wrote ${relative(ROOT, OUT)} (${css.length} bytes)`);
}
