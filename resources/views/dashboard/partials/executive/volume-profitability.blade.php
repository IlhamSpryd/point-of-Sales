{{-- ========================================================================= --}}
{{-- SECTION C1: VOLUME & PROFITABILITY (STACKED BAR & DUAL-AXIS COMBO ECHARTS) --}}
{{-- ========================================================================= --}}
@php
    $pm = $executiveData['payment_methods'] ?? [];

    $profCombo = $executiveData['profitability_combo'] ?? [];
    $hasMargin = !empty($executiveData['has_profit_margin_permission']);
@endphp

<section aria-label="Volume and Profitability" class="grid grid-cols-1 xl:grid-cols-2 gap-3">
    <!-- Panel 1: Transactions by Payment Method (Stacked Vertical Bar Chart) -->
    <div class="rounded-[10px] border border-border bg-card p-3.5 sm:p-4 flex flex-col justify-between"
         x-data="dashboardEcharts({
             type: 'stacked-bar',
             drilldownType: 'payment-method',
             endpoint: '{{ route('dashboard.api.payment-volume') }}',
             data: @js($pm),
             period: '{{ $executiveData['period'] ?? '30d' }}',
             metricType: 'revenue',
             scopeFilters: @js($scopeFilters)
         })">
        <div>
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 mb-2">
                <div>
                    <h3 class="text-[13.5px] font-semibold text-foreground tracking-[-0.01em]">Payment Method Volume</h3>
                    <p class="mt-0.5 text-xs text-muted-foreground">Periode panel dapat diubah sendiri. Capture tercatat (WIB) sebelum refund.</p>
                    <p class="mt-1 text-xs tabular-nums text-muted-foreground">
                        <span x-text="chartData.stacked_bar?.dates?.[0] ?? '—'"></span>
                        –
                        <span x-text="chartData.stacked_bar?.dates?.at(-1) ?? '—'"></span>
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-1.5">
                    <!-- Period Filter 7D | 14D | 30D -->
                    <div role="group" aria-label="Filter payment period" class="inline-flex items-center p-0.5 rounded-md bg-secondary border border-border">
                        @foreach(['7d' => '7D', '14d' => '14D', '30d' => '30D'] as $pVal => $pLbl)
                            <button type="button"
                                    @click="setPeriod('{{ $pVal }}')"
                                    :aria-pressed="period === '{{ $pVal }}'"
                                    :class="period === '{{ $pVal }}' ? 'bg-card text-foreground font-semibold shadow-xs' : 'text-muted-foreground hover:text-foreground'"
                                    class="px-1.5 py-0.5 rounded text-[10.5px] font-medium transition-colors cursor-pointer">
                                {{ $pLbl }}
                            </button>
                        @endforeach
                    </div>

                    <!-- Revenue vs Tx Count Switcher -->
                    <div role="group" aria-label="Toggle metric revenue or count" class="inline-flex items-center p-0.5 rounded-md bg-secondary border border-border">
                        <button type="button"
                                @click="setMetricType('revenue')"
                                :class="metricType === 'revenue' ? 'bg-card text-foreground font-semibold shadow-xs' : 'text-muted-foreground hover:text-foreground'"
                                class="px-2 py-0.5 rounded text-[10.5px] font-medium transition-colors cursor-pointer"
                                :aria-pressed="metricType === 'revenue'">
                            Nominal
                        </button>
                        <button type="button"
                                @click="setMetricType('payments')"
                                :class="metricType === 'payments' ? 'bg-card text-foreground font-semibold shadow-xs' : 'text-muted-foreground hover:text-foreground'"
                                class="px-2 py-0.5 rounded text-[10.5px] font-medium transition-colors cursor-pointer"
                                :aria-pressed="metricType === 'payments'">
                            Pembayaran
                        </button>
                    </div>
                </div>
            </div>

            <!-- ECharts Stacked Bar Container -->
            <div class="relative w-full h-[220px] sm:h-[230px] select-none mt-2">
                <div x-show="loading || (!chartReady && !error)" role="status" class="absolute inset-0 bg-card/60 backdrop-blur-xs flex items-center justify-center z-10 text-xs text-muted-foreground" x-cloak>
                    Memuat grafik pembayaran…
                </div>
                <div x-ref="chartContainer" class="w-full h-full"></div>
            </div>

            <!-- Payment Method Legend -->
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 pt-2.5 mt-2 border-t border-border text-[11px]">
                <template x-for="item in (chartData.items || [])" :key="item.key">
                    <div class="flex flex-wrap items-center gap-1.5">
                        <span class="font-medium text-foreground" x-text="item.name"></span>
                        <span class="text-muted-foreground tabular-nums"
                              x-text="(appliedFilters.metricType === 'payments' ? chartData.total_payments : chartData.total_volume) > 0 ? item.share_pct + '%' : '—'"></span>
                    </div>
                </template>
            </div>
        </div>

        <div class="mt-3 pt-2.5 border-t border-border flex items-center justify-between text-[10.5px] text-muted-foreground">
            <span class="tabular-nums" x-text="(chartData.total_orders ?? '—') + ' pesanan unik'"></span>
            <span class="tabular-nums font-medium text-foreground" x-text="'Total: ' + (chartData.total_label || '—')"></span>
        </div>
        @include('dashboard.partials.executive.chart-data-table', ['chartKind' => 'payments'])
    </div>

    <!-- Panel 2: Gross Profit and Margin % Evolution (Dual-Axis Combo Chart) -->
    <div class="rounded-[10px] border border-border bg-card p-3.5 sm:p-4 flex flex-col justify-between"
         x-data="dashboardEcharts({
             type: 'profitability',
             drilldownType: 'date',
             endpoint: '{{ route('dashboard.api.profitability-combo') }}',
             data: @js($profCombo),
             period: '{{ $executiveData['period'] ?? '30d' }}',
             granularity: 'daily',
             scopeFilters: @js($scopeFilters)
         })">
        <div>
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 mb-2">
                <div>
                    <h3 class="text-[13.5px] font-semibold text-foreground tracking-[-0.01em]">Sales &amp; Profit Margin Evolution</h3>
                    <p class="mt-0.5 text-xs text-muted-foreground">HPP mengikuti catatan transaksi. Periode panel dapat diubah sendiri.</p>
                    @if ($hasMargin)
                        <p class="mt-1 text-xs tabular-nums text-muted-foreground">
                            <span x-text="chartData.data?.[0]?.date ?? '—'"></span>
                            –
                            <span x-text="chartData.data?.at(-1)?.end_date ?? '—'"></span>
                        </p>
                    @endif
                </div>
                <div class="flex items-center gap-1.5 shrink-0">
                    @if($hasMargin)
                        <!-- Period Filter 7D | 14D | 30D -->
                        <div role="group" aria-label="Filter margin period" class="inline-flex items-center p-0.5 rounded-md bg-secondary border border-border">
                            @foreach(['7d' => '7D', '14d' => '14D', '30d' => '30D'] as $pVal => $pLbl)
                                <button type="button"
                                        @click="setPeriod('{{ $pVal }}')"
                                        :aria-pressed="period === '{{ $pVal }}'"
                                        :class="period === '{{ $pVal }}' ? 'bg-card text-foreground font-semibold shadow-xs' : 'text-muted-foreground hover:text-foreground'"
                                        class="px-1.5 py-0.5 rounded text-[10.5px] font-medium transition-colors cursor-pointer">
                                    {{ $pLbl }}
                                </button>
                            @endforeach
                        </div>

                        <!-- Granularity Daily | Weekly -->
                        <div role="group" aria-label="Toggle granularity" class="inline-flex items-center p-0.5 rounded-md bg-secondary border border-border">
                            <button type="button"
                                    @click="setGranularity('daily')"
                                    :class="granularity === 'daily' ? 'bg-card text-foreground font-semibold shadow-xs' : 'text-muted-foreground hover:text-foreground'"
                                    class="px-2 py-0.5 rounded text-[10.5px] font-medium transition-colors cursor-pointer">
                                Daily
                            </button>
                            <button type="button"
                                    @click="setGranularity('weekly')"
                                    :class="granularity === 'weekly' ? 'bg-card text-foreground font-semibold shadow-xs' : 'text-muted-foreground hover:text-foreground'"
                                    class="px-2 py-0.5 rounded text-[10.5px] font-medium transition-colors cursor-pointer">
                                Weekly
                            </button>
                        </div>
                    @else
                        <span class="text-[11px] font-medium text-muted-foreground flex items-center gap-1">
                            <span class="material-symbols-rounded text-xs">lock</span> Protected
                        </span>
                    @endif
                </div>
            </div>

            @if($hasMargin && !empty($profCombo['labels'] ?? []))
                <!-- ECharts Dual Axis Combo Container -->
                <div class="relative w-full h-[220px] sm:h-[230px] select-none mt-2">
                    <div x-show="loading || (!chartReady && !error)" role="status" class="absolute inset-0 bg-card/60 backdrop-blur-xs flex items-center justify-center z-10 text-xs text-muted-foreground" x-cloak>
                        Memuat grafik laba…
                    </div>
                    <div x-ref="chartContainer" class="w-full h-full"></div>
                </div>

                <!-- Combo Chart Legend -->
                <div class="flex items-center gap-4 pt-2.5 mt-2 border-t border-border text-[11px]">
                    <div class="flex items-center gap-1.5">
                        <span class="w-2.5 h-2.5 rounded-xs bg-positive"></span>
                        <span class="font-medium text-foreground">Gross Profit (IDR)</span>
                    </div>
                    <div class="flex items-center gap-1.5">
                        <span class="w-3 h-0.5 bg-foreground"></span>
                        <span class="font-medium text-foreground">Margin %</span>
                    </div>
                </div>
            @else
                <div class="py-12 text-center text-xs text-muted-foreground space-y-1">
                    <span class="material-symbols-rounded text-2xl text-muted-foreground">analytics</span>
                    <p>{{ $hasMargin ? 'No recipe COGS or transaction movements recorded in this period.' : 'Profit margin metrics require elevated role authorization.' }}</p>
                </div>
            @endif
            @if ($hasMargin)
                @include('dashboard.partials.executive.chart-data-table', ['chartKind' => 'profit'])
            @endif
        </div>

        <div class="mt-3 pt-2.5 border-t border-border text-[10.5px] text-muted-foreground">
            Laba dan margin tidak ditampilkan jika HPP historis tidak diketahui.
        </div>
    </div>
</section>
