{{-- ========================================================================= --}}
{{-- SECTION B: REVENUE ANALYTICS (INTERACTIVE APACHE ECHARTS & CLICK DRILLDOWN) --}}
{{-- ========================================================================= --}}
@php
    $revSeries = $executiveData['revenue_series'] ?? [];
    $activeBranchName = $activeStoreName;
    $monthlyPlan = $executiveData['planVsActual'] ?? [];
@endphp

<section aria-label="Revenue Analytics"
         class="rounded-[8px] border border-border bg-card p-3.5 sm:p-4"
         x-data="dashboardEcharts({
             type: 'revenue',
             drilldownType: 'date',
             endpoint: '{{ route('dashboard.api.revenue-series') }}',
             data: @js($revSeries),
             period: '{{ $executiveData['period'] ?? '30d' }}',
             granularity: 'daily',
             chartStyle: 'line',
             scopeFilters: @js($scopeFilters)
         })">
    <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-3 pb-3 border-b border-border">
        <div>
            <div class="flex items-center gap-2">
                <h2 class="text-[13.5px] font-semibold text-foreground tracking-[-0.01em]">Revenue Analytics</h2>
                <span class="text-[10.5px] text-muted-foreground hidden sm:inline">· {{ $activeBranchName }}</span>
            </div>
            <p class="text-[11px] text-muted-foreground mt-0.5">
                Penjualan bruto dan net memakai tanggal bisnis tercatat. Jika bukti tanggal legacy tidak ada, laporan memakai tanggal order atau tanggal UTC retur; tanggal bisnisnya belum terverifikasi.
            </p>
            @if (($monthlyPlan['target_revenue'] ?? 0) > 0)
                <p class="mt-1 text-xs tabular-nums text-muted-foreground">
                    Bulan berjalan ({{ $monthlyPlan['target_period'] }}):
                    {{ $monthlyPlan['actual_formatted'] }} dari target bulanan {{ $monthlyPlan['target_formatted'] }}
                    ({{ $monthlyPlan['attainment_formatted'] }}).
                </p>
            @endif
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <!-- Series Toggles (Net Revenue, Prior Period, Target) -->
            <div role="group" aria-label="Seri penjualan" class="inline-flex flex-wrap items-center p-0.5 rounded-md bg-secondary border border-border">
                <button type="button" @click="toggleSeries('gross')" :aria-pressed="activeSeries.gross"
                        :class="activeSeries.gross ? 'bg-card font-semibold' : 'text-muted-foreground'"
                        class="min-h-8 rounded px-2 text-xs focus-visible:ring-2 focus-visible:ring-ring">Bruto</button>
                <button type="button"
                        @click="toggleSeries('net')"
                        :aria-pressed="activeSeries.net"
                        :class="(activeSeries?.net) ? 'bg-card text-foreground font-semibold shadow-xs' : 'text-muted-foreground hover:text-foreground opacity-60'"
                        class="px-2 py-0.5 rounded text-[11px] font-medium transition-all cursor-pointer flex items-center gap-1.5"
                        title="Tampilkan / Sembunyikan Net Revenue">
                    <span class="w-1.5 h-1.5 rounded-full shrink-0" :class="(activeSeries?.net) ? 'bg-positive' : 'bg-muted-foreground/40'"></span>
                    <span>Net Revenue</span>
                </button>
                <button type="button"
                        @click="toggleSeries('prior')"
                        :aria-pressed="activeSeries.prior"
                        :class="(activeSeries?.prior) ? 'bg-card text-foreground font-semibold shadow-xs' : 'text-muted-foreground hover:text-foreground opacity-60'"
                        class="px-2 py-0.5 rounded text-[11px] font-medium transition-all cursor-pointer flex items-center gap-1.5"
                        title="Tampilkan / Sembunyikan Prior Period">
                    <span class="w-2 h-0.5 shrink-0" :class="(activeSeries?.prior) ? 'bg-muted-foreground' : 'bg-muted-foreground/30'"></span>
                    <span>Prior Period</span>
                </button>
                <button type="button"
                        @click="toggleSeries('target')"
                        :aria-pressed="activeSeries.target"
                        :disabled="!(chartData.target_series || []).some(value => value != null)"
                        :class="(activeSeries?.target) ? 'bg-card text-foreground font-semibold shadow-xs' : 'text-muted-foreground hover:text-foreground opacity-60'"
                        class="px-2 py-0.5 rounded text-[11px] font-medium transition-all cursor-pointer flex items-center gap-1.5"
                        title="Tampilkan / Sembunyikan Target Penjualan (KPI-PLN-01)">
                    <span class="w-1.5 h-1.5 rounded-full border border-warning shrink-0" :class="(activeSeries?.target) ? 'bg-warning' : 'bg-transparent'"></span>
                    <span>Target Bulanan</span>
                </button>
            </div>

            <!-- Line / Bar Switcher -->
            <div role="group" aria-label="Chart style" class="inline-flex items-center p-0.5 rounded-md bg-secondary border border-border">
                <button type="button"
                        @click="setChartStyle('line')"
                        :class="chartStyle === 'line' ? 'bg-card text-foreground font-semibold shadow-xs' : 'text-muted-foreground hover:text-foreground'"
                        class="px-2 py-0.5 rounded text-[11px] font-medium transition-colors cursor-pointer"
                        title="Tampilan Grafik Garis">
                    Line
                </button>
                <button type="button"
                        @click="setChartStyle('bar')"
                        :class="chartStyle === 'bar' ? 'bg-card text-foreground font-semibold shadow-xs' : 'text-muted-foreground hover:text-foreground'"
                        class="px-2 py-0.5 rounded text-[11px] font-medium transition-colors cursor-pointer"
                        title="Tampilan Grafik Batang">
                    Bar
                </button>
            </div>

            <!-- Daily / Weekly / Monthly Switcher -->
            <div role="group" aria-label="Chart granularity" class="inline-flex items-center p-0.5 rounded-md bg-secondary border border-border">
                @foreach(['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly'] as $gKey => $gLbl)
                    <button type="button"
                            @click="setGranularity('{{ $gKey }}')"
                            :class="granularity === '{{ $gKey }}' ? 'bg-card text-foreground font-semibold shadow-xs' : 'text-muted-foreground hover:text-foreground'"
                            class="px-2.5 py-0.5 rounded text-[11px] font-medium transition-colors cursor-pointer">
                        {{ $gLbl }}
                    </button>
                @endforeach
            </div>
        </div>
    </div>

    <!-- ECharts Render Canvas -->
    <div class="relative w-full h-[220px] sm:h-[240px] select-none mt-2.5">
        <div x-show="loading || (!chartReady && !error)" role="status"
             class="absolute inset-0 bg-card/60 backdrop-blur-xs flex items-center justify-center z-10 transition-opacity"
             x-cloak>
            <div class="flex items-center gap-2 text-xs font-medium text-muted-foreground">
                <span class="w-2 h-2 rounded-full bg-accent animate-ping"></span>
                <span>Memuat data analitik...</span>
            </div>
        </div>
        <div x-ref="chartContainer" class="w-full h-full"></div>
    </div>
    @include('dashboard.partials.executive.chart-data-table', ['chartKind' => 'revenue'])
</section>
