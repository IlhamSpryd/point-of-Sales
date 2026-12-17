/**
 * Apeiron Systems — Professional Apache ECharts Dashboard Suite
 * Dark/Light auto-reactive, click-to-drilldown, and per-chart filtering.
 */
import { loadEcharts } from './echartsLoader.js';

const activeDashboardCharts = new Set();

if (typeof window !== 'undefined') {
    const cleanupAllDashboardCharts = () => {
        activeDashboardCharts.forEach(chartComponent => {
            try {
                if (typeof chartComponent.destroy === 'function') {
                    chartComponent.destroy();
                }
            } catch (_) {}
        });
        activeDashboardCharts.clear();
    };

    document.addEventListener('livewire:navigating', cleanupAllDashboardCharts);
    window.addEventListener('pagehide', event => {
        // A document retained in the back-forward cache keeps its Alpine components.
        if (!event.persisted) cleanupAllDashboardCharts();
    });
}

function getEchartsThemeTokens() {
    const isDark = typeof document !== 'undefined' && document.documentElement.classList.contains('dark');
    const cs = typeof window !== 'undefined' && typeof document !== 'undefined' ? getComputedStyle(document.documentElement) : null;
    const getVal = (prop, fallback) => (cs ? cs.getPropertyValue(prop).trim() : '') || fallback;

    return {
        isDark,
        fontFamily: '"Plus Jakarta Sans", sans-serif',
        textColor: getVal('--popover-foreground', isDark ? '#ECECF0' : '#0D0D0D'),
        mutedTextColor: getVal('--chart-axis-label', isDark ? '#B8B8C2' : '#4A4A52'),
        gridLineColor: getVal('--chart-grid', isDark ? 'rgba(255, 255, 255, 0.08)' : '#E8E8EC'),
        splitLineColor: isDark ? 'rgba(255, 255, 255, 0.05)' : '#F0F0F2',
        borderColor: getVal('--border-strong', isDark ? 'rgba(255, 255, 255, 0.22)' : '#C8C8D0'),
        tooltipBg: getVal('--popover', isDark ? '#2B2B31' : '#FFFFFF'),
        tooltipBorder: getVal('--border-strong', isDark ? 'rgba(255, 255, 255, 0.22)' : '#C8C8D0'),
        accentColor: getVal('--chart-accent', isDark ? '#5EEAD4' : '#0F766E'),
        primaryColor: getVal('--chart-1', isDark ? '#ECECF0' : '#0D0D0D'),
        priorColor: getVal('--chart-8', isDark ? '#9CA3AF' : '#4B5563'),
        targetColor: getVal('--chart-accent', isDark ? '#5EEAD4' : '#0F766E'),
        cogsColor: getVal('--chart-2', isDark ? '#FDA4AF' : '#BE123C'),
        qrisColor: getVal('--chart-3', isDark ? '#93C5FD' : '#1D4ED8'),
        cardColor: getVal('--chart-4', isDark ? '#FCD34D' : '#B45309'),
        cashColor: getVal('--chart-7', isDark ? '#58D68D' : '#047857'),
        invoiceColor: getVal('--chart-4', isDark ? '#FCD34D' : '#B45309'),
        heatmapZero: isDark ? '#1B1B1F' : '#F7F7F8',
        heatmapMid: isDark ? 'rgba(94, 234, 212, 0.35)' : 'rgba(15, 118, 110, 0.35)',
        heatmapMax: isDark ? '#5EEAD4' : '#0F766E',
    };
}

