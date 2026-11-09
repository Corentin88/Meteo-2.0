// Rasterize the existing cloud mark; no external image service or asset is used.
import { chromium } from '@playwright/test';
import { readFile } from 'node:fs/promises';

const browser = await chromium.launch({ channel: 'chrome' });
try {
    const page = await browser.newPage({ deviceScaleFactor: 1 });
    const svg = await readFile('public/assets/icons/pwa/icon.svg', 'utf8');
    for (const [size, name] of [[192, 'icon-192'], [512, 'icon-512'], [180, 'apple-touch-icon']]) {
        await page.setViewportSize({ width: size, height: size });
        await page.setContent('<style>html,body{margin:0;width:100%;height:100%}svg{display:block;width:100%;height:100%}</style>' + svg);
        await page.screenshot({ path: 'public/assets/icons/pwa/' + name + '.png' });
    }
} finally { await browser.close(); }
