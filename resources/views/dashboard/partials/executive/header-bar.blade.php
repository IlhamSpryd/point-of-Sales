@php
    $reportFilters = ['view' => 'executive'] + request()->only(['company_id', 'store_id', 'scope']);
    $branchFilters = ['view' => 'executive', 'period' => $dashboardPeriod] + request()->only('company_id');
@endphp

<div class="flex flex-wrap items-center justify-between gap-2">
    <div class="flex flex-wrap items-center gap-2">
        <nav class="flex rounded-lg border border-border bg-card p-0.5" aria-label="Periode penjualan">
            @foreach(['today' => 'Today', '7d' => '7D', '14d' => '14D', '30d' => '30D'] as $key => $label)
                <a href="{{ route('dashboard', $reportFilters + ['period' => $key]) }}" data-dashboard-link data-dashboard-label="{{ $label }}"
                   @if($dashboardPeriod === $key) aria-current="true" @endif
                   class="inline-flex min-h-11 items-center rounded-md px-2.5 text-sm focus-visible:ring-2 focus-visible:ring-ring {{ $dashboardPeriod === $key ? 'bg-secondary font-semibold text-foreground' : 'text-muted-foreground hover:text-foreground' }}">{{ $label }}</a>
            @endforeach
        </nav>
        @if($reportStores->count() > 1 || ($activeStoreId !== null && $canConsolidateDashboard))
            <div x-data="{ open: false }" @click.outside="open = false"
                 @keydown.escape="if (open) { open = false; $refs.scopeButton.focus(); $event.stopPropagation() }" class="relative">
                <button x-ref="scopeButton" type="button" @click="open = !open" :aria-expanded="open" aria-label="Pilih cakupan laporan"
                        class="inline-flex min-h-11 items-center gap-1 rounded-lg border border-border bg-card px-3 text-sm hover:bg-secondary focus-visible:ring-2 focus-visible:ring-ring">
                    Cakupan laporan <x-ui.icon name="expand_more" size="sm" />
                </button>
                <nav data-dashboard-branch-options x-show="open" x-cloak aria-label="Cakupan cabang laporan"
                     class="absolute left-0 z-30 mt-1 max-h-72 w-52 overflow-auto rounded-lg border border-border bg-card p-1 text-sm shadow-md">
                    @if($canConsolidateDashboard)
                        <a href="{{ route('dashboard', $branchFilters + ['scope' => 'all']) }}" @click="open = false"
                           data-dashboard-link data-dashboard-label="Semua cabang berizin"
                           @if($activeStoreId === null) aria-current="true" @endif
                           class="flex min-h-11 items-center rounded-md px-3 hover:bg-secondary focus-visible:ring-2 focus-visible:ring-ring">Semua cabang berizin</a>
                    @endif
                    @foreach($reportStores as $store)
                        <a href="{{ route('dashboard', $branchFilters + ['store_id' => $store->id]) }}" @click="open = false"
                           data-dashboard-link data-dashboard-label="{{ $store->name }}"
                           @if($activeStoreId === $store->id) aria-current="true" @endif
                           class="flex min-h-11 items-center rounded-md px-3 hover:bg-secondary focus-visible:ring-2 focus-visible:ring-ring">{{ $store->name }}</a>
                    @endforeach
                </nav>
            </div>
        @endif
    </div>
    @if(auth()->user()?->role?->name === 'Owner' || (bool) (auth()->user()?->role?->is_admin ?? false) || auth()->user()?->hasPermission('*') || auth()->user()?->hasPermission('stores.manage'))
        <button type="button" @click="openStoreTargetModal()"
                class="inline-flex min-h-11 items-center gap-2 rounded-lg bg-primary px-3 text-sm font-semibold text-primary-foreground focus-visible:ring-2 focus-visible:ring-ring">
            <x-ui.icon name="edit_calendar" size="sm" />
            Atur target
        </button>
    @endif
</div>
<div class="flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground">
    <nav aria-label="Bagian Executive" class="flex flex-wrap gap-x-4 gap-y-2">
        <a href="#executive-tren" class="underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring">Tren</a>
        <a href="#executive-outlet" class="underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring">Cabang</a>
        <a href="#executive-produk" class="underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring">Produk</a>
        <a href="#executive-inventori" class="underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring">Inventori</a>
        <a href="#executive-transaksi" class="underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring">Transaksi</a>
    </nav>
    @if (!empty($executiveData['generated_at']))
        <time class="tabular-nums" datetime="{{ $executiveData['generated_at'] }}">Snapshot penjualan {{ \Carbon\Carbon::parse($executiveData['generated_at'])->format('d M H:i') }} WIB</time>
    @endif
</div>
