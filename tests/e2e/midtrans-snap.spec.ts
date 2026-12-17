import { expect, test } from '@playwright/test';
import { stubExternalMidtransAssets } from './helpers/assertions';

test.use({ storageState: 'playwright/.auth/cashier.json' });

test('Snap dismissal verifies the payment on the server before the next poll', async ({ page }) => {
    await stubExternalMidtransAssets(page);
    await page.clock.install();
    await page.goto('/transaction');
    await expect(page.locator('#search-input')).toBeVisible();

    const orderCode = 'E2E-SNAP-DISMISS';
    const verification = page.waitForResponse(response => {
        return response.request().postData()?.includes('"method":"verifyMidtransPayment"') ?? false;
    }, { timeout: 5000 });
    await page.evaluate(orderCode => {
        const browser = window as Window & {
            snap: { pay(token: string, callbacks: { onClose(): void }): void };
            Livewire: { dispatch(name: string, params: object): void };
        };
        browser.snap = { pay: (_token, callbacks) => callbacks.onClose() };
        browser.Livewire.dispatch('midtrans-payment-pending', { orderCode, snapToken: 'fixture-token' });
    }, orderCode);
    await page.clock.runFor(300);

    const response = await verification;
    expect(response.ok()).toBe(true);
    expect(response.request().postDataJSON().components.flatMap(component => component.calls)
        .map(({ method, params }) => ({ method, params })))
        .toEqual([{ method: 'verifyMidtransPayment', params: [orderCode] }]);
});
