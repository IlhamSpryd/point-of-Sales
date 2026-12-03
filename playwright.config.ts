import { defineConfig, devices } from '@playwright/test';

const appUrl = process.env.APP_URL || 'http://127.0.0.1:8000';
const parsedUrl = new URL(appUrl);
const serverHost = parsedUrl.hostname || '127.0.0.1';
const serverPort = parsedUrl.port || (parsedUrl.protocol === 'https:' ? '443' : '80');

/**
 * Apeiron Systems — Playwright E2E & Accessibility Configuration (Wave 2D)
 * Targets local server at 127.0.0.1:8000 (or APP_URL) with desktop 14" and tablet POS viewports.
 */
export default defineConfig({
    testDir: './tests/e2e',
    timeout: 60000,
    fullyParallel: true,
    forbidOnly: !!process.env.CI,
    retries: process.env.CI ? 2 : 0,
    workers: process.env.CI ? 1 : undefined,
    reporter: process.env.CI ? [['github'], ['list'], ['html', { open: 'never' }]] : 'list',
    use: {
        baseURL: appUrl,
        trace: 'on-first-retry',
        screenshot: 'only-on-failure',
    },
    projects: [
        {
            name: 'setup',
            testMatch: /.*\.setup\.ts/,
        },
        {
            name: 'Desktop 14-inch Light',
            dependencies: ['setup'],
            use: {
                viewport: { width: 1366, height: 768 },
                colorScheme: 'light',
            },
        },
        {
            name: 'Desktop 14-inch Dark',
            dependencies: ['setup'],
            use: {
                viewport: { width: 1366, height: 768 },
                colorScheme: 'dark',
            },
        },
        {
            name: 'Tablet POS (iPad)',
            dependencies: ['setup'],
            use: {
                viewport: { width: 1024, height: 768 },
                colorScheme: 'light',
                hasTouch: true,
            },
        },
    ],
    webServer: {
        command: `php artisan serve --host=${serverHost} --port=${serverPort}`,
        url: `${parsedUrl.origin}/login`,
        reuseExistingServer: true,
        timeout: 120000,
    },
});

