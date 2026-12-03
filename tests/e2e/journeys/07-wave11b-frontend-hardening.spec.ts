import { test, expect } from '@playwright/test';
import {
    countOrdersForUser,
    getDemoSnapshot,
    reopenShiftById,
    temporarilyCloseOpenShiftForUser,
} from '../helpers/db';
import { attachStrictConsoleGuard, stubExternalMidtransAssets } from '../helpers/assertions';

test.describe('Journey 07 — Wave 11B Frontend Hardening Runtime Verification', () => {
    test('F-03: wire:navigate failure, Escape, and aborted request recover main workspace from pointer-events-none and aria-busy', async ({ page }) => {
        const assertCleanConsole = attachStrictConsoleGuard(page, { allowOfflineNetworkErrors: true });

        await page.goto('/login');
        await page.fill('#email', 'admin@pos.test');
        await page.fill('#password', process.env.E2E_PASSWORD || 'password123');
        await page.click('button[type="submit"]');
        await page.waitForURL(/.*dashboard.*/i, { timeout: 20000 });
        await page.waitForLoadState('networkidle');

        const mainContent = page.locator('#main-content');
        await expect(mainContent).toBeVisible();

        // 1. Trigger navigating state and recover via livewire:navigate-failed
        await page.evaluate(() => {
            window.dispatchEvent(new CustomEvent('livewire:navigating'));
        });
        await expect(mainContent).toHaveAttribute('aria-busy', 'true');

        await page.evaluate(() => {
            window.dispatchEvent(new CustomEvent('livewire:navigate-failed'));
        });
        await expect(mainContent).toHaveAttribute('aria-busy', 'false');
        const recoveredPointerEvents = await mainContent.evaluate((el) => window.getComputedStyle(el).pointerEvents);
        expect(recoveredPointerEvents).not.toBe('none');

        // 2. Trigger navigating state and recover via Escape key
        await page.evaluate(() => {
            window.dispatchEvent(new CustomEvent('livewire:navigating'));
        });
        await expect(mainContent).toHaveAttribute('aria-busy', 'true');
        await page.keyboard.press('Escape');
        await expect(mainContent).toHaveAttribute('aria-busy', 'false');

        // 3. Aborted real wire:navigate request does not trap main clicks
        await page.route('**/products*', async (route) => {
            if (route.request().headers()['x-livewire-navigate']) {
                await route.abort('failed');
                return;
            }
            await route.continue();
        });

        const productsLink = page.locator('#main-sidebar a[href*="/products"]').first();
        if (await productsLink.isVisible()) {
            await productsLink.click();
            await page.waitForTimeout(300);
            await expect(mainContent).toHaveAttribute('aria-busy', 'false');
            const afterAbortPointer = await mainContent.evaluate((el) => window.getComputedStyle(el).pointerEvents);
            expect(afterAbortPointer).not.toBe('none');
        }

        assertCleanConsole();
    });

    test('F-04: Server-side checkout rejection (closed shift) surfaces inside modal above footer and unlocks button', async ({ browser }) => {
        const snapshot = getDemoSnapshot();
        const ctx = await browser.newContext({ viewport: { width: 1366, height: 768 } });
        await stubExternalMidtransAssets(ctx);
        const page = await ctx.newPage();
        const assertCleanConsole = attachStrictConsoleGuard(page);

        let closedShiftId: number | null = null;
        try {
            await page.goto('/login');
            await page.fill('#email', 'kasir@pos.test');
            await page.fill('#password', process.env.E2E_PASSWORD || 'password123');
            await page.click('button[type="submit"]');
            await page.waitForURL(/(transaction|dashboard)/i, { timeout: 20000 });
            if (!page.url().includes('/transaction')) {
                await page.goto('/transaction');
            }
            await page.waitForLoadState('networkidle');

            await page.getByRole('button', { name: 'Takeaway' }).click();
            await page.locator('#top-products [role="button"]', { hasText: 'Air Mineral' }).click();
            const cartAside = page.locator('#livewire-pos-root aside');
            await expect(cartAside.locator('[data-cart-index="0"]')).toBeVisible();

            await cartAside.locator('#btn-proses-bayar').click();
            const checkoutHeading = page.getByRole('heading', { name: 'Complete Payment (Cashier)' });
            await expect(checkoutHeading).toBeVisible();

            // Simulate server rejecting checkout because cashier shift closed mid-session
            closedShiftId = temporarilyCloseOpenShiftForUser(snapshot.kasirId);
            expect(closedShiftId).not.toBeNull();

            const confirmBtn = page.locator('#btn-confirm-pay');
            await confirmBtn.click();

            const modalError = page.getByTestId('checkout-error-msg');
            await expect(modalError).toBeVisible({ timeout: 10000 });
            await expect(modalError).toContainText(/shift/i);
            await expect(checkoutHeading).toBeVisible();
            await expect(confirmBtn).toBeEnabled();
        } finally {
            if (closedShiftId !== null) {
                reopenShiftById(closedShiftId);
            }
            assertCleanConsole();
            await ctx.close();
        }
    });

    test('F-08: dashboardCharts escapes malicious XSS payloads in labels and series names', async ({ page }) => {
        const assertCleanConsole = attachStrictConsoleGuard(page);

        await page.goto('/login');
        await page.fill('#email', 'admin@pos.test');
        await page.fill('#password', process.env.E2E_PASSWORD || 'password123');
        await page.click('button[type="submit"]');
        await page.waitForURL(/.*dashboard.*/i, { timeout: 20000 });
        await page.waitForLoadState('networkidle');

        // Verify SVG chart kit escapes XSS payloads in labels, series names, and tooltips
        const xssCheck = await page.evaluate(async () => {
            const w = window as unknown as {
                __w11bXssTriggered?: boolean;
                dashboardChart?: (cfg: unknown) => {
                    svgEl: SVGSVGElement | null;
                    tipEl: HTMLElement | null;
                    width: number;
                    height: number;
                    renderLineSvg: () => void;
                    updateTooltip: (idx: number, label: string) => void;
                };
            };
            delete w.__w11bXssTriggered;

            // Load dashboardCharts module via existing proxy component or dynamic bundle
            const host = document.createElement('div');
            document.body.appendChild(host);
            const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            const tip = document.createElement('div');
            host.appendChild(svg);
            host.appendChild(tip);

            const payloadLabel = '<img src=x onerror="window.__w11bXssTriggered=true">';
            const payloadSeries = '<svg onload="window.__w11bXssTriggered=true">';

            const comp = w.dashboardChart!({
                type: 'line',
                data: {
                    labels: [payloadLabel, 'Day 2'],
                    series: [{ name: payloadSeries, values: [100, 200] }],
                },
            });

            // Wait briefly for lazy import if proxy, or inspect rendered DOM
            comp.svgEl = svg;
            comp.tipEl = tip;
            if (typeof comp.renderLineSvg !== 'function') {
                // Trigger proxy init and wait for factory assignment
                const proxyComp = w.dashboardChart!({
                    type: 'line',
                    data: {
                        labels: [payloadLabel, 'Day 2'],
                        series: [{ name: payloadSeries, values: [100, 200] }],
                    },
                }) as unknown as { init: () => void; svgEl: SVGSVGElement | null; tipEl: HTMLElement | null; renderLineSvg?: () => void; updateTooltip?: (i: number, l: string) => void };
                proxyComp.init();
                for (let i = 0; i < 40 && typeof proxyComp.renderLineSvg !== 'function'; i++) {
                    await new Promise((r) => setTimeout(r, 50));
                }
                proxyComp.svgEl = svg;
                proxyComp.tipEl = tip;
                proxyComp.renderLineSvg?.();
                proxyComp.updateTooltip?.(0, payloadLabel);
            } else {
                comp.renderLineSvg();
                comp.updateTooltip(0, payloadLabel);
            }

            await new Promise((r) => setTimeout(r, 100));

            const result = {
                xssTriggered: Boolean(w.__w11bXssTriggered),
                tipText: tip.textContent || '',
                tipDangerousImgs: tip.querySelectorAll('img, script, svg').length,
                svgDangerousNodes: svg.querySelectorAll('img, script').length,
                svgTextContent: svg.querySelector('.chart-x-labels')?.textContent || '',
            };
            host.remove();
            return result;
        });

        expect(xssCheck.xssTriggered).toBe(false);
        expect(xssCheck.tipDangerousImgs).toBe(0);
        expect(xssCheck.svgDangerousNodes).toBe(0);
        expect(xssCheck.tipText).toContain('<img src=x onerror="window.__w11bXssTriggered=true">');
        expect(xssCheck.svgTextContent).toContain('<img src=x onerror="window.__w11bXssTriggered=true">');

        assertCleanConsole();
    });

    test('F-11 & F-12: F5 does not execute fastCashPay, text/modal shortcut guards hold, and nested modal scroll lock is reference-counted', async ({ browser }) => {
        const snapshot = getDemoSnapshot();
        const ctx = await browser.newContext({ viewport: { width: 1366, height: 768 } });
        await stubExternalMidtransAssets(ctx);
        const page = await ctx.newPage();
        const assertCleanConsole = attachStrictConsoleGuard(page);

        try {
            await page.goto('/login');
            await page.fill('#email', 'kasir@pos.test');
            await page.fill('#password', process.env.E2E_PASSWORD || 'password123');
            await page.click('button[type="submit"]');
            await page.waitForURL(/(transaction|dashboard)/i, { timeout: 20000 });
            if (!page.url().includes('/transaction')) {
                await page.goto('/transaction');
            }
            await page.waitForLoadState('networkidle');

            // Verify shortcut legend no longer advertises F5 Exact Cash
            await expect(page.locator('#livewire-pos-root')).toContainText('Alt+Enter');
            const cartAside = page.locator('#livewire-pos-root aside');
            await expect(cartAside).not.toContainText('F5 Exact');

            await page.getByRole('button', { name: 'Takeaway' }).click();
            await page.locator('#top-products [role="button"]', { hasText: 'Air Mineral' }).click();
            await expect(cartAside.locator('[data-cart-index="0"]')).toBeVisible();

            const ordersBefore = countOrdersForUser(snapshot.kasirId);

            // Focus input and press Alt+Enter -> must NOT trigger fastCashPay while typing
            await page.locator('#search-input').focus();
            await page.keyboard.press('Alt+Enter');
            await page.waitForTimeout(300);
            expect(countOrdersForUser(snapshot.kasirId)).toBe(ordersBefore);

            // Press F5 -> browser reload may occur (or beforeunload if dirty), NEVER fastCashPay
            page.once('dialog', async (dialog) => {
                await dialog.dismiss();
            });
            await page.keyboard.press('F5');
            await page.waitForTimeout(400);
            expect(countOrdersForUser(snapshot.kasirId)).toBe(ordersBefore);

            // F-12: Nested modal reference-counted scroll lock check
            await cartAside.locator('#btn-proses-bayar').click();
            const checkoutHeading = page.getByRole('heading', { name: 'Complete Payment (Cashier)' });
            await expect(checkoutHeading).toBeVisible();

            const lock1 = await page.evaluate(() => ({
                overflow: document.body.style.overflow,
                count: (window as unknown as { __apeironScrollLockCount?: number }).__apeironScrollLockCount,
            }));
            expect(lock1.overflow).toBe('hidden');
            expect(lock1.count).toBe(1);

            // Press Alt+Enter inside open checkout modal -> blocked by hasBlockingModalOpen()
            await page.keyboard.press('Alt+Enter');
            await page.waitForTimeout(250);
            expect(countOrdersForUser(snapshot.kasirId)).toBe(ordersBefore);

            // Open nested Manual Discount modal from inside checkout modal
            await page.getByRole('button', { name: /Apply Discount/i }).click();
            const discountModal = page.locator('#pos-manual-discount-modal');
            await expect(discountModal).toBeVisible();

            const lock2 = await page.evaluate(() => ({
                overflow: document.body.style.overflow,
                count: (window as unknown as { __apeironScrollLockCount?: number }).__apeironScrollLockCount,
            }));
            expect(lock2.overflow).toBe('hidden');
            expect(lock2.count).toBeGreaterThanOrEqual(2);

            // Close inner discount modal -> outer checkout modal remains open and body scroll MUST remain locked
            await discountModal.getByRole('button', { name: /Close|Cancel/i }).first().click();
            await expect(discountModal).toBeHidden();
            await expect(checkoutHeading).toBeVisible();

            const lockAfterInnerClose = await page.evaluate(() => ({
                overflow: document.body.style.overflow,
                count: (window as unknown as { __apeironScrollLockCount?: number }).__apeironScrollLockCount,
            }));
            expect(lockAfterInnerClose.overflow).toBe('hidden');
            expect(lockAfterInnerClose.count).toBe(1);

            // Close outer checkout modal -> scroll lock releases cleanly to 0
            await page.locator('button[aria-label="Close payment (Esc)"]').click();
            await expect(checkoutHeading).toBeHidden();

            const lockAfterOuterClose = await page.evaluate(() => ({
                overflow: document.body.style.overflow,
                count: (window as unknown as { __apeironScrollLockCount?: number }).__apeironScrollLockCount,
            }));
            expect(lockAfterOuterClose.overflow).toBe('');
            expect(lockAfterOuterClose.count).toBe(0);
        } finally {
            assertCleanConsole();
            await ctx.close();
        }
    });

    test('F-25: KDS header connection badge updates dynamically across polling, offline, and connected states', async ({ page }) => {
        const assertCleanConsole = attachStrictConsoleGuard(page);

        await page.goto('/login');
        await page.fill('#email', 'admin@pos.test');
        await page.fill('#password', process.env.E2E_PASSWORD || 'password123');
        await page.click('button[type="submit"]');
        await page.waitForURL(/.*dashboard.*/i, { timeout: 20000 });

        await page.goto('/kds');
        await page.waitForLoadState('networkidle');

        const badge = page.getByTestId('kds-connection-badge');
        await expect(badge).toBeVisible();
        await expect(badge).toHaveAttribute('data-connection-state', 'polling');
        await expect(badge).toContainText('Polling (30s)');

        await page.evaluate(() => {
            window.dispatchEvent(new CustomEvent('kds-echo-status', { detail: { state: 'reconnecting' } }));
        });
        await expect(badge).toHaveAttribute('data-connection-state', 'reconnecting');
        await expect(badge).toContainText('Reconnecting');

        await page.evaluate(() => {
            window.dispatchEvent(new Event('offline'));
        });
        await expect(badge).toHaveAttribute('data-connection-state', 'offline');
        await expect(badge).toContainText('Offline');

        await page.evaluate(() => {
            window.dispatchEvent(new CustomEvent('kds-echo-status', { detail: { state: 'connected' } }));
        });
        await expect(badge).toHaveAttribute('data-connection-state', 'connected');
        await expect(badge).toContainText('Connected');

        assertCleanConsole();
    });
});

