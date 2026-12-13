import { test, expect, chromium } from '@playwright/test';
import { mkdtemp, rm } from 'node:fs/promises';
import { resolve, sep } from 'node:path';

async function ready(page, count = 1) {
    await page.evaluate(() => navigator.serviceWorker.ready);
    await page.waitForFunction(() => navigator.serviceWorker.controller !== null);
    if (count) await expect.poll(() => page.evaluate(async () => (await (await caches.open('meteo-v2-weather-v1')).keys()).length)).toBe(count);
}

test.beforeEach(async ({ request }) => { await request.get('/__revision'); });
test.afterEach(async ({ page }) => {
    // All application assets and test pages are local; provider calls fail closed in PHP.
    expect(await page.evaluate(() => performance.getEntriesByType('resource').filter(resource => /rapidapi|nominatim/.test(resource.name)))).toEqual([]);
});

test('manifest, icon dimensions, installability and installation consume no weather navigation', async ({ request }) => {
    // Chrome disables installation in Playwright's usual incognito contexts.
    const profile = await mkdtemp(resolve('var/pwa-profile-'));
    const context = await chromium.launchPersistentContext(profile, { channel: 'chrome', headless: true });
    const page = await context.newPage();
    try {
    const before = (await (await request.get('/__requests')).json()).filter(row => row.path.startsWith('/?')).length;
    await page.goto('/?ville=Nancy');
    await ready(page);
    const manifest = await (await request.get('/manifest.webmanifest')).json();
    expect(manifest).toMatchObject({ name: 'Météo V2', display: 'standalone', start_url: '/', scope: '/' });
    for (const [file, size] of [['icon-192.png', 192], ['icon-512.png', 512], ['apple-touch-icon.png', 180]]) {
        const dimensions = await page.evaluate(src => new Promise(resolve => {
            const image = new Image(); image.onload = () => resolve([image.naturalWidth, image.naturalHeight]); image.src = src;
        }), '/assets/icons/pwa/' + file);
        expect(dimensions).toEqual([size, size]);
    }
    const cdp = await page.context().newCDPSession(page);
    expect((await cdp.send('Page.getAppManifest')).errors).toEqual([]);
    expect((await cdp.send('Page.getInstallabilityErrors')).installabilityErrors).toEqual([]);
    const after = (await (await request.get('/__requests')).json()).filter(row => row.path.startsWith('/?')).length;
    expect(after - before).toBe(1);
    } finally {
        await context.close();
        if (profile.startsWith(resolve('var') + sep)) await rm(profile, { recursive: true, force: true });
    }
});

test('offline pages keep their city, dates, favorites and theme; unknown cities never reuse another city', async ({ page, context }) => {
    await page.goto('/?ville=Nancy');
    await ready(page);
    await page.locator('[data-save-favorite]').click();
    await page.selectOption('#theme-choice', 'dark');
    await page.goto('/?ville=Lyon');
    await ready(page, 2);
    await context.setOffline(true);
    await page.goto('/?ville=Nancy');
    await expect(page.locator('h1')).toHaveText('Nancy');
    await expect(page.locator('#pwa-offline-notice')).toBeVisible();
    await expect(page.locator('.data-badge')).toContainText('Données anciennes');
    await expect(page.locator('[data-pwa-alerts]')).toBeHidden();
    expect(await page.locator('form[action*="/weather/sections/"]').count()).toBe(0);
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    await expect(page.locator('.data-footnote time')).toHaveAttribute('datetime', '2026-11-09T10:00:00Z');
    await page.locator('[data-favorites] summary').click();
    await expect(page.locator('[data-favorites-list]')).toContainText('Nancy');
    await page.goto('/?ville=Lyon');
    await expect(page.locator('h1')).toHaveText('Lyon');
    await page.goto('/?ville=Inconnue');
    await expect(page.getByText('Prévisions indisponibles hors connexion', { exact: true })).toBeVisible();
    await expect(page.locator('h1')).toHaveCount(0);
});

test('HTTP errors are never cached as forecasts; expired snapshots fall back to the empty state', async ({ page, context }) => {
    await page.goto('/?ville=Ancienne');
    await ready(page);
    await expect(page.getByText('Ces prévisions datent un peu.', { exact: true })).toBeVisible();
    await page.goto('/?ville=Erreur');
    await ready(page);
    await expect(page.locator('body')).not.toHaveAttribute('data-weather-page');
    await page.evaluate(async () => {
        const cache = await caches.open('meteo-v2-weather-v1');
        for (const key of await cache.keys()) {
            const response = await cache.match(key);
            const headers = new Headers(response.headers);
            headers.set('X-Meteo-Saved-At', String(Date.now() - 8 * 86400000));
            await cache.put(key, new Response(await response.text(), { headers }));
        }
    });
    await context.setOffline(true);
    await page.goto('/?ville=Erreur');
    await expect(page.getByText('Prévisions indisponibles hors connexion', { exact: true })).toBeVisible();
    await page.goto('/?ville=Ancienne');
    await expect(page.getByText('Prévisions indisponibles hors connexion', { exact: true })).toBeVisible();
});

