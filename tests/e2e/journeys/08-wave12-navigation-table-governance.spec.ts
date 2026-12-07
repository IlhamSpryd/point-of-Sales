import { test, expect } from '@playwright/test';
import { attachStrictConsoleGuard, stubExternalMidtransAssets } from '../helpers/assertions';

test.describe('Journey 08 — Wave 12 Navigation Governance & Tier-1 Table Management UX', () => {
    test('TEST-ARCH-09: Command Palette filters unauthorized recents and purges legacy global recents key', async ({ page }) => {
        await stubExternalMidtransAssets(page);
        const assertCleanConsole = attachStrictConsoleGuard(page);

        await page.goto('/login');
        await page.fill('#email', 'kasir@pos.test');
        await page.fill('#password', process.env.E2E_PASSWORD || 'password123');
        await page.click('button[type="submit"]');
        await page.waitForURL(/(transaction|shifts|orders|dashboard)/i, { timeout: 20000 });
        await page.waitForLoadState('networkidle');

        const tenantId = await page.locator('meta[name="tenant-id"]').getAttribute('content');
        const userId = await page.locator('meta[name="user-id"]').getAttribute('content');
        expect(tenantId).toBeTruthy();
        expect(userId).toBeTruthy();

        const scopedKey = `apeiron.nav.recents.t${tenantId}.u${userId}`;

        // Poison both scoped recents and legacy global recents key with privileged destinations
        await page.evaluate(({ key }) => {
            localStorage.setItem('apeiron.nav.recents', JSON.stringify(['nav.admin.subscription.portal']));
            localStorage.setItem(key, JSON.stringify([
                'nav.admin.subscription.portal',
                'nav.frontline.desk.tables',
                'nav.admin.gov.activity_logs',
                'nav.frontline.desk.orders',
            ]));
        }, { key: scopedKey });

        await page.reload({ waitUntil: 'networkidle' });

        // SEC-05: Legacy global key must be purged cleanly
        const legacyValue = await page.evaluate(() => localStorage.getItem('apeiron.nav.recents'));
        expect(legacyValue).toBeNull();

        // Open Command Palette via Control+K and wait for /navigation/command-palette fetch
        const paletteFetchPromise = page.waitForResponse((res) =>
            res.url().includes('/navigation/command-palette') && res.status() === 200
        );
        await page.keyboard.press('Control+k');
        await paletteFetchPromise;

        const dialog = page.getByRole('dialog', { name: 'Command palette' });
        await expect(dialog).toBeVisible();

        const listbox = dialog.getByRole('listbox');
        await expect(listbox).toBeVisible();

        // Permitted destination from recents ("Order History") renders under Recent,
        // while unauthorized items ("Subscription", "Table & QR", "Activity Logs") never leak into UI.
        await expect(listbox).toContainText('Order History');
        await expect(listbox).toContainText('Recent');
        await expect(listbox).not.toContainText('Subscription');
        await expect(listbox).not.toContainText('Table & QR');
        await expect(listbox).not.toContainText('Activity Logs');

        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
        assertCleanConsole();
    });

    test('Tier-1 Table Management renders active-branch pill, sub-nav, All-Branches banner, and quick branch switch cleanly', async ({ page }) => {
        await stubExternalMidtransAssets(page);
        const assertCleanConsole = attachStrictConsoleGuard(page);

        await page.goto('/login');
        await page.fill('#email', 'admin@pos.test');
        await page.fill('#password', process.env.E2E_PASSWORD || 'password123');
        await page.click('button[type="submit"]');
        await page.waitForURL(/(dashboard|home)/i, { timeout: 20000 });
        await page.waitForLoadState('networkidle');

        // Navigate cleanly to Table Management
        await page.goto('/tables', { waitUntil: 'networkidle' });

        // Switch via header branch switcher to All Branches (Consolidated) if not already there
        const allBannerVisible = await page.locator('[data-testid="tables-all-branches-banner"]').isVisible();
        if (!allBannerVisible) {
            const branchBtn = page.getByRole('button', { name: 'Select active branch' }).first();
            await expect(branchBtn).toBeVisible();
            await branchBtn.click();
            const allOpt = page.getByRole('button', { name: /All Branches \(Consolidated\)/i }).first();
            await expect(allOpt).toBeVisible();
            await allOpt.click();
            await page.waitForLoadState('networkidle');
        }

        // Assert All-Branches guidance UX & disabled Add Table button
        await expect(page.locator('[data-testid="tables-all-branches-pill"]')).toBeVisible();
        await expect(page.locator('[data-testid="tables-all-branches-banner"]')).toBeVisible();
        await expect(page.locator('[data-testid="add-table-disabled-btn"]')).toBeDisabled();

        // Ensure zero horizontal layout overflow on desktop/mobile
        const hasOverflowAllBranches = await page.evaluate(() =>
            document.documentElement.scrollWidth > window.innerWidth
        );
        expect(hasOverflowAllBranches).toBe(false);

        // Quick-switch into a concrete F&B branch from the All-Branches guidance banner
        const firstSwitchBtn = page.locator('[data-testid="tables-all-branches-banner"] button[type="submit"]').first();
        await expect(firstSwitchBtn).toBeVisible();
        await firstSwitchBtn.click();
        await page.waitForLoadState('networkidle');

        // Active branch pill & Frontline Desk sub-nav visible; zero overflow
        await expect(page.locator('[data-testid="tables-active-branch-pill"]')).toBeVisible();
        await expect(page.locator('[data-testid="tables-all-branches-banner"]')).toHaveCount(0);
        await expect(page.locator('a[href*="/orders"]').first()).toBeVisible();

        const hasOverflowSingleBranch = await page.evaluate(() =>
            document.documentElement.scrollWidth > window.innerWidth
        );
        expect(hasOverflowSingleBranch).toBe(false);

        assertCleanConsole();
    });
});

