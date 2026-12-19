#!/usr/bin/env node

import { mkdir } from 'node:fs/promises';
import path from 'node:path';
import { chromium } from 'playwright';

const usage = `Usage: node scripts/capture-shots.mjs --url <base> --out <dir> [options]

Options:
  --url <base>          Base URL to capture (required)
  --out <dir>           Output directory for screenshots (required)
  --paths <comma,list>  Comma-separated paths to capture (default: /)
  --label <name>        Filename label prefix (default: page)
  --help                Show this message

Captures full-page PNGs at 1440x900, 1280x800, 768x1024, and 390x844.
Files are named <label>-<route-slug>-<width>.png inside <dir>.
`;

function parseArgs(argv) {
    const options = {
        url: null,
        out: null,
        paths: '/',
        label: 'page',
    };

    for (let index = 0; index < argv.length; index += 1) {
        const arg = argv[index];
        if (arg === '--help' || arg === '-h') {
            console.log(usage);
            process.exit(0);
        }

        const key = arg.startsWith('--') ? arg.slice(2) : null;
        if (!key || !(key in options)) {
            throw new Error(`Unknown or incomplete argument: ${arg}\n\n${usage}`);
        }

        const value = argv[++index];
        if (!value || value.startsWith('--')) {
            throw new Error(`Missing value for --${key}\n\n${usage}`);
        }
        options[key] = value;
    }

    if (!options.url || !options.out) {
        throw new Error(`--url and --out are required.\n\n${usage}`);
    }

    return options;
}

function routeSlug(route) {
    const cleaned = route.replace(/^\/+|\/+$/g, '').replace(/[^\w-]+/g, '-');
    return cleaned || 'home';
}

function joinUrl(base, route) {
    return `${base.replace(/\/+$/, '')}/${route.replace(/^\/+/, '')}`;
}

const VIEWPORTS = [
    { width: 1440, height: 900 },
    { width: 1280, height: 800 },
    { width: 768, height: 1024 },
    { width: 390, height: 844 },
];

async function main() {
    const options = parseArgs(process.argv.slice(2));
    const outDir = path.resolve(options.out);
    const paths = options.paths.split(',').map((value) => value.trim()).filter(Boolean);
    if (paths.length === 0) {
        throw new Error('--paths must contain at least one path.');
    }

    await mkdir(outDir, { recursive: true });
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage();
        for (const route of paths) {
            for (const viewport of VIEWPORTS) {
                await page.setViewportSize(viewport);
                await page.goto(joinUrl(options.url, route), { waitUntil: 'networkidle' });

                const filename = `${options.label}-${routeSlug(route)}-${viewport.width}.png`;
                const outputPath = path.join(outDir, filename);
                await page.screenshot({ path: outputPath, fullPage: true });
                console.log(outputPath);
            }
        }
    } finally {
        await browser.close();
    }
}

main().catch((error) => {
    console.error(error instanceof Error ? error.message : error);
    process.exitCode = 1;
});
