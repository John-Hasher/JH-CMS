#!/usr/bin/env node
/**
 * Build minified production assets (static/css/app.min.css, static/js/app.min.js)
 * while preserving the readable unminified source files (app.css, app.js).
 */
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import zlib from 'node:zlib';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');

function writeIfChanged(filePath, content) {
    const next = Buffer.isBuffer(content) ? content : Buffer.from(content, 'utf8');
    if (fs.existsSync(filePath)) {
        const prev = fs.readFileSync(filePath);
        if (prev.length === next.length && prev.equals(next)) {
            return false;
        }
    }
    fs.writeFileSync(filePath, next);
    return true;
}
const publicRoot = process.env.PUBLIC_ROOT
    ? path.resolve(process.env.PUBLIC_ROOT)
    : (fs.existsSync(path.join(root, 'public_html', 'static'))
        ? path.join(root, 'public_html')
        : (fs.existsSync(path.join(path.dirname(root), 'public_html', 'static'))
            ? path.join(path.dirname(root), 'public_html')
            : root));

function isIdentChar(ch) {
    return (
        (ch >= 'a' && ch <= 'z') ||
        (ch >= 'A' && ch <= 'Z') ||
        (ch >= '0' && ch <= '9') ||
        ch === '_' ||
        ch === '$' ||
        ch.charCodeAt(0) > 127
    );
}

/**
 * Token-aware CSS minifier: preserves quoted strings, url(...) payloads,
 * descendant combinators before pseudo-selectors, and spaces inside calc().
 */
function minifyCss(src) {
    let out = '';
    const n = src.length;
    let i = 0;

    while (i < n) {
        const ch = src[i];

        // String literal
        if (ch === '"' || ch === "'") {
            const quote = ch;
            out += ch;
            i++;
            while (i < n) {
                const c = src[i];
                out += c;
                if (c === '\\' && i + 1 < n) {
                    i++;
                    out += src[i];
                } else if (c === quote) {
                    break;
                }
                i++;
            }
            i++;
            continue;
        }

        // Comment /* ... */
        if (ch === '/' && src[i + 1] === '*') {
            i += 2;
            while (i < n && !(src[i] === '*' && src[i + 1] === '/')) {
                i++;
            }
            i += 2;
            if (out.length > 0 && !/[\s{}:;,>]/.test(out[out.length - 1])) {
                out += ' ';
            }
            continue;
        }

        // Whitespace
        if (/\s/.test(ch)) {
            while (i < n && /\s/.test(src[i])) i++;
            const prev = out[out.length - 1] ?? '';
            const next = src[i] ?? '';
            if (!out.length || !next) continue;
            // Drop space before {, }, ;, , or after {, }, ;, ,, :
            if (next === '{' || next === '}' || next === ';' || next === ',') continue;
            if (prev === '{' || prev === '}' || prev === ';' || prev === ',' || prev === ':') continue;
            if (prev === ' ') continue;
            out += ' ';
            continue;
        }

        // Drop redundant semicolon right before closing brace
        if (ch === ';') {
            let j = i + 1;
            while (j < n && /\s/.test(src[j])) j++;
            if (src[j] === '}') {
                i++;
                continue;
            }
        }

        // Trim any pending single space before {, }, ;, ,
        if ((ch === '{' || ch === '}' || ch === ';' || ch === ',') && out.endsWith(' ')) {
            out = out.slice(0, -1);
        }

        out += ch;
        i++;
    }

    return out.trim() + '\n';
}

const REGEX_PRECEDERS = new Set([
    'return', 'throw', 'case', 'delete', 'void', 'typeof',
    'in', 'instanceof', 'new', 'yield', 'await', 'of', 'else', 'do'
]);

/**
 * State-machine JS minifier: removes comments and redundant horizontal/blank-line
 * whitespace while preserving ASI newlines, template literals, strings, and regexes.
 */
