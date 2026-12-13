{{-- ========================================================================= --}}
{{-- SECTION C3: OUTLET COMPARISON & SALES MIX — COMPACT 14" SCALE & ZERO PILLS --}}
{{-- ========================================================================= --}}
@php
    $outlets = $executiveData['outlet_comparison'] ?? $executiveData['branch_ranking'] ?? [];
    if ($activeStoreId !== null) {
        $outlets = array_filter($outlets, static fn (array $outlet): bool => $outlet['store_id'] === $activeStoreId);
    }
    $salesMix = $executiveData['sales_mix'] ?? [];
    $byCat = $salesMix['by_category'] ?? [];
    $byPay = $salesMix['by_payment_method'] ?? [];
    $hasMargin = !empty($executiveData['has_profit_margin_permission']);
    $maxNetRev = !empty($outlets) ? max(array_column($outlets, 'revenue') ?: [1]) : 1;
    if ($maxNetRev <= 0) $maxNetRev = 1;
@endphp

<div class="space-y-3" aria-label="Outlet Comparison and Sales Mix">
    <!-- Panel 1: Sortable Outlet Comparison Table -->
    <div class="rounded-[10px] border border-border bg-card p-3.5 sm:p-4">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 mb-2.5">
            <div>
                <h3 class="text-sm font-semibold text-foreground">{{ $activeStoreId === null ? 'Perbandingan cabang' : 'Kinerja cabang' }}</h3>
                <p class="text-xs text-muted-foreground mt-0.5">Porsi dihitung dari penjualan net pada cakupan laporan. Progres target memakai bulan penuh jika tersedia.</p>
            </div>
            @if($activeStoreId !== null && $canConsolidateDashboard)
                <a href="{{ route('dashboard', ['view' => 'executive', 'period' => $dashboardPeriod, 'scope' => 'all'] + request()->only('company_id')) }}" data-dashboard-link data-dashboard-label="Semua cabang berizin"
                   class="text-[11px] font-semibold text-positive hover:underline self-start sm:self-auto flex items-center gap-1">
                    <span class="material-symbols-rounded text-sm">arrow_back</span>
                    <span>Bandingkan semua cabang berizin</span>
                </a>
            @endif
        </div>

        <div class="overflow-x-auto -mx-3.5 sm:-mx-4 px-3.5 sm:px-4">
            <table class="w-full min-w-[780px] text-xs text-left border-collapse">
                <thead>
                    <tr class="border-b border-border text-muted-foreground font-semibold text-[11px]">
                        <th scope="col" class="py-2 pr-3 text-left">Outlet / Branch</th>
                        <th scope="col" class="py-2 px-3 text-right">Net Revenue</th>
                        <th scope="col" class="py-2 px-3 text-right">Gross Profit</th>
                        <th scope="col" class="py-2 px-3 text-right">Transactions</th>
                        <th scope="col" class="py-2 px-3 text-right">Avg Ticket</th>
                        <th scope="col" class="py-2 px-3 text-left w-36">Progres Target Bulanan</th>
                        <th scope="col" class="py-2 px-3 text-left w-24">Trend</th>
                        <th scope="col" class="py-2 pl-3 pr-4 text-right whitespace-nowrap">Share</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border/60">
                    @forelse($outlets as $idx => $outlet)
                        @php
                            $rev = (float) ($outlet['revenue'] ?? ($outlet['net_sales'] ?? 0));
                            $gp = $outlet['gross_profit_formatted'] ?? '—';
                            $mg = $outlet['gross_margin_formatted'] ?? '—';
                            $tx = (int) ($outlet['orders_count'] ?? 0);
                            $atv = $tx > 0 ? round($rev / $tx) : 0;
                            $attain = $outlet['attainment_pct'] ?? null;
                            $share = $activeStoreId !== null ? ($rev > 0 ? 100 : 0) : ($outlet['share_pct'] ?? 0);
                            $isCurrentStore = $activeStoreId === $outlet['store_id'];
                            $district = !empty($outlet['district']) && $outlet['district'] !== 'Jakarta' ? $outlet['district'] : ($outlet['code'] ?? 'Outlet Branch');

                            $spData = $outlet['sparkline'] ?? [];
                            $spMin = !empty($spData) ? min($spData) : 0;
                            $spMax = !empty($spData) ? max($spData) : 1;
                            $spRange = $spMax - $spMin ?: 1;
                            $spPoints = '';
                            $spN = count($spData);
                            if ($spN > 1) {
                                $pts = [];
                                foreach ($spData as $spi => $spVal) {
                                    $spx = round(($spi / ($spN - 1)) * 96 + 2, 1);
                                    $spy = round(20 - (($spVal - $spMin) / $spRange) * 16, 1);
                                    $pts[] = ($spi === 0 ? 'M' : 'L') . $spx . ' ' . $spy;
                                }
                                $spPoints = implode(' ', $pts);
                            }
                        @endphp
                        <tr wire:key="outlet-comp-row-{{ $outlet['id'] ?? $idx }}"
                            class="transition-colors hover:bg-secondary/40 {{ $isCurrentStore ? 'bg-secondary font-semibold' : '' }}">
                            <td class="py-2 pr-3">
                                <a data-dashboard-link data-dashboard-label="{{ $outlet['name'] }}"
                                   href="{{ route('dashboard', ['view' => 'executive', 'period' => $dashboardPeriod, 'store_id' => $outlet['store_id']] + request()->only('company_id')) }}"
                                   class="font-semibold text-foreground inline-flex min-h-11 items-center gap-1.5 underline focus-visible:ring-2 focus-visible:ring-ring">
                                    <span class="material-symbols-rounded text-sm text-muted-foreground" aria-hidden="true">storefront</span>
                                    <span>{{ $outlet['name'] }}</span>
                                </a>
                                <div class="text-[10.5px] text-muted-foreground">{{ $district }}</div>
                            </td>
                            <td class="py-2 px-3 text-right tabular-nums w-44">
                                <div class="font-semibold text-foreground">Rp {{ number_format($rev, 0, ',', '.') }}</div>
                                <div class="h-1 rounded-[2px] bg-secondary overflow-hidden mt-1">
                                    <div class="h-full rounded-[2px] bg-primary" style="width: {{ min(100, max(0, round(($rev / $maxNetRev) * 100))) }}%"></div>
                                </div>
                            </td>
                            <td class="py-2 px-3 text-right tabular-nums">
                                @if($hasMargin)
                                    <div class="font-semibold text-foreground">{{ $gp }}</div>
                                    <div class="text-[10.5px] text-muted-foreground">{{ $mg }} margin</div>
                                @else
                                    <span class="text-muted-foreground">—</span>
                                @endif
                            </td>
                            <td class="py-2 px-3 text-right tabular-nums font-medium text-foreground">
                                {{ number_format($tx) }} tx
                            </td>
                            <td class="py-2 px-3 text-right tabular-nums font-medium text-foreground">
                                Rp {{ number_format($atv, 0, ',', '.') }}
                            </td>
                            <td class="py-2 px-3 w-36">
                                @if ($attain !== null)
                                <div class="flex items-center gap-2">
                                    <span class="relative flex-1 h-1.5 rounded-[2px] bg-secondary overflow-hidden" title="Acuan kalender; penanda pada 100%">
                                        <span class="absolute left-0 top-0 h-full rounded-[2px] {{ $attain >= 100 ? 'bg-positive' : 'bg-primary' }}"
                                             style="width: {{ min(100, max(0, ($attain / 120) * 100)) }}%"></span>
                                        <span class="absolute -top-0.5 h-2.5 w-px bg-foreground" style="left: {{ (100 / 120) * 100 }}%"></span>
                                    </span>
                                    <span class="tabular-nums text-xs font-semibold text-foreground w-10 text-right">{{ round($attain) }}%</span>
                                </div>
                                @else
                                    <span aria-label="Acuan target tidak tersedia" class="text-muted-foreground">—</span>
                                @endif
                            </td>
                            <td class="py-2 px-3 w-24">
                                @if(!empty($spPoints))
                                    <svg aria-hidden="true" viewBox="0 0 100 24" class="w-full h-4 overflow-visible" preserveAspectRatio="none">
                                        <path d="{{ $spPoints }}" fill="none" stroke="currentColor" class="text-positive" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"></path>
                                    </svg>
                                @else
                                    <span class="text-muted-foreground text-[10px]">—</span>
                                @endif
                            </td>
                            <td class="py-2 pl-3 pr-4 text-right tabular-nums font-bold text-foreground whitespace-nowrap">
                                {{ $share }}%
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="py-6 text-center text-xs text-muted-foreground">
                                No branch performance data recorded in this period.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <p class="text-[10.5px] text-muted-foreground mt-2">
            Revenue bars share one relative scale across outlets. Click an outlet row to view focused telemetry.
        </p>
    </div>

    <!-- Panel 2: Sales Mix (Ranked Bars for Category & Payment Method) -->
    <div class="grid grid-cols-1 xl:grid-cols-2 gap-3">
        <!-- Sales Mix: Category -->
        <div class="rounded-[8px] border border-border bg-card p-3.5 sm:p-4 flex flex-col gap-3">
            <div>
                <h3 class="text-[12.5px] font-semibold text-foreground tracking-[-0.01em]">Revenue by Category</h3>
                <p class="text-[11px] text-muted-foreground mt-0.5">Top performing product categories by sales contribution</p>
            </div>
            <div class="space-y-1.5 mt-1">
                @forelse($byCat as $c)
                    <div class="py-1.5 space-y-1">
                        <div class="flex items-center justify-between text-[11.5px]">
                            <span class="font-medium text-foreground truncate max-w-[60%]">{{ $c['name'] }}</span>
                            <span class="tabular-nums text-muted-foreground">
                                <strong class="text-foreground font-semibold">{{ $c['revenue_formatted'] }}</strong>
                                ({{ $c['share_pct'] }}% · {{ number_format($c['units_sold']) }} units)
                            </span>
                        </div>
                        <div class="h-[4px] rounded-full bg-muted overflow-hidden">
                            <div class="h-full rounded-full bg-primary" style="width: {{ min(100, max(0, (float)$c['share_pct'])) }}%"></div>
                        </div>
                    </div>
                @empty
                    <div class="py-6 text-center text-xs text-muted-foreground">
                        No product category sales recorded.
                    </div>
                @endforelse
            </div>
        </div>

        <!-- Sales Mix: Payment Method -->
        <div class="rounded-[8px] border border-border bg-card p-3.5 sm:p-4 flex flex-col gap-3">
            <div>
                <h3 class="text-sm font-semibold text-foreground">Komposisi nominal capture</h3>
                <p class="text-[11px] text-muted-foreground mt-0.5">Volume share by payment gateway and cash register</p>
            </div>
            <div class="space-y-1.5 mt-1">
                @forelse($byPay as $p)
                    <div class="py-1.5 space-y-1">
                        <div class="flex items-center justify-between text-[11.5px]">
                            <span class="font-medium text-foreground truncate max-w-[60%]">{{ $p['name'] }}</span>
                            <span class="tabular-nums text-muted-foreground">
                                <strong class="text-foreground font-semibold">{{ $p['amount_formatted'] }}</strong>
                                ({{ $p['share_pct'] }}% · {{ number_format($p['count']) }} pembayaran)
                            </span>
                        </div>
                        <div class="h-[4px] rounded-full bg-muted overflow-hidden">
                            <div class="h-full rounded-full bg-positive" style="width: {{ min(100, max(0, (float)$p['share_pct'])) }}%"></div>
                        </div>
                    </div>
                @empty
                    <div class="py-6 text-center text-xs text-muted-foreground">
                        Belum ada pembayaran tercatat pada cakupan ini.
                    </div>
                @endforelse
            </div>
        </div>
    </div>
</div>