test('GPS is requested only on click and rounded; cache never stores coordinates or CSRF tokens', async ({ page, context }) => {
    await context.grantPermissions(['geolocation']);
    await context.setGeolocation({ latitude: 48.69214567, longitude: 6.18444321 });
    await page.goto('/?ville=Nancy');
    await ready(page);
    await expect(page).toHaveURL(/ville=Nancy/);
    await page.locator('[data-geolocation]').click();
    await expect(page).toHaveURL(/lat=48.6921&lon=6.1844/);
    await expect(page.locator('h1')).toHaveText('Nancy GPS');
    await ready(page, 2);
    const saved = await page.evaluate(async () => {
        const cache = await caches.open('meteo-v2-weather-v1');
        return Promise.all((await cache.keys()).map(async key => ({ url: key.url, html: await (await cache.match(key)).text() })));
    });
    for (const item of saved) {
        expect(item.url).not.toMatch(/48\.6921|6\.1844|lat=|lon=/);
        expect(item.html).not.toMatch(/name="(?:lat|lon|_token)"/);
    }
    await context.setOffline(true);
    await page.reload();
    await expect(page.locator('h1')).toHaveText('Nancy GPS');
    await expect(page.locator('#pwa-offline-notice')).toBeVisible();
});

for (const [code, message] of [[1, 'Localisation refusée'], [2, 'Impossible de déterminer'], [3, 'La localisation a pris trop de temps']]) {
    test('GPS failure ' + code + ' retains manual search', async ({ page }) => {
        await page.addInitScript(value => {
            navigator.geolocation.getCurrentPosition = (_success, failure) => failure({ code: value });
        }, code);
        await page.goto('/?ville=Nancy');
        await page.locator('[data-geolocation]').click();
        await expect(page.locator('#interaction-status')).toContainText(message);
        await expect(page.locator('#city-search')).toBeEditable();
        await expect(page.locator('[data-geolocation]')).toBeEnabled();
        await expect(page).toHaveURL(/ville=Nancy/);
    });
}

test('installation prompt button is consumed once and hidden afterwards', async ({ page }) => {
    await page.goto('/offline');
    await ready(page, 0);
    await page.evaluate(() => {
        window.promptCalls = 0;
        const event = new Event('beforeinstallprompt', { cancelable: true });
        event.prompt = async () => { window.promptCalls++; };
        event.userChoice = Promise.resolve({ outcome: 'dismissed' });
        window.dispatchEvent(event);
    });
    await expect(page.locator('[data-pwa-install]')).toBeVisible();
    await page.locator('[data-pwa-install]').click();
    await expect(page.locator('[data-pwa-install]')).toBeHidden();
    expect(await page.evaluate(() => window.promptCalls)).toBe(1);
});

test('missing GPS keeps the search usable', async ({ page }) => {
    await page.addInitScript(() => Object.defineProperty(navigator, 'geolocation', { value: undefined }));
    await page.goto('/?ville=Nancy');
    await page.locator('[data-geolocation]').click();
    await expect(page.locator('#interaction-status')).toContainText('La géolocalisation n’est pas disponible');
    await expect(page.locator('#city-search')).toBeEditable();
});

test('weather snapshot storage is bounded to ten separately identified places', async ({ page }) => {
    await page.goto('/?ville=Nancy');
    await ready(page);
    for (let index = 0; index < 11; index++) {
        await page.goto('/?ville=Ville' + String.fromCharCode(65 + index));
        await ready(page, Math.min(index + 2, 10));
    }
    expect(await page.evaluate(async () => (await (await caches.open('meteo-v2-weather-v1')).keys()).length)).toBe(10);
});

test('iPhone instructions appear only outside standalone mode (Chrome emulation)', async ({ browser }) => {
    for (const installed of [false, true]) {
        const context = await browser.newContext({ userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 Safari/604.1', viewport: { width: 375, height: 812 } });
        await context.addInitScript(value => Object.defineProperty(navigator, 'standalone', { get: () => value }), installed);
        const page = await context.newPage();
        await page.goto('http://localhost:8096/offline');
        if (installed) await expect(page.locator('[data-pwa-ios]')).toBeHidden();
        else await expect(page.locator('[data-pwa-ios]')).toBeVisible();
        await context.close();
    }
});

test('service worker update waits for the user, preserves forecasts and deletes only its static caches', async ({ page, request, context }) => {
    await page.goto('/?ville=Nancy');
    await ready(page);
    await page.evaluate(() => caches.open('unrelated-test-cache'));
    const before = (await (await request.get('/__requests')).json()).filter(row => row.path.startsWith('/?')).length;
    await request.get('/__revision?v=pwa-2');
    await page.evaluate(async () => (await navigator.serviceWorker.getRegistration()).update());
    await expect(page.locator('[data-pwa-update]')).toBeVisible();
    const waiting = (await (await request.get('/__requests')).json()).filter(row => row.path.startsWith('/?')).length;
    expect(waiting).toBe(before);
    await Promise.all([
        page.waitForEvent('framenavigated', frame => frame === page.mainFrame()),
        page.locator('[data-pwa-update]').click(),
    ]);
    await page.waitForLoadState();
    await expect.poll(() => page.evaluate(() => caches.keys())).toContain('meteo-v2-static-pwa-2');
    expect(await page.evaluate(() => caches.keys())).not.toContain('meteo-v2-static-pwa-1');
    expect(await page.evaluate(() => caches.keys())).toContain('unrelated-test-cache');
    await ready(page);
    await context.setOffline(true);
    await page.reload();
    await expect(page.locator('h1')).toHaveText('Nancy');
    await expect(page.locator('#pwa-offline-notice')).toBeVisible();
});

test('layout stays within the viewport at 320, 375, 768 and 1440 pixels', async ({ page }) => {
    await page.goto('/?ville=Nancy');
    await ready(page);
    await expect(page.locator('[data-pwa-update]')).toBeHidden();
    for (const width of [320, 375, 768, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
        await page.screenshot({ path: 'var/pwa-preview-' + width + '.png', fullPage: true });
    }
});
