'use strict';

const path = require('path');
const { chromium } = require('playwright');

const VIEWBOX = { width: 960, height: 420 };

// Per-asset configuration. Scene-presence markers live here; a later task
// extends this array with a second asset case.
const ASSETS = [
    {
        name: 'product-story',
        file: 'site/public/demo/product-story.svg',
        viewBox: VIEWBOX,
        fontFamily: 'Instrument Sans',
        fontFamilies: ['Instrument Sans', 'JetBrains Mono'],
        pills: [
            { label: /^PERSISTENT$/, pill: 'chip1' },
            { label: /^REGENERATABLE$/, pill: 'chip2' },
            { label: /^DERIVED$/, pill: 'chip3' },
            { label: /\/volumes\/postgres/, container: 'row-box inc-1' },
            { label: /\/tmp\/transcode/, container: 'row-box inc-2' },
            { label: /\/srv\/app\/node_modules/, container: 'row-box exc-1' },
            { label: /\/volumes\/postgres/, container: 'row-box ver-1' },
            { label: /\/tmp\/transcode/, container: 'row-box ver-2' },
        ],
        markers: {
            25: [
                { kind: 'text', match: /server-01/i, label: 'server label' },
                { kind: 'text', match: /\/var\/lib\/docker\/volumes\/postgres/, label: 'mount row 1' },
                { kind: 'text', match: /\/srv\/app\/node_modules/, label: 'mount row 2' },
                { kind: 'text', match: /\/tmp\/transcode/, label: 'mount row 3' },
            ],
            50: [
                { kind: 'text', match: /^PERSISTENT$/, label: 'chip PERSISTENT' },
                { kind: 'text', match: /^REGENERATABLE$/, label: 'chip REGENERATABLE' },
                { kind: 'text', match: /^DERIVED$/, label: 'chip DERIVED' },
                { kind: 'text', match: /^EXPLICIT$/, label: 'tier EXPLICIT' },
                { kind: 'text', match: /^CONFIDENT$/, label: 'tier CONFIDENT' },
                { kind: 'text', match: /^LIKELY$/, label: 'tier LIKELY' },
                { kind: 'text', match: /named volume with app data/, label: 'reason line 1' },
                { kind: 'text', match: /package cache, rebuildable/, label: 'reason line 2' },
                { kind: 'text', match: /scratch output, derived/, label: 'reason line 3' },
            ],
            65: [
                { kind: 'text', match: /INCLUDED\s*\(\s*2\s*\)/i, label: 'INCLUDED (2)' },
                { kind: 'text', match: /EXCLUDED\s*\(\s*1\s*\)/i, label: 'EXCLUDED (1)' },
                { kind: 'text', match: /37\.2\s*GB/, label: '37.2 GB counter' },
                { kind: 'text', match: /^S3$/, label: 'S3 block' },
            ],
            75: [
                { kind: 'text', match: /restoring 2 volumes/i, label: 'progress track' },
                { kind: 'text', match: /Recovery Score/i, label: 'score label' },
                { kind: 'text', match: /^(0|25|50|75|100)$/, label: 'score counter' },
            ],
            90: [
                { kind: 'text', match: /^100$/, label: 'score at 100' },
                { kind: 'element', selector: 'tick', label: 'green verified tick' },
            ],
        },
    },
];

const BACKGROUNDS = [
    { name: 'light', value: '#ffffff' },
    { name: 'dark', value: '#18181b' },
];

const PERCENTS = [25, 50, 65, 75, 90];

// Evidence frames captured on every run (untracked in .foreman/scratch, never committed).
const FRAME_LABEL = { 'product-story': 'demo' };
const REQUIRED_FRAMES = [
    { asset: 'product-story', percent: 50 },
    { asset: 'product-story', percent: 65 },
    { asset: 'product-story', percent: 75 },
];
function requiredFrame(assetName, percent) {
    return REQUIRED_FRAMES.some((f) => f.asset === assetName && f.percent === percent);
}