function escapeHtml(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function formatCompactIDR(val) {
    const num = Number(val) || 0;
    const magnitude = Math.abs(num);
    if (magnitude >= 1000000000) return (num / 1000000000).toFixed(1).replace('.0', '') + ' M';
    if (magnitude >= 1000000) return (num / 1000000).toFixed(1).replace('.0', '') + ' jt';
    if (magnitude >= 1000) return (num / 1000).toFixed(0) + ' rb';
    return num.toLocaleString('id-ID');
}

export default function dashboardEcharts(config = {}) {
    let chartInstance = null;
    let resizeObserver = null;
    let themeObserver = null;
    let handleThemeChange = null;
    let isDisposed = false;
    let setupInProgress = false;
    let activeRequest = null;
    let layoutObserver = null;
    let container = config.container;

    return {
        type: config.type || 'revenue',
        drilldownType: config.drilldownType || config.type,
        chartData: config.data || {},
        chartReady: false,
        loading: false,
        error: '',
        failedFilters: null,
        appliedFilters: {
            period: config.period || '30d',
            granularity: config.granularity || 'daily',
            metricType: config.metricType || 'revenue',
        },
        granularity: config.granularity || 'daily',
        period: config.period || '30d',
        chartStyle: config.chartStyle || 'line', // 'line' | 'bar'
        metricType: config.metricType || 'transactions', // 'transactions' | 'revenue'
        activeSeries: config.activeSeries || { gross: false, net: true, prior: true, target: false },

        init() {
            container ??= this.$refs.chartContainer;
            activeDashboardCharts.add(this);
            this.$nextTick(() => {
                this.setupChart();
            });
        },

        async setupChart() {
            container ??= this.$refs.chartContainer;
            if (!container) return;

            if (container.clientWidth === 0 || container.clientHeight === 0) {
                if (!layoutObserver && window.ResizeObserver) {
                    layoutObserver = new ResizeObserver(() => {
                        if (!container.clientWidth || !container.clientHeight) return;
                        layoutObserver.disconnect();
                        layoutObserver = null;
                        this.setupChart();
                    });
                    layoutObserver.observe(container);
                }
                return;
            }
            if (isDisposed || !container.isConnected || chartInstance || setupInProgress) return;

            setupInProgress = true;
            try {
                const echarts = await loadEcharts();
                if (isDisposed || !container.isConnected) return;

                chartInstance = echarts.init(container, null, {
                    renderer: 'canvas',
                });

                this.renderCurrentChart();

                // Force double resize to guarantee canvas fills full container width and height
                requestAnimationFrame(() => {
                    if (chartInstance && !isDisposed) {
                        chartInstance.resize();
                    }
                });

                // Click to drilldown listener
                chartInstance.on('click', (params) => {
                    const bucket = this.chartData?.data?.[params.dataIndex];
                    const payment = this.chartData?.stacked_bar;
                    const detailPayload = {
                        drilldownType: this.drilldownType,
                        name: params.name,
                        value: params.value,
                        seriesName: params.seriesName,
                        dataIndex: params.dataIndex,
                        data: params.data,
                        period: this.appliedFilters.period,
                        date: bucket?.date,
                        end_date: bucket?.end_date,
                    };
                    if (this.type === 'stacked-bar') {
                        detailPayload.drilldownType = 'payment-method';
                        detailPayload.method = payment?.series?.[params.seriesIndex]?.key;
                        detailPayload.date = payment?.dates?.[params.dataIndex];
                        detailPayload.metric = this.appliedFilters.metricType;
                    } else if (this.type === 'profitability') {
                        detailPayload.drilldownType = 'date';
                    }
                    window.dispatchEvent(new CustomEvent('open-dashboard-drilldown', {
                        detail: detailPayload
                    }));
                });

                // Responsive ResizeObserver
                if (window.ResizeObserver) {
                    resizeObserver = new ResizeObserver(() => {
                        if (chartInstance && !isDisposed) {
                            chartInstance.resize();
                        }
                    });
                    resizeObserver.observe(container);
                }

                // Theme Change Reactivity
                themeObserver = new MutationObserver(() => {
                    if (chartInstance && !isDisposed) {
                        this.renderCurrentChart();
                    }
                });
                themeObserver.observe(document.documentElement, {
                    attributes: true,
                    attributeFilter: ['class'],
                });

                handleThemeChange = () => {
                    if (chartInstance && !isDisposed) {
                        this.renderCurrentChart();
                    }
                };
                window.addEventListener('theme-changed', handleThemeChange);
            } catch {
                chartInstance?.dispose();
                chartInstance = null;
                this.chartReady = false;
                if (!isDisposed) this.error = 'Grafik tidak dapat dimuat. Data tetap tersedia pada tabel.';
            } finally {
                setupInProgress = false;
            }
        },

        renderCurrentChart() {
            if (!chartInstance) return;
            const t = getEchartsThemeTokens();
            const option = this.buildOption(t);
            chartInstance.setOption(option, true);
            this.chartReady = true;
            container.dataset.dashboardChartReady = this.appliedFilters.period;
        },

        buildOption(t) {
            let option;
            switch (this.type) {
                case 'revenue':
                    option = this.buildRevenueOption(t);
                    break;
                case 'stacked-bar':
                    option = this.buildStackedBarOption(t);
                    break;
                case 'profitability':
                    option = this.buildProfitabilityOption(t);
                    break;
                case 'waterfall':
                    option = this.buildWaterfallOption(t);
                    break;
                case 'heatmap':
                    option = this.buildHeatmapOption(t);
                    break;
                case 'sparkline':
                    option = this.buildSparklineOption(t);
                    break;
                default:
                    option = this.buildRevenueOption(t);
                    break;
            }
            return {
                ...option,
                ...(window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ? { animation: false } : {}),
                aria: {
                    enabled: true,
                    ...(option?.aria || {}),
                },
            };
        },

        buildRevenueOption(t) {
            const d = this.chartData || {};
            const labels = d.labels || [];
            const gross = d.gross_series || [];
            const net = d.net_series || [];
            const prior = d.prior_series || [];
            const target = d.target_series || [];

            const isBar = this.chartStyle === 'bar';

            return {
                textStyle: { fontFamily: t.fontFamily },
                animationDuration: 320,
                animationEasing: 'cubicOut',
                tooltip: {
                    className: 'echarts-tooltip',
                    trigger: 'axis',
                    backgroundColor: t.tooltipBg,
                    borderColor: t.tooltipBorder,
                    borderWidth: 1,
                    textStyle: { color: t.textColor, fontFamily: t.fontFamily, fontSize: 11.5 },
                    extraCssText: 'border-radius: 6px; box-shadow: 0 4px 12px rgba(0,0,0,0.12); padding: 6px 10px;',
                    formatter: (items) => {
                        if (!items || items.length === 0) return '';
                        let out = `<div class="font-semibold text-xs mb-1.5">${escapeHtml(items[0].axisValue)}</div>`;
                        items.forEach(it => {
                            const val = Number(it.value) || 0;
                            const formatted = 'Rp ' + Math.round(val).toLocaleString('id-ID');
                            const color = escapeHtml(it.color);
                            out += `
                                <div class="flex items-center justify-between gap-4 text-xs py-0.5">
                                    <span class="flex items-center gap-1.5" style="color: ${color}">
                                        <span class="w-1.5 h-1.5 rounded-full" style="background: ${color}"></span>
                                        ${escapeHtml(it.seriesName)}
                                    </span>
                                    <span class="font-semibold tabular-nums">${formatted}</span>
                                </div>
                            `;
                        });
                        out += `<div class="mt-1.5 pt-1 text-[10px] text-muted-foreground border-t border-border">Klik titik untuk melihat rincian transaksi</div>`;
                        return out;
                    }
                },
                grid: {
                    top: 14,
                    right: 12,
                    bottom: 24,
                    left: 8,
                    containLabel: true,
                },
                xAxis: {
                    type: 'category',
                    data: labels,
                    axisLine: { lineStyle: { color: t.borderColor, width: 0.75 } },
                    axisTick: { show: false },
                    axisLabel: {
                        color: t.mutedTextColor,
                        fontFamily: t.fontFamily,
                        fontSize: 10.5,
                        interval: Math.max(0, Math.floor(labels.length / 7) - 1),
                    },
                    splitLine: { show: false },
                },
                yAxis: {
                    type: 'value',
                    splitLine: {
                        show: true,
                        lineStyle: { color: t.splitLineColor, type: 'dashed', dashOffset: 3, width: 0.75 }
                    },
                    axisLabel: {
                        color: t.mutedTextColor,
                        fontFamily: t.fontFamily,
                        fontSize: 10.5,
                        formatter: (val) => formatCompactIDR(val),
                    },
                },
                series: [
                    ...(this.activeSeries.gross ? [{
                        name: 'Gross Revenue',
                        type: isBar ? 'bar' : 'line',
                        data: gross,
                        itemStyle: { color: isBar ? (t.isDark ? '#27272A' : '#E4E4E7') : t.primaryColor, borderRadius: [3, 3, 0, 0] },
                        lineStyle: { width: 1.5, color: t.primaryColor },
                        showSymbol: labels.length === 1,
                        smooth: true,
                        barMaxWidth: 20,
                    }] : []),
                    ...(this.activeSeries.net ? [{
                        name: 'Net Revenue',
                        type: isBar ? 'bar' : 'line',
                        data: net,
                        itemStyle: { color: t.accentColor, borderRadius: [3, 3, 0, 0] },
                        lineStyle: { width: 1.5, color: t.accentColor },
                        areaStyle: isBar ? undefined : {
                            color: {
                                type: 'linear',
                                x: 0, y: 0, x2: 0, y2: 1,
                                colorStops: [
                                    { offset: 0, color: t.isDark ? 'rgba(74, 222, 128, 0.16)' : 'rgba(16, 163, 127, 0.12)' },
                                    { offset: 1, color: 'transparent' }
                                ]
                            }
                        },
                        showSymbol: labels.length === 1,
                        smooth: true,
                        barMaxWidth: 20,
                    }] : []),
                    ...(this.activeSeries.prior && prior.length > 0 ? [{
                        name: 'Prior Period',
                        type: 'line',
                        sampling: 'lttb',
                        data: prior,
                        lineStyle: { width: 1.25, type: 'dashed', color: t.priorColor },
                        itemStyle: { color: t.priorColor },
                        showSymbol: labels.length === 1,
                        smooth: true,
                    }] : []),
                    ...(this.activeSeries.target && target.length > 0 ? [{
                        name: 'Target Penjualan',
                        type: 'line',
                        sampling: 'lttb',
                        data: target,
                        lineStyle: { width: 1.25, type: 'dotted', color: t.targetColor },
                        itemStyle: { color: t.targetColor },
                        showSymbol: false,
                    }] : [])
                ]
            };
        },

        buildStackedBarOption(t) {
            const d = (this.chartData && this.chartData.stacked_bar) ? this.chartData.stacked_bar : (this.chartData || {});
            const labels = d.labels || [];
            const seriesList = d.series || [];
            const isTx = this.appliedFilters.metricType === 'payments';

            return {
                textStyle: { fontFamily: t.fontFamily },
                animationDuration: 320,
                tooltip: {
                    className: 'echarts-tooltip',
                    trigger: 'axis',
                    axisPointer: { type: 'shadow' },
                    backgroundColor: t.tooltipBg,
                    borderColor: t.tooltipBorder,
                    textStyle: { color: t.textColor, fontFamily: t.fontFamily, fontSize: 12 },
                    extraCssText: 'border-radius: 8px; box-shadow: 0 4px 16px rgba(0,0,0,0.12); padding: 10px 12px;',
                    formatter: (items) => {
                        if (!items || items.length === 0) return '';
                        let out = `<div class="font-semibold text-xs mb-1.5">${escapeHtml(items[0].axisValue)}</div>`;
                        let total = 0;
                        items.forEach(it => {
                            const val = Number(it.value) || 0;
                            total += val;
                            const formatted = isTx
                                ? `${Math.round(val).toLocaleString('id-ID')} pembayaran`
                                : `Rp ${Math.round(val).toLocaleString('id-ID')}`;
                            const color = escapeHtml(it.color);
                            out += `
                                <div class="flex items-center justify-between gap-4 text-xs py-0.5">
                                    <span class="flex items-center gap-1.5" style="color: ${color}">
                                        <span class="w-2 h-2 rounded-full" style="background: ${color}"></span>
                                        ${escapeHtml(it.seriesName)}
                                    </span>
                                    <span class="font-semibold tabular-nums">${formatted}</span>
                                </div>
                            `;
                        });
                        const totalFormatted = isTx
                            ? `${Math.round(total).toLocaleString('id-ID')} pembayaran`
                            : `Rp ${Math.round(total).toLocaleString('id-ID')}`;
                        out += `
                            <div class="mt-1.5 pt-1.5 border-t border-border flex items-center justify-between text-xs font-bold">
                                <span>Total Volume</span>
                                <span class="tabular-nums">${totalFormatted}</span>
                            </div>
                            <div class="mt-1 text-[10px] text-muted-foreground">Klik segmen batang untuk filter kanal pembayaran</div>
                        `;
                        return out;
                    }
                },
                legend: {
                    show: false,
                },
                grid: {
                    top: 14,
                    right: 12,
                    bottom: 24,
                    left: 8,
                    containLabel: true,
                },
                xAxis: {
                    type: 'category',
                    data: labels,
                    axisLine: { lineStyle: { color: t.borderColor, width: 0.75 } },
                    axisTick: { show: false },
                    axisLabel: {
                        color: t.mutedTextColor,
                        fontFamily: t.fontFamily,
                        fontSize: 10.5,
                        interval: Math.max(0, Math.floor(labels.length / 7) - 1),
                    },
                    splitLine: { show: false },
                },
                yAxis: {
                    type: 'value',
                    splitLine: {
                        show: true,
                        lineStyle: { color: t.splitLineColor, type: 'dashed', dashOffset: 3, width: 0.75 }
                    },
                    axisLabel: {
                        color: t.mutedTextColor,
                        fontFamily: t.fontFamily,
                        fontSize: 10.5,
                        formatter: (val) => isTx ? String(val) : formatCompactIDR(val),
                    },
                },
                series: seriesList.map(s => {
                    const sName = String(s.name || '');
                    const token = { qris: 3, ewallet: 5, card: 4, cash: 7, invoice: 1, gift_card: 2, store_credit: 6, other: 8 }[s.key];
                    const color = getComputedStyle(document.documentElement).getPropertyValue(`--chart-${token}`).trim() || t.mutedTextColor;
                    return {
                        name: sName,
                        type: 'bar',
                        stack: 'total',
                        barMaxWidth: 20,
                        itemStyle: { color, borderRadius: [3, 3, 0, 0] },
                        data: s.data || s.values || [],
                    };
                })
            };
        },

        buildProfitabilityOption(t) {
            const d = this.chartData || {};
            const labels = d.labels || [];
            const profits = d.gross_profit_series || (d.barSeries?.data) || [];
            const margins = d.margin_pct_series || (d.lineSeries?.data) || [];

            return {
                textStyle: { fontFamily: t.fontFamily },
                animationDuration: 320,
                tooltip: {
                    className: 'echarts-tooltip',
                    trigger: 'axis',
                    backgroundColor: t.tooltipBg,
                    borderColor: t.tooltipBorder,
                    textStyle: { color: t.textColor, fontFamily: t.fontFamily, fontSize: 12 },
                    extraCssText: 'border-radius: 8px; box-shadow: 0 4px 16px rgba(0,0,0,0.12); padding: 10px 12px;',
                    formatter: (items) => {
                        if (!items || items.length === 0) return '';
                        let out = `<div class="font-semibold text-xs mb-1.5">${escapeHtml(items[0].axisValue)}</div>`;
                        items.forEach(it => {
                            const isPct = String(it.seriesName || '').includes('Margin');
                            const formatted = isPct
                                ? `${Number(it.value).toFixed(1)}%`
                                : `Rp ${Math.round(Number(it.value) || 0).toLocaleString('id-ID')}`;
                            const color = escapeHtml(it.color);
                            out += `
                                <div class="flex items-center justify-between gap-4 text-xs py-0.5">
                                    <span class="flex items-center gap-1.5" style="color: ${color}">
                                        <span class="w-2 h-2 rounded-full" style="background: ${color}"></span>
                                        ${escapeHtml(it.seriesName)}
                                    </span>
                                    <span class="font-semibold tabular-nums">${formatted}</span>
                                </div>
                            `;
                        });
                        out += `<div class="mt-1.5 pt-1 text-[10px] text-muted-foreground border-t border-border">Klik batang untuk melihat rincian tanggal transaksi</div>`;
                        return out;
                    }
                },
                grid: {
                    left: '2%',
                    right: '3%',
                    top: '10%',
                    bottom: '8%',
                    containLabel: true,
                },
                xAxis: {
                    type: 'category',
                    data: labels,
                    axisLine: { lineStyle: { color: t.borderColor } },
                    axisTick: { show: false },
                    axisLabel: {
                        color: t.mutedTextColor,
                        fontFamily: t.fontFamily,
                        fontSize: 11,
                        interval: Math.max(0, Math.floor(labels.length / 7) - 1),
                    },
                },
                yAxis: [
                    {
                        type: 'value',
                        splitLine: { lineStyle: { color: t.splitLineColor, type: 'dashed' } },
                        axisLabel: {
                            color: t.mutedTextColor,
                            fontFamily: t.fontFamily,
                            fontSize: 11,
                            formatter: (val) => formatCompactIDR(val),
                        },
                    },
                    {
                        type: 'value',
                        splitLine: { show: false },
                        axisLabel: {
                            color: t.mutedTextColor,
                            fontFamily: t.fontFamily,
                            fontSize: 11,
                            formatter: '{value}%',
                        },
                    }
                ],
                series: [
                    {
                        name: 'Gross Profit (IDR)',
                        type: 'bar',
                        yAxisIndex: 0,
                        barMaxWidth: 16,
                        itemStyle: {
                            color: t.isDark ? '#4ADE80' : '#10A37F',
                            borderRadius: [3, 3, 0, 0]
                        },
                        data: profits,
                    },
                    {
                        name: 'Margin %',
                        type: 'line',
                        sampling: 'lttb',
                        yAxisIndex: 1,
                        lineStyle: { width: 2.25, color: t.isDark ? '#FAFAFA' : '#18181B' },
                        itemStyle: { color: t.isDark ? '#FAFAFA' : '#18181B' },
                        showSymbol: false,
                        smooth: true,
                        data: margins,
                    }
                ]
            };
        },

        buildWaterfallOption(t) {
            const steps = this.chartData?.steps || [];
            const labels = steps.map(s => s.name);
            const baseData = [];
            const barData = [];
            let currentBase = 0;

            steps.forEach(s => {
                const val = Number(s.amount) || 0;
                if (s.is_subtotal || s.is_total) {
                    baseData.push(0);
                    barData.push({
                        value: val,
                        itemStyle: { color: t.accentColor }
                    });
                    currentBase = val;
                } else if (val < 0) {
                    const posVal = Math.abs(val);
                    currentBase = Math.max(0, currentBase - posVal);
                    baseData.push(currentBase);
                    barData.push({
                        value: posVal,
                        itemStyle: { color: t.cogsColor }
                    });
                } else {
                    baseData.push(currentBase);
                    barData.push({
                        value: val,
                        itemStyle: { color: t.primaryColor }
                    });
                    currentBase += val;
                }
            });

            return {
                textStyle: { fontFamily: t.fontFamily },
                animationDuration: 320,
                tooltip: {
                    className: 'echarts-tooltip',
                    trigger: 'axis',
                    axisPointer: { type: 'shadow' },
                    backgroundColor: t.tooltipBg,
                    borderColor: t.tooltipBorder,
                    textStyle: { color: t.textColor, fontFamily: t.fontFamily, fontSize: 12 },
                    formatter: (items) => {
                        const it = items.find(i => i.seriesName === 'Amount');
                        if (!it) return '';
                        const st = steps[it.dataIndex];
                        const val = Number(st?.amount) || 0;
                        return `
                            <div class="font-semibold text-xs mb-1">${escapeHtml(it.name)}</div>
                            <div class="text-xs tabular-nums font-bold" style="color: ${val < 0 ? t.cogsColor : t.accentColor}">
                                Rp ${Math.round(val).toLocaleString('id-ID')}
                            </div>
                            <div class="mt-1 text-[10px] text-muted-foreground">Klik step untuk detail akuntansi</div>
                        `;
                    }
                },
                grid: {
                    left: '2%',
                    right: '3%',
                    top: '10%',
                    bottom: '10%',
                    containLabel: true,
                },
                xAxis: {
                    type: 'category',
                    data: labels,
                    axisLine: { lineStyle: { color: t.borderColor } },
                    axisTick: { show: false },
                    axisLabel: {
                        color: t.mutedTextColor,
                        fontFamily: t.fontFamily,
                        fontSize: 11,
                        interval: 0,
                    },
                },
                yAxis: {
                    type: 'value',
                    splitLine: { lineStyle: { color: t.splitLineColor, type: 'dashed' } },
                    axisLabel: {
                        color: t.mutedTextColor,
                        fontFamily: t.fontFamily,
                        fontSize: 11,
                        formatter: (val) => formatCompactIDR(val),
                    },
                },
                series: [
                    {
                        name: 'Base',
                        type: 'bar',
                        stack: 'bridge',
                        itemStyle: { borderColor: 'transparent', color: 'transparent' },
                        data: baseData,
                    },
                    {
                        name: 'Amount',
                        type: 'bar',
                        stack: 'bridge',
                        barMaxWidth: 28,
                        data: barData,
                    }
                ]
            };
        },

        buildHeatmapOption(t) {
            const d = this.chartData || {};
            const days = d.days || ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];
            const hours = d.hours || ['07:00','08:00','09:00','10:00','11:00','12:00','13:00','14:00','15:00','16:00','17:00','18:00','19:00','20:00','21:00'];
            const matrix = d.matrix || [];

            // Convert matrix into [hourIndex, dayIndex, value]
            const points = [];
            let maxVal = 1;
            matrix.forEach((row, dayIdx) => {
                row.forEach((val, hourIdx) => {
                    const num = Number(val) || 0;
                    if (num > maxVal) maxVal = num;
                    points.push([hourIdx, dayIdx, num]);
                });
            });

            return {
                textStyle: { fontFamily: t.fontFamily },
                animationDuration: 320,
                tooltip: {
                    className: 'echarts-tooltip',
                    position: 'top',
                    backgroundColor: t.tooltipBg,
                    borderColor: t.tooltipBorder,
                    textStyle: { color: t.textColor, fontFamily: t.fontFamily, fontSize: 12 },
                    extraCssText: 'border-radius: 8px; box-shadow: 0 4px 16px rgba(0,0,0,0.12); padding: 8px 12px;',
                    formatter: (params) => {
                        const h = hours[params.data[0]];
                        const day = days[params.data[1]];
                        const v = Number(params.data[2]) || 0;
                        return `
                            <div class="font-semibold text-xs mb-0.5">${escapeHtml(day)}, ${escapeHtml(h)} WIB</div>
                            <div class="text-xs"><strong class="tabular-nums font-bold">${v}</strong> transaksi</div>
                            <div class="mt-1 text-[10px] text-muted-foreground border-t border-border pt-0.5">Klik sel jam untuk melihat tiket pesanan</div>
                        `;
                    }
                },
                grid: {
                    left: '4%',
                    right: '3%',
                    top: '4%',
                    bottom: '12%',
                    containLabel: true,
                },
                xAxis: {
                    type: 'category',
                    data: hours,
                    splitArea: { show: true, areaStyle: { color: ['transparent', t.isDark ? 'rgba(255,255,255,0.02)' : 'rgba(0,0,0,0.01)'] } },
                    axisLine: { lineStyle: { color: t.borderColor } },
                    axisTick: { show: false },
                    axisLabel: { color: t.mutedTextColor, fontFamily: t.fontFamily, fontSize: 10, interval: 1 },
                },
                yAxis: {
                    type: 'category',
                    data: days,
                    splitArea: { show: true },
                    axisLine: { lineStyle: { color: t.borderColor } },
                    axisTick: { show: false },
                    axisLabel: { color: t.mutedTextColor, fontFamily: t.fontFamily, fontSize: 11 },
                },
                visualMap: {
                    type: 'continuous',
                    min: 0,
                    max: Math.max(10, maxVal),
                    calculable: false,
                    orient: 'horizontal',
                    left: 'center',
                    bottom: 0,
                    itemWidth: 10,
                    itemHeight: 80,
                    text: ['Ramai', 'Sepi'],
                    textStyle: { color: t.mutedTextColor, fontFamily: t.fontFamily, fontSize: 10 },
                    inRange: {
                        color: [t.heatmapZero, t.heatmapMid, t.heatmapMax]
                    }
                },
                series: [{
                    name: 'Demand Heatmap',
                    type: 'heatmap',
                    data: points,
                    label: { show: false },
                    emphasis: {
                        itemStyle: {
                            shadowBlur: 8,
                            shadowColor: 'rgba(0, 0, 0, 0.4)'
                        }
                    }
                }]
            };
        },

        buildSparklineOption(t) {
            const vals = Array.isArray(this.chartData) ? this.chartData : (this.chartData?.values || []);
            const color = config.color || t.accentColor;

            return {
                grid: { left: 0, right: 0, top: 2, bottom: 2 },
                xAxis: { type: 'category', show: false },
                yAxis: { type: 'value', show: false },
                series: [{
                    type: 'line',
                    sampling: 'lttb',
                    data: vals,
                    showSymbol: false,
                    smooth: true,
                    lineStyle: { width: 1.25, color },
                    areaStyle: {
                        color: {
                            type: 'linear',
                            x: 0, y: 0, x2: 0, y2: 1,
                            colorStops: [
                                { offset: 0, color },
                                { offset: 1, color: 'transparent' }
                            ]
                        },
                        opacity: 0.12
                    }
                }]
            };
        },

        async setPeriod(p) {
            this.period = p;
            await this.fetchFilteredData();
        },

        async setGranularity(g) {
            this.granularity = g;
            await this.fetchFilteredData();
        },

        async setChartStyle(s) {
            this.chartStyle = s;
            this.renderCurrentChart();
        },

        toggleSeries(key) {
            if (this.activeSeries && this.activeSeries[key] !== undefined) {
                this.activeSeries[key] = !this.activeSeries[key];
                this.renderCurrentChart();
            }
        },

        async setMetricType(m) {
            this.metricType = m;
            await this.fetchFilteredData();
        },

        openDay(point) {
            window.dispatchEvent(new CustomEvent('open-dashboard-drilldown', {
                detail: { drilldownType: 'date', date: point.date, end_date: point.end_date },
            }));
        },

        openPayment(channel, date) {
            window.dispatchEvent(new CustomEvent('open-dashboard-drilldown', {
                detail: {
                    drilldownType: 'payment-method', method: channel, date,
                    period: this.appliedFilters.period, metric: this.appliedFilters.metricType,
                },
            }));
        },

        formatTableNumber(value, unit = 'revenue') {
            if (value == null) return '—';
            const display = Number(value).toLocaleString('id-ID');
            if (unit === 'payments') return display;
            if (unit === 'margin') return `${display}%`;
            return `Rp\u00a0${display}`;
        },

        retry() {
            if (this.failedFilters) {
                Object.assign(this, this.failedFilters);
                return this.fetchFilteredData();
            }

            this.error = '';
            return this.setupChart();
        },

        async fetchFilteredData() {
            if (!config.endpoint) {
                this.renderCurrentChart();
                return;
            }
            activeRequest?.abort();
            const request = new AbortController();
            activeRequest = request;
            const filters = { period: this.period, granularity: this.granularity, metricType: this.metricType };
            this.loading = true;
            this.error = '';
            this.failedFilters = null;
            try {
                const url = new URL(config.endpoint, window.location.origin);
                url.searchParams.set('period', filters.period);
                url.searchParams.set('granularity', filters.granularity);
                url.searchParams.set('metric', filters.metricType);
                Object.entries(config.scopeFilters ?? {}).forEach(([key, value]) => url.searchParams.set(key, value));

                const res = await fetch(url.toString(), {
                    headers: { 'Accept': 'application/json' },
                    signal: request.signal,
                });
                if (!res.ok) throw new Error(`HTTP ${res.status}`);
                const data = await res.json();
                if (isDisposed || activeRequest !== request) return;
                this.chartData = data;
                this.appliedFilters = filters;
                this.renderCurrentChart();
            } catch {
                if (isDisposed || activeRequest !== request) return;
                this.failedFilters = filters;
                Object.assign(this, this.appliedFilters);
                this.error = 'Filter gagal dimuat. Data terakhir masih ditampilkan.';
            } finally {
                if (activeRequest === request) {
                    activeRequest = null;
                    this.loading = false;
                }
            }
        },

        destroy() {
            activeDashboardCharts.delete(this);
            isDisposed = true;
            activeRequest?.abort();
            activeRequest = null;
            if (handleThemeChange) {
                window.removeEventListener('theme-changed', handleThemeChange);
                handleThemeChange = null;
            }
            if (resizeObserver) resizeObserver.disconnect();
            if (themeObserver) themeObserver.disconnect();
            if (layoutObserver) layoutObserver.disconnect();
            if (chartInstance) {
                chartInstance.dispose();
                chartInstance = null;
            }
        }
    };
}

if (typeof window !== 'undefined') {
    window.dashboardEcharts = dashboardEcharts;
}