function minifyJs(src) {
    let out = '';
    const n = src.length;
    let i = 0;
    let lastToken = '';
    let lastTokenType = 'start'; // start | ident | punct | regex_ok
    // Stack entries for `${ ... }` inside template literals: brace depth
    const templateBraceStack = [];

    const readTemplatePart = () => {
        while (i < n) {
            const c = src[i];
            out += c;
            if (c === '\\' && i + 1 < n) {
                i++;
                out += src[i];
                i++;
                continue;
            }
            if (c === '$' && src[i + 1] === '{') {
                i++;
                out += '{';
                i++;
                templateBraceStack.push(1);
                lastToken = '{';
                lastTokenType = 'regex_ok';
                return;
            }
            if (c === '`') {
                i++;
                lastToken = '`';
                lastTokenType = 'literal';
                return;
            }
            i++;
        }
    };

    const canStartRegex = () => {
        if (lastTokenType === 'start' || lastTokenType === 'regex_ok') return true;
        if (lastTokenType === 'ident' && REGEX_PRECEDERS.has(lastToken)) return true;
        return false;
    };

    const appendToken = (tok, type) => {
        out += tok;
        lastToken = tok;
        lastTokenType = type;
    };

    while (i < n) {
        const ch = src[i];

        // Inside template interpolation `${...}` brace tracking
        if (templateBraceStack.length > 0 && ch === '{') {
            templateBraceStack[templateBraceStack.length - 1]++;
        } else if (templateBraceStack.length > 0 && ch === '}') {
            templateBraceStack[templateBraceStack.length - 1]--;
            if (templateBraceStack[templateBraceStack.length - 1] === 0) {
                templateBraceStack.pop();
                out += '}';
                i++;
                readTemplatePart();
                continue;
            }
        }

        // Line comment //
        if (ch === '/' && src[i + 1] === '/') {
            i += 2;
            while (i < n && src[i] !== '\n' && src[i] !== '\r') i++;
            continue;
        }

        // Block comment /* ... */
        if (ch === '/' && src[i + 1] === '*') {
            let hasNewline = false;
            i += 2;
            while (i < n && !(src[i] === '*' && src[i + 1] === '/')) {
                if (src[i] === '\n') hasNewline = true;
                i++;
            }
            i += 2;
            if (hasNewline) {
                if (out.length > 0 && !out.endsWith('\n') && !'{};,'.includes(out[out.length - 1])) {
                    out += '\n';
                }
            } else if (out.length > 0 && isIdentChar(out[out.length - 1])) {
                out += ' ';
            }
            continue;
        }

        // Single / double quoted string literal
        if (ch === '"' || ch === "'") {
            const quote = ch;
            let lit = ch;
            i++;
            while (i < n) {
                const c = src[i];
                lit += c;
                if (c === '\\' && i + 1 < n) {
                    i++;
                    lit += src[i];
                } else if (c === quote) {
                    i++;
                    break;
                }
                i++;
            }
            appendToken(lit, 'literal');
            continue;
        }

        // Template literal `...`
        if (ch === '`') {
            out += '`';
            i++;
            readTemplatePart();
            continue;
        }

        // Regex literal /pattern/flags
        if (ch === '/' && canStartRegex()) {
            let lit = '/';
            let inClass = false;
            i++;
            while (i < n) {
                const c = src[i];
                lit += c;
                if (c === '\\' && i + 1 < n) {
                    i++;
                    lit += src[i];
                } else if (c === '[' && !inClass) {
                    inClass = true;
                } else if (c === ']' && inClass) {
                    inClass = false;
                } else if (c === '/' && !inClass) {
                    i++;
                    while (i < n && isIdentChar(src[i])) {
                        lit += src[i++];
                    }
                    break;
                }
                i++;
            }
            appendToken(lit, 'literal');
            continue;
        }

        // Whitespace
        if (ch === ' ' || ch === '\t' || ch === '\r' || ch === '\n') {
            let sawNewline = false;
            while (i < n && (src[i] === ' ' || src[i] === '\t' || src[i] === '\r' || src[i] === '\n')) {
                if (src[i] === '\n') sawNewline = true;
                i++;
            }
            if (i >= n || out.length === 0) continue;
            const prev = out[out.length - 1];
            const next = src[i];
            if (sawNewline) {
                // Keep newline unless clearly safe to elide, protecting ASI
                if (prev === '{' || prev === ';' || prev === ',' || prev === '\n') {
                    continue;
                }
                if (prev === ')' || prev === ']' || prev === '}' || isIdentChar(prev) || prev === '"' || prev === "'" || prev === '`') {
                    out += '\n';
                } else {
                    // After binary operators / opening delimiters like +, -, *, (, [, :, ?, =
                    if ((prev === '+' || prev === '-') && next === prev) out += ' ';
                }
                continue;
            }
            // Horizontal space: preserve only when needed to separate adjacent words, + +, - -, or / /
            const needSpace =
                (isIdentChar(prev) && isIdentChar(next)) ||
                (prev === '+' && next === '+') ||
                (prev === '-' && next === '-') ||
                (prev === '/' && next === '/');
            if (needSpace) {
                out += ' ';
            }
            continue;
        }

        // Identifiers / numbers
        if (isIdentChar(ch)) {
            let tok = '';
            while (i < n && isIdentChar(src[i])) {
                tok += src[i++];
            }
            appendToken(tok, /^\d/.test(tok) ? 'literal' : 'ident');
            continue;
        }

        // Multi-char operators & punctuation
        const two = src.slice(i, i + 2);
        const three = src.slice(i, i + 3);
        let op = ch;
        let opType = 'punct';
        if (three === '===' || three === '!==' || three === '>>>' || three === '**=' || three === '??=' || three === '&&=' || three === '||=') {
            op = three;
            opType = 'regex_ok';
        } else if (two === '++' || two === '--') {
            op = two;
            opType = 'postfix';
        } else if (
            two === '==' || two === '!=' || two === '<=' || two === '>=' ||
            two === '&&' || two === '||' || two === '??' || two === '=>' ||
            two === '+=' || two === '-=' || two === '*=' || two === '/=' ||
            two === '%=' || two === '**' || two === '<<' || two === '>>'
        ) {
            op = two;
            opType = 'regex_ok';
        } else if ('([{:;,?=!~+-*%^&|<>'.includes(ch)) {
            opType = 'regex_ok';
        }

        i += op.length;
        // Avoid accidentally merging + + into ++ when trimming space
        if ((op[0] === '+' && out.endsWith('+')) || (op[0] === '-' && out.endsWith('-'))) {
            if (!out.endsWith(' ')) out += ' ';
        }
        appendToken(op, opType);
    }

    return out.trim() + '\n';
}

