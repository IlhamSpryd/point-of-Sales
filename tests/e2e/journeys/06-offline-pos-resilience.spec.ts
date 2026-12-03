import { test, expect } from '@playwright/test';
import { countOrdersByOfflineUuid } from '../helpers/db';
import { attachStrictConsoleGuard, stubExternalMidtransAssets } from '../helpers/assertions';

test.describe('Journey 06 — Offline POS Queue, Synchronous Logout Guard & Idempotent Auto-Sync', () => {
    test('Enqueues cash sale offline with badge=1, blocks logout synchronously on dismiss, auto-syncs once on reconnect, and survives duplicate replay', async ({ browser, page }) => {
        // Fresh isolated login session so testing logout behavior never invalidates shared storageState
        const ctx = await browser.newContext({
            viewport: page.viewportSize() ?? { width: 1366, height: 768 },
        });
        await stubExternalMidtransAssets(ctx);
        const offlinePage = await ctx.newPage();
        const assertCleanConsole = attachStrictConsoleGuard(offlinePage, { allowOfflineNetworkErrors: true });

        try {
            await offlinePage.goto('/login');
            await offlinePage.fill('#email', 'kasir@pos.test');
            await offlinePage.fill('#password', process.env.E2E_PASSWORD || 'password123');
            await offlinePage.click('button[type="submit"]');
            await offlinePage.waitForURL(/(transaction|dashboard)/i, { timeout: 20000 });
            if (!offlinePage.url().includes('/transaction')) {
                await offlinePage.goto('/transaction');
            }
            await offlinePage.waitForLoadState('networkidle');
            await expect(offlinePage.locator('#livewire-pos-root')).toBeVisible();

            // Clear any leftover offline queue items from earlier runs
            await offlinePage.evaluate(async () => {
                if (!window.ApeironOfflinePos) return;
                const pending = await window.ApeironOfflinePos.getPendingOrders();
                for (const item of pending) {
                    await window.ApeironOfflinePos.removeOrder(item.offline_client_uuid);
                }
            });

            // 1. Add Air Mineral (no modifier modal needed) + select Takeaway
            await offlinePage.getByRole('button', { name: 'Takeaway' }).click();
            const airMineral = offlinePage.locator('#top-products [role="button"]', { hasText: 'Air Mineral' });
            await expect(airMineral).toBeVisible();
            await airMineral.click();
            const cartAside = offlinePage.locator('aside');
            await expect(cartAside.locator('[data-cart-index="0"]')).toBeVisible();

            // 2. Toggle offline mode cleanly
            await ctx.setOffline(true);
            await offlinePage.evaluate(() => window.dispatchEvent(new Event('offline')));
            await expect(offlinePage.getByTestId('offline-status-badge')).toBeVisible();

            // 3. Complete Cash sale offline
            await cartAside.locator('#btn-proses-bayar').click();
            await expect(offlinePage.getByRole('heading', { name: 'Complete Payment (Cashier)' })).toBeVisible();
            await offlinePage.locator('#btn-confirm-pay').click();

            // Expect pending queue badge count === 1 & IndexedDB holds 1 record
            await expect(offlinePage.getByTestId('offline-queue-badge')).toBeVisible();
            await expect(offlinePage.getByTestId('offline-queue-count')).toHaveText('1');

            const pendingPreSync = await offlinePage.evaluate(async () => {
                return await (window as unknown as { ApeironOfflinePos: { getPendingOrders: () => Promise<Array<{ offline_client_uuid: string; payload: unknown }>> } }).ApeironOfflinePos.getPendingOrders();
            });
            expect(pendingPreSync).toHaveLength(1);
            const queuedOrder = pendingPreSync[0];

            // 4. Attempt Logout while offline queue is pending -> synchronous confirm() guard must cancel logout when dismissed
            await offlinePage.locator('button[aria-label="User account menu"]').click();
            let dialogMessage = '';
            offlinePage.once('dialog', async (dialog) => {
                dialogMessage = dialog.message();
                await dialog.dismiss();
            });
            const logoutBtn = offlinePage.locator('form[action*="logout"] button[type="submit"]');
            await expect(logoutBtn).toBeVisible();
            await logoutBtn.click();

            expect(dialogMessage).toContain('transaksi offline');
            expect(offlinePage.url()).toContain('/transaction');

            // 5. Reconnect network -> auto-sync flushes IndexedDB and badge clears to 0
            await ctx.setOffline(false);
            await offlinePage.evaluate(() => window.dispatchEvent(new Event('online')));

            await expect(offlinePage.getByTestId('offline-status-badge')).toBeHidden({ timeout: 15000 });
            await expect(offlinePage.getByTestId('offline-queue-badge')).toBeHidden({ timeout: 15000 });

            const pendingPostSync = await offlinePage.evaluate(async () => {
                return await (window as unknown as { ApeironOfflinePos: { getPendingCount: () => Promise<number> } }).ApeironOfflinePos.getPendingCount();
            });
            expect(pendingPostSync).toBe(0);

            // 6. Duplicate UUID replay against /pos/offline/sync creates ZERO duplicates
            const csrfToken = await offlinePage.locator('meta[name="csrf-token"]').getAttribute('content');
            const replayRes = await offlinePage.request.post('/pos/offline/sync', {
                headers: { 'X-CSRF-TOKEN': csrfToken || '' },
                data: {
                    orders: [queuedOrder.payload],
                },
            });
            expect(replayRes.status()).toBe(200);
            const replayJson = await replayRes.json();
            expect(replayJson.data.results[0].status).toBe('already_synced');

            expect(countOrdersByOfflineUuid(queuedOrder.offline_client_uuid)).toBe(1);
        } finally {
            assertCleanConsole();
            await ctx.close();
        }
    });

    test('Preserves modal on IDB abort (F-01), quarantines invalid records without blocking valid orders (F-02), purges IDB on logout (F-05/F-15), and skips /transaction HTML caching (F-18)', async ({ browser, page }) => {
        const ctx = await browser.newContext({
            viewport: page.viewportSize() ?? { width: 1366, height: 768 },
        });
        await stubExternalMidtransAssets(ctx);
        const offlinePage = await ctx.newPage();
        const assertCleanConsole = attachStrictConsoleGuard(offlinePage, { allowOfflineNetworkErrors: true });

        try {
            await offlinePage.goto('/login');
            await offlinePage.fill('#email', 'kasir@pos.test');
            await offlinePage.fill('#password', process.env.E2E_PASSWORD || 'password123');
            await offlinePage.click('button[type="submit"]');
            await offlinePage.waitForURL(/(transaction|dashboard)/i, { timeout: 20000 });
            if (!offlinePage.url().includes('/transaction')) {
                await offlinePage.goto('/transaction');
            }
            await offlinePage.waitForLoadState('networkidle');
            await expect(offlinePage.locator('#livewire-pos-root')).toBeVisible();

            // Clear any leftover offline records
            await offlinePage.evaluate(async () => {
                if (!window.ApeironOfflinePos) return;
                const pending = await window.ApeironOfflinePos.getPendingOrders();
                for (const item of pending) {
                    await window.ApeironOfflinePos.removeOrder(item.offline_client_uuid);
                }
                if (typeof window.ApeironOfflinePos.getFailedOrders === 'function') {
                    const failed = await window.ApeironOfflinePos.getFailedOrders();
                    for (const item of failed) {
                        await window.ApeironOfflinePos.removeOrder(item.offline_client_uuid);
                    }
                }
            });

            // 1. Add product + open checkout modal
            await offlinePage.getByRole('button', { name: 'Takeaway' }).click();
            const airMineral = offlinePage.locator('#top-products [role="button"]', { hasText: 'Air Mineral' });
            await expect(airMineral).toBeVisible();
            await airMineral.click();
            const cartAside = offlinePage.locator('aside');
            await expect(cartAside.locator('[data-cart-index="0"]')).toBeVisible();

            await cartAside.locator('#btn-proses-bayar').click();
            const checkoutHeading = offlinePage.getByRole('heading', { name: 'Complete Payment (Cashier)' });
            await expect(checkoutHeading).toBeVisible();

            // 2. Go offline and force IndexedDB transaction abort (F-01)
            await ctx.setOffline(true);
            await offlinePage.evaluate(() => {
                window.dispatchEvent(new Event('offline'));
                const w = window as unknown as { __origPut?: typeof IDBObjectStore.prototype.put };
                w.__origPut = IDBObjectStore.prototype.put;
                IDBObjectStore.prototype.put = function (...args) {
                    const tx = this.transaction;
                    setTimeout(() => {
                        try { tx.abort(); } catch (_) {}
                    }, 0);
                    return w.__origPut!.apply(this, args);
                };
            });

            await offlinePage.locator('#btn-confirm-pay').click();

            // F-01: Modal MUST remain open and display persistence failure inside modal
            await expect(checkoutHeading).toBeVisible();
            const modalError = offlinePage.getByTestId('checkout-error-msg');
            await expect(modalError).toBeVisible({ timeout: 5000 });
            await expect(offlinePage.getByTestId('offline-queue-badge')).toBeHidden();

            // Restore IDB put and retry with preserved idempotencyKey -> succeeds and closes modal
            await offlinePage.evaluate(() => {
                const w = window as unknown as { __origPut?: typeof IDBObjectStore.prototype.put };
                if (w.__origPut) {
                    IDBObjectStore.prototype.put = w.__origPut;
                    delete w.__origPut;
                }
            });
            await offlinePage.locator('#btn-confirm-pay').click();
            await expect(checkoutHeading).toBeHidden({ timeout: 10000 });
            await expect(offlinePage.getByTestId('offline-queue-badge')).toBeVisible();
            await expect(offlinePage.getByTestId('offline-queue-count')).toHaveText('1');

            const validOrders = await offlinePage.evaluate(async () => {
                return await window.ApeironOfflinePos.getPendingOrders();
            });
            expect(validOrders).toHaveLength(1);
            const validUuid = validOrders[0].offline_client_uuid;

            // 3. F-02: Enqueue a poison-pill invalid order alongside the valid one
            const poisonUuid = await offlinePage.evaluate(async () => {
                const uuid = 'OFFLINE-POISON-' + Date.now();
                await window.ApeironOfflinePos.enqueueOrder({
                    offline_client_uuid: uuid,
                    idempotency_key: uuid,
                    payment_method: 'cash',
                    order_type: 'takeaway',
                    order_amount: 1,
                    subtotal_amount: 1,
                    cash_received: 1,
                    payments: [{ method: 'cash', amount: 1, amount_tendered: 1, change_amount: 0 }],
                    items: [{ product_id: 999999999, quantity: 1 }],
                });
                return uuid;
            });

            await expect(offlinePage.getByTestId('offline-queue-count')).toHaveText('2');

            // 4. Reconnect -> valid order syncs & clears, poison pill quarantines to 'failed'
            await ctx.setOffline(false);
            await offlinePage.evaluate(() => window.dispatchEvent(new Event('online')));

            await expect(offlinePage.getByTestId('offline-queue-badge')).toBeHidden({ timeout: 15000 });
            await expect(offlinePage.getByTestId('offline-failed-badge')).toBeVisible({ timeout: 15000 });
            await expect(offlinePage.getByTestId('offline-failed-count')).toHaveText('1');

            expect(countOrdersByOfflineUuid(validUuid)).toBe(1);
            expect(countOrdersByOfflineUuid(poisonUuid)).toBe(0);

            await offlinePage.getByTestId('offline-failed-badge').click();
            const failedPanel = offlinePage.getByTestId('offline-failed-panel');
            await expect(failedPanel).toBeVisible();
            await expect(failedPanel).toContainText(poisonUuid);

            // 5. F-18: Verify Service Worker does NOT cache authenticated /transaction HTML
            const cachedTransactionUrls = await offlinePage.evaluate(async () => {
                if (!('caches' in window)) return [];
                const keys = await caches.keys();
                const found: string[] = [];
                for (const key of keys) {
                    const cache = await caches.open(key);
                    const reqs = await cache.keys();
                    for (const req of reqs) {
                        const pathname = new URL(req.url).pathname;
                        if (pathname.startsWith('/transaction')) {
                            found.push(pathname);
                        }
                    }
                }
                return found;
            });
            expect(cachedTransactionUrls).toEqual([]);

            // 6. F-05/F-15: Confirm logout -> IndexedDB offline store for this user is purged
            const dbIdentity = await offlinePage.evaluate(() => ({
                tenantId: document.querySelector('meta[name="tenant-id"]')?.getAttribute('content') || '',
                userId: document.querySelector('meta[name="user-id"]')?.getAttribute('content') || '0',
            }));
            const expectedDbName = `apeiron_pos_tenant_${dbIdentity.tenantId}_user_${dbIdentity.userId}`;

            await offlinePage.locator('button[aria-label="User account menu"]').click();
            offlinePage.once('dialog', async (dialog) => {
                await dialog.accept();
            });
            const logoutBtn = offlinePage.locator('form[action*="logout"] button[type="submit"]');
            await expect(logoutBtn).toBeVisible();
            await logoutBtn.click();
            await offlinePage.waitForURL(/(login|\/$)/i, { timeout: 15000 });

            const remainingDbs = await offlinePage.evaluate(async () => {
                if (!window.indexedDB || typeof window.indexedDB.databases !== 'function') return [];
                return (await window.indexedDB.databases()).map((d) => d.name).filter(Boolean);
            });
            expect(remainingDbs).not.toContain(expectedDbName);
        } finally {
            assertCleanConsole();
            await ctx.close();
        }
    });
});