function firstFamily(fontFamily) {
    let s = (fontFamily || '').trim();
    if ((s.startsWith('"') && s.endsWith('"')) || (s.startsWith("'") && s.endsWith("'"))) {
        s = s.slice(1, -1);
    }
    const first = s.split(',')[0].trim();
    return first.replace(/^["']|["']$/g, '').trim().toLowerCase();
}

function parseColor(str) {
    const m = (str || '').match(/rgba?\((\d+),\s*(\d+),\s*(\d+)/);
    if (m) return [+m[1], +m[2], +m[3]];
    if (str && str.trim().startsWith('#')) {
        let h = str.trim().slice(1);
        if (h.length === 3) h = h.split('').map((c) => c + c).join('');
        return [parseInt(h.slice(0, 2), 16), parseInt(h.slice(2, 4), 16), parseInt(h.slice(4, 6), 16)];
    }
    return [0, 0, 0];
}

function luminance(r, g, b) {
    const conv = (v) => {
        v /= 255;
        return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
    };
    return 0.2126 * conv(r) + 0.7152 * conv(g) + 0.0722 * conv(b);
}

function visibleTexts(snapshot) {
    return (snapshot.texts || []).filter((t) => (t.effOpacity || 0) > 0.5);
}

function checkSingleScene(snapshot) {
    const visible = (snapshot.sceneRoots || []).filter((s) => (s.opacity || 0) > 0.5);
    const pass = visible.length === 1;
    return { name: 'single-scene-root', pass, detail: pass ? '' : `found ${visible.length}` };
}

function checkNoTextOverlap(snapshot) {
    const texts = visibleTexts(snapshot);
    const pairs = [];
    for (let i = 0; i < texts.length; i++) {
        for (let j = i + 1; j < texts.length; j++) {
            const a = texts[i].bbox;
            const b = texts[j].bbox;
            if (!a || !b) continue;
            const ox = Math.min(a.x + a.width, b.x + b.width) - Math.max(a.x, b.x);
            const oy = Math.min(a.y + a.height, b.y + b.height) - Math.max(a.y, b.y);
            if (ox > 1 && oy > 1) pairs.push([texts[i].text, texts[j].text]);
        }
    }
    const pass = pairs.length === 0;
    return { name: 'no-text-overlap', pass, detail: pass ? '' : `${pairs.length} overlap(s): ${pairs[0].join(' vs ')}` };
}

function checkFonts(snapshot) {
    const texts = visibleTexts(snapshot);
    const bad = [];
    for (const t of texts) {
        const f = firstFamily(t.fontFamily);
        const ok = (/mono|sans/i.test(f)) && f !== 'serif';
        if (!ok) bad.push(`${JSON.stringify(t.text)} -> ${f}`);
    }
    const pass = bad.length === 0;
    return { name: 'font-resolution', pass, detail: pass ? '' : bad.slice(0, 3).join('; ') };
}

function checkSceneMarkers(snapshot, asset, percent) {
    const markers = (asset.markers && asset.markers[percent]) || [];
    const vTexts = visibleTexts(snapshot);
    const missing = [];
    for (const m of markers) {
        if (m.kind === 'text') {
            const found = vTexts.some((t) => m.match.test(t.text));
            if (!found) missing.push(m.label);
        } else if (m.kind === 'element') {
            const found = (snapshot.elements || []).some((el) => (el.effOpacity || 0) > 0.5 && (el.className || '').split(/\s+/).includes(m.selector));
            if (!found) missing.push(m.label);
        }
    }
    const pass = missing.length === 0;
    return { name: 'scene-markers', pass, detail: pass ? '' : `missing: ${missing.join(', ')}` };
}

function checkHeadingContrast(snapshot, bg) {
    const bgRgb = parseColor(bg);
    const Lbg = luminance(bgRgb[0], bgRgb[1], bgRgb[2]);
    const headings = (snapshot.texts || []).filter((t) => t.isHeading && (t.effOpacity || 0) > 0.5);
    const bad = [];
    for (const h of headings) {
        const Lh = luminance(...parseColor(h.fill || h.color));
        const lighter = Math.max(Lh, Lbg);
        const darker = Math.min(Lh, Lbg);
        const ratio = (lighter + 0.05) / (darker + 0.05);
        if (ratio < 3.0) bad.push(`${h.text}: ${ratio.toFixed(2)}`);
    }
    const pass = headings.length > 0 && bad.length === 0;
    const detail = headings.length === 0 ? 'no headings visible' : (bad.length ? bad.join('; ') : '');
    return { name: 'heading-contrast', pass, detail };
}

function checkInBounds(snapshot, viewBox) {
    const W = viewBox.width;
    const H = viewBox.height;
    const tol = 1;
    const out = [];
    for (const el of snapshot.elements || []) {
        if (!el.bbox) continue;
        if ((el.effOpacity || 0) <= 0) continue;
        const b = el.bbox;
        if (b.x < -tol || b.y < -tol || b.x + b.width > W + tol || b.y + b.height > H + tol) {
            out.push(`${el.tag} (${b.x.toFixed(0)},${b.y.toFixed(0)},${b.width.toFixed(0)},${b.height.toFixed(0)})`);
        }
    }
    const pass = out.length === 0;
    return { name: 'in-bounds', pass, detail: pass ? '' : out.slice(0, 3).join('; ') };
}

function checkFontEmbedded(snapshot, asset) {
    const fonts = snapshot.fonts || [];
    const families = (asset && asset.fontFamilies) || ['Instrument Sans'];
    const missing = families.filter((fam) => !fonts.some((f) => (f.family || '').toLowerCase().includes(fam.toLowerCase()) && f.status === 'loaded'));
    const pass = missing.length === 0;
    return { name: 'font-embedded', pass, detail: pass ? '' : 'missing/unloaded: ' + missing.join(', ') };
}

function hasClass(el, cls) {
    const tokens = String(cls || '').trim().split(/\s+/).filter(Boolean);
    const hay = ' ' + (el.className || '') + ' ';
    return tokens.length > 0 && tokens.every((t) => hay.includes(' ' + t + ' '));
}

// pill-fit: each configured chip's label text must sit inside its pill rect
// (±2px tolerance), and no visible text may intersect a pill rect it does not
// belong to (>1px overlap on both axes). This catches path labels running
// under chips, which text-vs-text checks cannot see.
function checkPillFit(snapshot, asset) {
    const pills = (asset.pills || []);
    const vTexts = visibleTexts(snapshot);
    const visiblePills = (snapshot.elements || []).filter((el) => {
        return (el.effOpacity || 0) > 0.5 && el.bbox && pills.some((p) => p.pill && hasClass(el, p.pill));
    });
    const visibleContainers = (snapshot.elements || []).filter((el) => {
        return (el.effOpacity || 0) > 0.5 && el.bbox && pills.some((p) => p.container && hasClass(el, p.container));
    });
    const pillFor = (el) => pills.find((p) => p.pill && hasClass(el, p.pill));
    const containerFor = (el) => pills.find((p) => p.container && hasClass(el, p.container));
    let fail = '';
    for (const p of pills) {
        const cls = p.pill || p.container;
        const pool = p.pill ? visiblePills : visibleContainers;
        const rect = pool.find((el) => hasClass(el, cls));
        if (!rect) continue; // not painted at this sampled moment
        const text = vTexts.find((t) => t.bbox && p.label.test(t.text));
        if (!text) { fail = `missing visible label for ${cls}`; break; }
        const t = text.bbox;
        const r = rect.bbox;
        const tol = 2;
        if (!(t.x >= r.x - tol && t.y >= r.y - tol &&
              t.x + t.width <= r.x + r.width + tol &&
              t.y + t.height <= r.y + r.height + tol)) {
            fail = `${cls} label not contained in its container (±2px)`;
            break;
        }
    }
    if (!fail) {
        outer: for (const t of vTexts) {
            if (!t.bbox) continue;
            const b = t.bbox;
            for (const r of visiblePills) {
                const pc = pillFor(r);
                if (pc && pc.label.test(t.text)) continue;
                const ox = Math.min(b.x + b.width, r.bbox.x + r.bbox.width) - Math.max(b.x, r.bbox.x);
                const oy = Math.min(b.y + b.height, r.bbox.y + r.bbox.height) - Math.max(b.y, r.bbox.y);
                if (ox > 1 && oy > 1) {
                    fail = `${JSON.stringify(t.text)} intersects ${r.className}`;
                    break outer;
                }
            }
        }
    }
    return { name: 'pill-fit', pass: !fail, detail: fail };
}

async function collectSnapshot(page) {
    return page.evaluate(() => {
        const svg = document.querySelector('svg');
        const svgRect = svg.getBoundingClientRect();
        function relRect(el) {
            const r = el.getBoundingClientRect();
            return { x: r.left - svgRect.left, y: r.top - svgRect.top, width: r.width, height: r.height };
        }
        function effOpacity(el) {
            let op = 1;
            let cur = el;
            while (cur && cur !== document.documentElement) {
                const o = parseFloat(getComputedStyle(cur).opacity);
                if (!isNaN(o)) op *= o;
                cur = cur.parentElement;
            }
            return op;
        }
        const sceneRoots = Array.from(svg.querySelectorAll('g.scene')).map((g) => ({
            className: g.getAttribute('class') || '',
            opacity: parseFloat(getComputedStyle(g).opacity) || 0,
        }));
        const texts = Array.from(svg.querySelectorAll('text')).map((t) => ({
            text: (t.textContent || '').trim(),
            opacity: parseFloat(getComputedStyle(t).opacity) || 0,
            effOpacity: effOpacity(t),
            fontFamily: getComputedStyle(t).fontFamily || '',
            bbox: relRect(t),
            isHeading: (t.getAttribute('class') || '').split(/\s+/).includes('heading'),
            color: getComputedStyle(t).color || '',
            fill: getComputedStyle(t).fill || '',
        }));
        const elements = Array.from(svg.querySelectorAll('*')).filter((el) => {
            if (el === svg) return false;
            const tag = el.tagName.toUpperCase();
            if (['STYLE', 'DEFS', 'SCRIPT', 'TITLE', 'DESC', 'METADATA'].includes(tag)) return false;
            return true;
        }).map((el) => {
            const r = el.getBoundingClientRect();
            const bbox = r.width === 0 && r.height === 0 ? null : relRect(el);
            return {
                tag: el.tagName,
                className: el.getAttribute('class') || '',
                opacity: parseFloat(getComputedStyle(el).opacity) || 0,
                effOpacity: effOpacity(el),
                bbox,
            };
        });
        return {
            sceneRoots,
            texts,
            elements,
            fonts: Array.from(document.fonts).map((f) => ({ family: f.family, status: f.status })),
            viewBox: {
                width: (svg.viewBox && svg.viewBox.baseVal && svg.viewBox.baseVal.width) || 960,
                height: (svg.viewBox && svg.viewBox.baseVal && svg.viewBox.baseVal.height) || 420,
            },
        };
    });
}

async function freeze(page, percent, duration) {
    const ms = (percent / 100) * (duration || 10000);
    await page.evaluate((t) => {
        document.getAnimations().forEach((a) => {
            try { a.pause(); a.currentTime = t; } catch (e) { /* ignore */ }
        });
    }, ms);
    await page.waitForTimeout(100);
}

(async () => {
    let totalChecks = 0;
    let passedChecks = 0;
    let failures = 0;
    const browser = await chromium.launch();
    try {
        for (const asset of ASSETS) {
            const fileUrl = 'file://' + path.resolve(__dirname, '..', asset.file);
            const percents = asset.percents || PERCENTS;
            for (const percent of percents) {
                for (const bg of BACKGROUNDS) {
                    const page = await browser.newPage();
                    await page.goto(fileUrl);
                    await page.waitForTimeout(500);
                    await freeze(page, percent, asset.duration);
                    await page.evaluate(() => document.fonts.ready).catch(() => {});
                    await page.waitForTimeout(200);
                    const snapshot = await collectSnapshot(page);

                    if (requiredFrame(asset.name, percent)) {
                        try {
                            await page.setViewportSize(asset.viewBox);
                            await page.evaluate((b) => {
                                document.documentElement.style.background = b;
                            }, bg.value);
                            await page.waitForTimeout(100);
                            const outDir = path.resolve(__dirname, '..', '..', '..', 'scratch');
                            const fs = require('fs');
                            fs.mkdirSync(outDir, { recursive: true });
                            const outPath = path.resolve(outDir, `${FRAME_LABEL[asset.name]}-${percent}-${bg.name}.png`);
                            await page.screenshot({ path: outPath, fullPage: true });
                            console.log(`FRAME ${outPath}`);
                        } catch (err) {
                            console.warn(`frame capture failed for ${asset.name} ${percent}% ${bg.name}: ${err.message}`);
                        }
                    }

                    const checks = [
                        checkSingleScene(snapshot),
                        checkNoTextOverlap(snapshot),
                        checkFonts(snapshot),
                        checkSceneMarkers(snapshot, asset, percent),
                        checkHeadingContrast(snapshot, bg.value),
                        checkInBounds(snapshot, asset.viewBox),
                        checkFontEmbedded(snapshot, asset),
                        checkPillFit(snapshot, asset),
                    ];

                    console.log(`SAMPLE ${asset.name} ${percent}% ${bg.name}`);
                    for (const c of checks) {
                        totalChecks += 1;
                        if (c.pass) passedChecks += 1;
                        else failures += 1;
                        console.log(`  ${c.name}: ${c.pass ? 'PASS' : 'FAIL'}${c.detail ? ' - ' + c.detail : ''}`);
                    }
                    const samplePass = checks.every((c) => c.pass);
                    console.log(`  => ${samplePass ? 'PASS' : 'FAIL'}`);

                    await page.close();
                }
            }
        }
    } finally {
        await browser.close();
    }

    console.log(`TOTAL ${passedChecks}/${totalChecks} ${failures === 0 ? 'PASS' : 'FAIL'}`);
    process.exitCode = failures === 0 ? 0 : 1;
})().catch((err) => {
    console.error(err && err.stack ? err.stack : err);
    process.exitCode = 1;
});