let esbuild = null;
try {
    esbuild = await import('esbuild');
} catch {
    esbuild = null;
}

let lightningcss = null;
try {
    lightningcss = await import('lightningcss');
} catch {
    lightningcss = null;
}

const cssMinify = async (src, filename) => {
    if (lightningcss?.transform) {
        const res = lightningcss.transform({
            filename,
            code: Buffer.from(src, 'utf8'),
            minify: true,
            targets: {
                chrome: 95 << 16,
                firefox: 95 << 16,
                safari: 15 << 16,
            },
        });
        return Buffer.from(res.code).toString('utf8');
    }
    if (esbuild) {
        return (await esbuild.transform(src, { loader: 'css', minify: true })).code;
    }
    return minifyCss(src);
};

const cssSources = [
    'static/css/app.css',
    'static/css/smiles.css',
];
const cssOutPath = path.join(publicRoot, 'static/css/app.min.css');
const cssCombined = cssSources
    .map((rel) => {
        const abs = path.join(publicRoot, rel);
        return fs.existsSync(abs) ? fs.readFileSync(abs, 'utf8') : '';
    })
    .filter(Boolean)
    .join('\n');
const cssMin = await cssMinify(cssCombined, 'app.css');
writeIfChanged(cssOutPath, cssMin);

// Build browser IIFE for Fuse.js from npm package when available
const fuseSrcMjs = path.join(root, 'node_modules/fuse.js/dist/fuse.basic.min.mjs');
const fuseOutJs = path.join(publicRoot, 'static/js/fuse.min.js');
if (esbuild && fs.existsSync(fuseSrcMjs)) {
    const builtFuse = await esbuild.build({
        stdin: {
            contents: `import Fuse from './node_modules/fuse.js/dist/fuse.basic.min.mjs'; window.Fuse = Fuse;`,
            resolveDir: root,
            loader: 'js',
        },
        bundle: true,
        minify: true,
        format: 'iife',
        target: 'es2020',
        write: false,
    });
    if (builtFuse.outputFiles?.[0]) {
        writeIfChanged(fuseOutJs, builtFuse.outputFiles[0].contents);
    }
}

