{{-- ========================================================================= --}}
{{-- ARCHETYPE VIEW: EXECUTIVE BI WORKSPACE (CANVAS DESIGNED WCAG 2.2 AAA)      --}}
{{-- SECTIONS A–G + 3-STATE GL NOTICE + 7 SLIDE-OVER INSPECTOR DRAWERS          --}}
{{-- ========================================================================= --}}
@if($activeArchetype === 'executive' || empty($activeArchetype))
    @php
        $scopeFilters = array_filter([
            'store_id' => $executiveData['store_id'] ?? null,
            'company_id' => $executiveData['company_id'] ?? null,
            'scope' => ($executiveData['is_consolidated'] ?? false) ? 'all' : null,
        ], static fn ($value) => $value !== null);
    @endphp
    <div class="space-y-4 sm:space-y-5 w-full"
         aria-label="Executive BI Workspace"
         x-data="{
             scopeFilters: @js($scopeFilters),
             kpiDrawerOpen: false,
             selectedKpi: 'grossRevenue',

             productDrawerOpen: false,
             selectedProduct: null,
             productBomData: null,
             isLoadingBom: false,

             receiptDrawerOpen: false,
             selectedReceipt: null,
             receiptDetailData: null,
             isLoadingReceipt: false,

             dateDrawerOpen: false,
             selectedDate: null,
             dateDetailData: null,
             isLoadingDate: false,

             hourlyDrawerOpen: false,
             selectedHourly: null,
             hourlyDetailData: null,
             isLoadingHourly: false,

             paymentDrawerOpen: false,
             selectedPayment: null,
             paymentDetailData: null,
             isLoadingPayment: false,

             waterfallDrawerOpen: false,
             selectedWaterfall: null,
             waterfallDetailData: null,
             isLoadingWaterfall: false,
             drawerRequest: null,
             drawerError: '',
             retryDrawer: null,
             async loadDrawer(url, dataKey, loadingKey) {
                 this.cancelDrawerRequest();
                 const request = new AbortController();
                 this.drawerRequest = request;
                 this.retryDrawer = () => this.loadDrawer(url, dataKey, loadingKey);
                 this[loadingKey] = true;
                 const endpoint = new URL(url, window.location.origin);
                 Object.entries(this.scopeFilters).forEach(([key, value]) => endpoint.searchParams.set(key, value));
                 try {
                     const response = await fetch(endpoint, { headers: { Accept: 'application/json' }, signal: request.signal });
                     if (!response.ok) throw new Error(`HTTP ${response.status}`);
                     const result = await response.json();
                     if (this.drawerRequest === request) this[dataKey] = result;
                 } catch {
                     if (this.drawerRequest === request) this.drawerError = 'Rincian tidak dapat dimuat.';
                 } finally {
                     if (this.drawerRequest === request) {
                         this[loadingKey] = false;
                         this.drawerRequest = null;
                     }
                 }
             },
             cancelDrawerRequest() {
                 this.drawerRequest?.abort();
                 this.drawerRequest = null;
                 this.drawerError = '';
                 this.retryDrawer = null;
             },
             destroy() {
                 this.cancelDrawerRequest();
             },
             closeDrawers() {
                 this.closeKpiDrawer();
                 this.closeProductDrawer();
                 this.closeReceiptDrawer();
                 this.closeDateDrawer();
                 this.closeHourlyDrawer();
                 this.closePaymentDrawer();
                 this.closeWaterfallDrawer();
             },

             openKpiDrawer(kpiKey) {
                 this.closeDrawers();
                 this.selectedKpi = kpiKey;
                 this.kpiDrawerOpen = true;
             },
             closeKpiDrawer() {
                 this.kpiDrawerOpen = false;
             },
             get kpiMeta() {
                 const kpi = this.selectedKpi;
                 const k = @js($executiveData['kpi'] ?? $executiveData['accrualSales'] ?? []);
                 const gross = Number(k.gross_sales || 0);
                 const net = Number(k.net_sales || 0);
                 const tx = Number(k.total_orders || 0);
                 const atv = Number(k.aov || 0);
                 const profit = Number(k.gross_profit || 0);
                 const margin = Number(k.gross_margin_pct || 0);
                 const formatIDR = (v) => 'Rp ' + Math.round(v).toLocaleString('id-ID');

                 switch(kpi) {
                     case 'grossRevenue':
                         return {
                             title: 'Rincian penjualan bruto',
                              subtitle: 'Subtotal barang sebelum diskon dan retur',
                             label: 'Penjualan bruto',
                             valueFormatted: formatIDR(gross),
                              delta: null,
                             description: 'Jumlah subtotal barang untuk cabang dan periode yang ditampilkan.'
                         };
                     case 'netRevenue':
                         return {
                             title: 'Rincian penjualan net POS',
                             subtitle: 'Subtotal barang dikurangi diskon dan retur net',
                             label: 'Net Sales',
                             valueFormatted: formatIDR(net),
                             delta: k.net_sales_delta || '+0.0%',
                             isPositive: !String(k.net_sales_delta || '').startsWith('-'),
                             description: 'Penjualan operasional menurut tanggal bisnis POS. Buku besar memakai tanggal posting tersendiri.'
                         };
                     case 'transactions':
                         return {
                             title: 'Total Transactions Volume',
                             subtitle: 'Pesanan yang diakui pada cakupan laporan',
                             label: 'Transactions',
                             valueFormatted: tx.toLocaleString('id-ID') + ' tx',
                             delta: k.orders_delta || '+0.0%',
                             isPositive: !String(k.orders_delta || '').startsWith('-'),
                             description: 'Jumlah pesanan berbayar yang berhasil diselesaikan di kasir.'
                         };
                     case 'atv':
                         return {
                             title: 'Average Transaction Value (ATV / AOV)',
                             subtitle: 'Average spending per customer transaction basket',
                             label: 'Basket Size (ATV)',
                             valueFormatted: formatIDR(atv),
                              delta: null,
                             description: 'Penjualan net dibagi jumlah pesanan pada cakupan ini.'
                         };
                     case 'grossProfit':
                         return {
                             title: 'Gross Profit & Margin %',
                             subtitle: 'Net sales minus Cost of Goods Sold (BOM / HPP)',
                             label: 'Gross Profit',
                              valueFormatted: k.gross_profit == null ? (@js((bool) ($executiveData['has_profit_margin_permission'] ?? false)) ? 'Belum tersedia' : 'Protected') : formatIDR(profit),
                              delta: k.gross_margin_pct == null || net <= 0 ? null : margin + '% Margin',
                             isPositive: margin >= 40,
                             description: 'Keuntungan kotor operasional setelah dikurangi biaya bahan baku.'
                         };
                     default:
                         return {
                              title: 'Active Orders',
                              subtitle: 'Snapshot pesanan pada saat data dimuat',
                             label: 'Live Orders',
                              valueFormatted: k.active_orders == null ? '—' : Number(k.active_orders).toLocaleString('id-ID'),
                              delta: null,
                              description: 'Riwayat jumlah pesanan aktif tidak tersedia.'
                         };
                 }
             },

             openProductDrawer(item) {
                 this.closeDrawers();
                 this.selectedProduct = item;
                 this.productBomData = null;
                 this.productDrawerOpen = true;
                 return this.loadDrawer('{{ url('/dashboard/products') }}/' + item.product_id + '/recipe-bom', 'productBomData', 'isLoadingBom');
             },
             closeProductDrawer() {
                 if (this.productDrawerOpen) this.cancelDrawerRequest();
                 this.productDrawerOpen = false;
                 this.selectedProduct = null;
                 this.productBomData = null;
             },

             openReceiptDrawer(tx) {
                 this.closeDrawers();
                 this.selectedReceipt = tx;
                 this.receiptDetailData = null;
                 this.receiptDrawerOpen = true;
                 return this.loadDrawer('{{ url('/dashboard/orders') }}/' + tx.id + '/receipt', 'receiptDetailData', 'isLoadingReceipt');
             },
             closeReceiptDrawer() {
                 if (this.receiptDrawerOpen) this.cancelDrawerRequest();
                 this.receiptDrawerOpen = false;
                 this.selectedReceipt = null;
                 this.receiptDetailData = null;
             },

             closeDateDrawer() {
                 if (this.dateDrawerOpen) this.cancelDrawerRequest();
                 this.dateDrawerOpen = false;
                 this.selectedDate = null;
                 this.dateDetailData = null;
             },
             closeHourlyDrawer() {
                 if (this.hourlyDrawerOpen) this.cancelDrawerRequest();
                 this.hourlyDrawerOpen = false;
                 this.selectedHourly = null;
                 this.hourlyDetailData = null;
             },
             closePaymentDrawer() {
                 if (this.paymentDrawerOpen) this.cancelDrawerRequest();
                 this.paymentDrawerOpen = false;
                 this.selectedPayment = null;
                 this.paymentDetailData = null;
             },
             closeWaterfallDrawer() {
                 if (this.waterfallDrawerOpen) this.cancelDrawerRequest();
                 this.waterfallDrawerOpen = false;
                 this.selectedWaterfall = null;
                 this.waterfallDetailData = null;
             },

             handleDrilldown(detail) {
                 if (!detail) return;
                 this.closeDrawers();
                 const period = detail.period || '{{ $executiveData['period'] ?? '30d' }}';
                 switch (detail.drilldownType) {
                     case 'date':
                         if (!detail.date) return;
                         this.selectedDate = detail.date;
                         this.dateDetailData = null;
                         this.dateDrawerOpen = true;
                         return this.loadDrawer(
                             '{{ route('dashboard.api.drilldown.date') }}?' + new URLSearchParams({ date: detail.date, end_date: detail.end_date || detail.date }),
                             'dateDetailData', 'isLoadingDate',
                         );
                     case 'hourly':
                         this.selectedHourly = detail;
                         this.hourlyDetailData = null;
                         this.hourlyDrawerOpen = true;
                         return this.loadDrawer(
                             '{{ route('dashboard.api.drilldown.hourly') }}?' + new URLSearchParams({ day_of_week: detail.day_of_week, hour: detail.hour, period }),
                             'hourlyDetailData', 'isLoadingHourly',
                         );
                     case 'payment-method':
                         if (!detail.method) return;
                         this.selectedPayment = detail.method;
                         this.paymentDetailData = null;
                         this.paymentDrawerOpen = true;
                         return this.loadDrawer(
                             '{{ route('dashboard.api.drilldown.payment-method') }}?' + new URLSearchParams({ method: detail.method, date: detail.date || '', metric: detail.metric || 'revenue', period }),
                             'paymentDetailData', 'isLoadingPayment',
                         );
                     case 'waterfall-step':
                         if (!detail.step) return;
                         this.selectedWaterfall = detail.step;
                         this.waterfallDetailData = null;
                         this.waterfallDrawerOpen = true;
                         return this.loadDrawer(
                             '{{ route('dashboard.api.drilldown.waterfall-step') }}?' + new URLSearchParams({ step: detail.step, period }),
                             'waterfallDetailData', 'isLoadingWaterfall',
                         );
                 }
             }
         }"
         @open-dashboard-drilldown.window="handleDrilldown($event.detail)"
         @keydown.escape.window="closeDrawers()">

        {{-- 3. SECTION A: 12-COL ASYMMETRIC KPI GRID --}}
        @include('dashboard.partials.executive.kpi-grid')
        @include('dashboard.partials.executive.gl-status-notice')

        {{-- 4. SECTION B: REVENUE ANALYTICS (REACTIVE ECHARTS MULTI-SERIES CHART) --}}
        <div id="executive-tren">@include('dashboard.partials.executive.revenue-analytics')</div>
        @include('dashboard.partials.executive.operational-alerts')

        {{-- 5. SECTION C1: VOLUME & PROFITABILITY (DUAL-AXIS COMBO & PAYMENT MIX) --}}
        @include('dashboard.partials.executive.volume-profitability')

        {{-- 6. SECTION C2: PROFITABILITY WATERFALL BRIDGE & DAY×HOUR DEMAND HEATMAP --}}
        <details class="rounded-lg border border-border bg-card p-3">
            <summary class="min-h-11 cursor-pointer text-sm font-semibold focus-visible:ring-2 focus-visible:ring-ring">Rincian profitabilitas dan jam ramai</summary>
            @include('dashboard.partials.executive.bridge-and-demand')
        </details>

        {{-- 7. SECTION C3: OUTLET COMPARISON & SALES MIX --}}
        <div id="executive-outlet">@include('dashboard.partials.executive.outlet-comparison')</div>

        {{-- 8. SECTION D: PRODUCT PERFORMANCE & UNIT ECONOMICS --}}
        <div id="executive-produk">@include('dashboard.partials.executive.product-economics')</div>

        {{-- 9. SECTION E: INVENTORY INTELLIGENCE --}}
        <div id="executive-inventori">@include('dashboard.partials.executive.inventory-intelligence')</div>

        {{-- 10. SECTION F: RECENT TRANSACTIONS TABLE --}}
        <div id="executive-transaksi">@include('dashboard.partials.executive.recent-transactions')</div>

        {{-- 12. SLIDE-OVER INSPECTOR DRAWERS --}}
        @include('dashboard.partials.executive.kpi-drilldown-drawer')
        @include('dashboard.partials.executive.product-recipe-bom-drawer')
        @include('dashboard.partials.executive.digital-receipt-drawer')
        @include('dashboard.partials.executive.date-detail-drawer')
        @include('dashboard.partials.executive.hourly-orders-drawer')
        @include('dashboard.partials.executive.payment-detail-drawer')
        @include('dashboard.partials.executive.waterfall-step-drawer')

    </div>
@endif
