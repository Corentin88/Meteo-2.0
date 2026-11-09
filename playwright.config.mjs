import { defineConfig } from '@playwright/test';

export default defineConfig({
    testDir: './tests/Frontend',
    testMatch: '*.spec.mjs',
    outputDir: 'var/playwright-results',
    workers: 1,
    use: { baseURL: 'http://localhost:8096', browserName: 'chromium', channel: 'chrome', headless: true },
    webServer: { command: 'node tests/Frontend/server.mjs', url: 'http://localhost:8096/offline', reuseExistingServer: false },
});