// Build combined core JS bundle (autoComplete + app.js) -> static/js/app.min.js
// Heavy optional libs (purify, morphdom, fuse) are lazy-loaded on demand.
const bundleSources = [
    'static/js/autoComplete.min.js',
    'static/js/app.js',
];
const bundleCombined = bundleSources
    .map((rel) => {
        const abs = path.join(publicRoot, rel);
        return fs.existsSync(abs) ? fs.readFileSync(abs, 'utf8') : '';
    })
    .filter(Boolean)
    .join('\n;\n');
const jsOutPath = path.join(publicRoot, 'static/js/app.min.js');
const bundleMin = esbuild
    ? (await esbuild.transform(bundleCombined, { loader: 'js', minify: true, target: 'es2020' })).code
    : minifyJs(bundleCombined);
// Syntax-check generated JS before writing
new vm.Script(bundleMin, { filename: 'static/js/app.min.js' });
writeIfChanged(jsOutPath, bundleMin);

console.log(`CSS Engine: ${lightningcss ? 'lightningcss' : (esbuild ? 'esbuild' : 'fallback')}`);
console.log(`JS Engine:  ${esbuild ? 'esbuild' : 'fallback'}`);
console.log(`CSS:    ${cssSources.join(' + ')} (${cssCombined.length} B) -> ${cssOutPath} (${cssMin.length} B, -${(((cssCombined.length - cssMin.length) / cssCombined.length) * 100).toFixed(1)}%)`);
console.log(`JS:     ${bundleSources.join(' + ')} (${bundleCombined.length} B) -> ${jsOutPath} (${bundleMin.length} B, -${(((bundleCombined.length - bundleMin.length) / bundleCombined.length) * 100).toFixed(1)}%)`);

// Build standalone seasonal effects script (loaded only when site_effect != 'none')
const effectsInPath = path.join(publicRoot, 'static/js/effects.js');
const effectsOutPath = path.join(publicRoot, 'static/js/effects.min.js');
if (fs.existsSync(effectsInPath)) {
    const effectsSrc = fs.readFileSync(effectsInPath, 'utf8');
    const effectsMin = esbuild
        ? (await esbuild.transform(effectsSrc, { loader: 'js', minify: true, target: 'es2020' })).code
        : minifyJs(effectsSrc);
    new vm.Script(effectsMin, { filename: 'static/js/effects.min.js' });
    writeIfChanged(effectsOutPath, effectsMin);
    console.log(`FX:     ${effectsInPath} (${effectsSrc.length} B) -> ${effectsOutPath} (${effectsMin.length} B, -${(((effectsSrc.length - effectsMin.length) / effectsSrc.length) * 100).toFixed(1)}%)`);
}

// Build standalone moderation panel script (loaded only on /modpanel/*)
const modpanelInPath = path.join(publicRoot, 'static/js/modpanel.js');
const modpanelOutPath = path.join(publicRoot, 'static/js/modpanel.min.js');
if (fs.existsSync(modpanelInPath)) {
    const modpanelSrc = fs.readFileSync(modpanelInPath, 'utf8');
    const modpanelMin = esbuild
        ? (await esbuild.transform(modpanelSrc, { loader: 'js', minify: true, target: 'es2020' })).code
        : minifyJs(modpanelSrc);
    new vm.Script(modpanelMin, { filename: 'static/js/modpanel.min.js' });
    writeIfChanged(modpanelOutPath, modpanelMin);
    console.log(`MOD:    ${modpanelInPath} (${modpanelSrc.length} B) -> ${modpanelOutPath} (${modpanelMin.length} B, -${(((modpanelSrc.length - modpanelMin.length) / modpanelSrc.length) * 100).toFixed(1)}%)`);
}

// Subset Bootstrap Icons (WOFF2 + CSS) to only icons used in code + safelist
let subsetFont = null;
try {
    subsetFont = (await import('subset-font')).default;
} catch {
    subsetFont = null;
}

const biDir = path.join(publicRoot, 'static/css/icon');
const biMapPath = path.join(biDir, 'bootstrap-icons.json');
const biMasterFontPath = path.join(biDir, 'fonts/bootstrap-icons.woff2');
const biSubsetFontPath = path.join(biDir, 'fonts/bootstrap-icons.subset.woff2');
const biMinCssPath = path.join(biDir, 'bootstrap-icons.min.css');
const biSafelistPath = path.join(root, 'bin/bootstrap_icons_safelist.json');
let biSubsetFontManifestEntry = null;

