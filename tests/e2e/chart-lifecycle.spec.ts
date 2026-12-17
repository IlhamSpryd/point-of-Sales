import { expect, test } from '@playwright/test';

test.use({ storageState: 'playwright/.auth/owner.json', reducedMotion: 'reduce' });

test('wire:navigate disposes Dashboard and BI ECharts without growing the retained heap', async ({ page, context }, testInfo) => {
    const cdp = await context.newCDPSession(page);
    await cdp.send('HeapProfiler.enable');
    const heapUsed = async () => {
        await cdp.send('HeapProfiler.collectGarbage');
        return (await cdp.send('Runtime.getHeapUsage')).usedSize;
    };

    await page.goto('/transaction');
    await expect(page.locator('#search-input')).toBeVisible();
    const initialDocument = await page.evaluateHandle(() => document);

    const navigate = async (path: string) => {
        await page.evaluate(path => new Promise<void>(resolve => {
            document.addEventListener('livewire:navigated', () => resolve(), { once: true });
            (window as Window & { Livewire: { navigate(url: string): void } }).Livewire.navigate(path);
        }), path);
        await expect(page).toHaveURL(url => url.pathname === path.split('?')[0]);
        expect(await initialDocument.evaluate(original => original === document)).toBe(true);
    };

    const cycle = async () => {
        for (const [path, selector] of [
            ['/dashboard?view=executive&period=30d', '[x-data^="dashboardEcharts"] [_echarts_instance_]'],
            ['/analytics', '#advanced-analytics-sales-trend[_echarts_instance_]'],
        ]) {
            await navigate(path);
            const chart = page.locator(selector).first();
            const tooltip = chart.locator('.echarts-tooltip').first();
            await expect(chart.locator('canvas').first()).toBeAttached();
            await expect(tooltip).toBeAttached();
            const chartNode = await chart.evaluateHandle(element => element);
            const tooltipNode = await tooltip.evaluateHandle(element => element);
            try {
                await navigate('/transaction');
                await expect(page.locator('#search-input')).toBeVisible();
                await expect(page.locator('.echarts-tooltip')).toHaveCount(0);
                expect(await chartNode.evaluate(node => ({
                    connected: node.isConnected,
                    instance: node.getAttribute('_echarts_instance_') || null,
                    canvasCount: node.querySelectorAll('canvas').length,
                }))).toEqual({ connected: false, instance: null, canvasCount: 0 });
                expect(await tooltipNode.evaluate(node => ({ connected: node.isConnected, hasParent: node.parentNode !== null })))
                    .toEqual({ connected: false, hasParent: false });
            } finally {
                await chartNode.dispose();
                await tooltipNode.dispose();
            }
        }
    };

    // Warm both navigated pages and their lazy modules before collecting the baseline.
    await cycle();
    const baseline = await heapUsed();
    const samples: number[] = [];
    for (let round = 0; round < 4; round++) {
        await cycle();
        samples.push(await heapUsed());
    }
    await testInfo.attach('echarts-heap-bytes', { body: JSON.stringify({ baseline, samples }), contentType: 'application/json' });
    expect(Math.max(...samples) - baseline).toBeLessThan(4 * 1024 * 1024);
});

test('BI company filter morphs the trend island without re-rendering the sales KPIs', async ({ page }) => {
    await page.goto('/analytics');
    const company = page.getByLabel('Company (tren)');
    await expect(company.locator('option').nth(1)).toBeAttached();
    const value = await company.locator('option').nth(1).evaluate((option: HTMLOptionElement) => option.value);
    expect(value).not.toBe('');

    const [response] = await Promise.all([
        page.waitForResponse(response => response.request().postData()?.includes('selectTrendCompany') ?? false),
        company.selectOption(value),
    ]);
    expect(response.ok()).toBe(true);
    const { effects } = (await response.json()).components[0];
    expect(effects.html).toBeUndefined();
    expect(effects.islandFragments).toHaveLength(1);
    expect(effects.islandFragments[0]).toContain('name=sales-trend');
    expect(effects.islandFragments[0]).not.toContain('bi-sales-kpis');
    await expect(company).toHaveValue(value);
});