if (subsetFont && fs.existsSync(biMapPath) && fs.existsSync(biMasterFontPath)) {
    const iconMap = JSON.parse(fs.readFileSync(biMapPath, 'utf8'));
    const allIconCount = Object.keys(iconMap).length;
    const usedIcons = new Set();

    if (fs.existsSync(biSafelistPath)) {
        const safelist = JSON.parse(fs.readFileSync(biSafelistPath, 'utf8'));
        for (const name of safelist) {
            if (Object.hasOwn(iconMap, name)) usedIcons.add(name);
        }
    }

    const skipDirs = new Set(['vendor', 'node_modules', 'cache', '.git']);
    const scanPaths = [
        path.join(root, 'view'),
        path.join(root, 'backend/app'),
        path.join(root, 'backend/pages'),
        path.join(publicRoot, 'static/js/app.js'),
        path.join(publicRoot, 'static/js/modpanel.js'),
        path.join(publicRoot, 'static/css/app.css'),
        path.join(publicRoot, 'offline.html'),
    ];
    const reBiClass = /\bbi-([a-z0-9-]+)\b/g;
    const reIconAttr = /(?:icon['"]?\s*(?:=>|:|=)|return\s+)['"](?:bi\s+)?(?:bi-)?([a-z0-9-]+)['"]/gi;

    const scanFile = (filePath) => {
        const ext = path.extname(filePath).toLowerCase();
        if (!['.latte', '.php', '.js', '.css', '.html'].includes(ext)) return;
        const content = fs.readFileSync(filePath, 'utf8');
        for (const re of [reBiClass, reIconAttr]) {
            re.lastIndex = 0;
            let m;
            while ((m = re.exec(content)) !== null) {
                const candidate = m[1];
                if (Object.hasOwn(iconMap, candidate)) {
                    usedIcons.add(candidate);
                }
            }
        }
    };

    const walkScan = (target) => {
        if (!fs.existsSync(target)) return;
        const stat = fs.statSync(target);
        if (stat.isFile()) {
            scanFile(target);
            return;
        }
        for (const entry of fs.readdirSync(target, { withFileTypes: true })) {
            if (entry.isDirectory()) {
                if (skipDirs.has(entry.name)) continue;
                walkScan(path.join(target, entry.name));
            } else if (entry.isFile()) {
                scanFile(path.join(target, entry.name));
            }
        }
    };

    for (const p of scanPaths) walkScan(p);

    const sortedIcons = [...usedIcons].sort();
    const fullFontBuf = fs.readFileSync(biMasterFontPath);
    const glyphText = sortedIcons.map((name) => String.fromCodePoint(iconMap[name])).join('');
    const subsetBuf = await subsetFont(fullFontBuf, glyphText, { targetFormat: 'woff2' });
    writeIfChanged(biSubsetFontPath, subsetBuf);

    const subsetFontMtime = Math.floor(fs.statSync(biSubsetFontPath).mtimeMs / 1000);
    const subsetFontSri = `sha384-${crypto.createHash('sha384').update(subsetBuf).digest('base64')}`;
    biSubsetFontManifestEntry = { mtime: subsetFontMtime, sri: subsetFontSri };

    const biPrevCssSize = fs.existsSync(biMinCssPath) ? fs.statSync(biMinCssPath).size : 0;
    const iconRules = sortedIcons
        .map((name) => `.bi-${name}::before{content:"\\${iconMap[name].toString(16)}"}`)
        .join('\n');
    const rawBiCss = [
        `@charset "UTF-8";`,
        `@font-face{font-display:block;font-family:"bootstrap-icons";src:url("fonts/bootstrap-icons.subset.woff2?v=${subsetFontMtime}") format("woff2")}`,
        `.bi::before,[class^="bi-"]::before,[class*=" bi-"]::before{display:inline-block;font-family:"bootstrap-icons"!important;font-style:normal;font-weight:400!important;font-variant:normal;text-transform:none;line-height:1;vertical-align:-.125em;-webkit-font-smoothing:antialiased;-moz-osx-font-smoothing:grayscale}`,
        iconRules,
    ].join('\n');
    const minBiCss = esbuild
        ? (await esbuild.transform(rawBiCss, { loader: 'css', minify: true })).code
        : minifyCss(rawBiCss);
    writeIfChanged(biMinCssPath, minBiCss);

    console.log(`Icons:  ${sortedIcons.length} / ${allIconCount} icons kept`);
    console.log(`Icons:  bootstrap-icons.woff2 (${fullFontBuf.length} B) -> bootstrap-icons.subset.woff2 (${subsetBuf.length} B, -${(((fullFontBuf.length - subsetBuf.length) / fullFontBuf.length) * 100).toFixed(1)}%)`);
    console.log(`Icons:  bootstrap-icons.min.css (${biPrevCssSize} B) -> (${Buffer.byteLength(minBiCss, 'utf8')} B)`);
}

// Pre-compress production static assets (.br and .gz) for Apache/Nginx static compression
const precompressTargets = [
    'static/css/app.min.css',
    'static/css/bootstrap.min.css',
    'static/css/icon/bootstrap-icons.min.css',
    'static/css/uPlot.min.css',
    'static/css/glightbox.min.css',
    'static/js/app.min.js',
    'static/js/bootstrap.bundle.min.js',
    'static/js/autoComplete.min.js',
    'static/js/purify.min.js',
    'static/js/fuse.min.js',
    'static/js/uPlot.iife.min.js',
    'static/js/Sortable.min.js',
    'static/js/morphdom.min.js',
    'static/js/glightbox.min.js',
    'static/js/effects.min.js',
    'static/js/modpanel.min.js',
    'static/js/htmx.min.js',
];

for (const rel of precompressTargets) {
    const abs = path.join(publicRoot, rel);
    if (!fs.existsSync(abs)) continue;
    const srcMtimeMs = fs.statSync(abs).mtimeMs;
    const brPath = abs + '.br';
    const gzPath = abs + '.gz';
    const needBr = !fs.existsSync(brPath) || fs.statSync(brPath).mtimeMs < srcMtimeMs;
    const needGz = !fs.existsSync(gzPath) || fs.statSync(gzPath).mtimeMs < srcMtimeMs;
    if (needBr || needGz) {
        const raw = fs.readFileSync(abs);
        if (needBr) {
            const br = zlib.brotliCompressSync(raw, {
                params: { [zlib.constants.BROTLI_PARAM_QUALITY]: 11 },
            });
            writeIfChanged(brPath, br);
        }
        if (needGz) {
            const gz = zlib.gzipSync(raw, { level: 9 });
            writeIfChanged(gzPath, gz);
        }
        const brLen = fs.existsSync(brPath) ? fs.statSync(brPath).size : 0;
        const gzLen = fs.existsSync(gzPath) ? fs.statSync(gzPath).size : 0;
        console.log(`Precompressed ${rel}: raw=${raw.length} B, br=${brLen} B, gz=${gzLen} B`);
    }
}

// Generate OPcache-friendly static asset mtime + SRI (SHA-384) manifest
const manifest = {};
for (const dir of ['static/css', 'static/css/icon', 'static/js']) {
    const absDir = path.join(publicRoot, dir);
    if (!fs.existsSync(absDir)) continue;
    for (const entry of fs.readdirSync(absDir, { withFileTypes: true })) {
        if (!entry.isFile()) continue;
        if (/\.(br|gz|map|html|svg|png|jpe?g|gif|webp|woff2?|ttf|eot)$/i.test(entry.name)) continue;
        const absFile = path.join(absDir, entry.name);
        const mtime = Math.floor(fs.statSync(absFile).mtimeMs / 1000);
        const rawBytes = fs.readFileSync(absFile);
        const sha384 = crypto.createHash('sha384').update(rawBytes).digest('base64');
        manifest[`/${dir}/${entry.name}`] = { mtime, sri: `sha384-${sha384}` };
    }
}
if (biSubsetFontManifestEntry) {
    manifest['/static/css/icon/fonts/bootstrap-icons.subset.woff2'] = biSubsetFontManifestEntry;
}
const manifestDir = path.join(root, 'cache/config');
fs.mkdirSync(manifestDir, { recursive: true });
const manifestLines = Object.keys(manifest).sort().map(
    (k) => `    ${JSON.stringify(k)} => ['mtime' => ${manifest[k].mtime}, 'sri' => ${JSON.stringify(manifest[k].sri)}],`
);
fs.writeFileSync(
    path.join(manifestDir, 'assets_manifest.php'),
    `<?php\nreturn [\n${manifestLines.join('\n')}\n];\n`,
    'utf8'
);
console.log(`Generated cache/config/assets_manifest.php (${manifestLines.length} assets)`);
