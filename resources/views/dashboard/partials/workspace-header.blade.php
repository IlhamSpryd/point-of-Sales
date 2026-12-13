@php
    $executive = $activeArchetype === 'executive';
    $salesFilters = request()->only(['period', 'store_id', 'company_id', 'scope']);
    $title = $dashboardViews[$activeArchetype];
    $basis = match ($activeArchetype) {
        'executive' => ($executiveData['date_range_label'] ?? null).' · Penjualan menurut tanggal bisnis',
        'branch_ops' => isset($managerData['business_date'])
            ? 'Hari bisnis '.$managerData['business_date'].' · '.$managerData['business_timezone']
            : 'Tanggal bisnis cabang belum tersedia',
        'cashier_workspace' => $dashboardShiftOpen ? 'Cabang tetap selama shift aktif' : 'Data mengikuti shift kasir yang aktif',
        'finance' => 'Jurnal cabang untuk perusahaan aktif · Semua tanggal posting',
        'inventory' => 'Saldo inventori saat ini',
    };
@endphp

<header class="space-y-3 border-b border-border pb-4">
    <div class="flex flex-wrap items-start justify-between gap-x-5 gap-y-3">
        <div class="min-w-0 space-y-1">
            <h1 tabindex="-1" data-dashboard-heading class="text-2xl font-semibold tracking-tight text-foreground">{{ $title }}</h1>
            <p class="text-sm text-foreground">
                <span class="text-muted-foreground">{{ $executive ? 'Cakupan laporan:' : 'Cabang:' }}</span>
                <strong class="font-semibold">{{ $activeStoreName }}</strong>
            </p>
            <p class="text-xs text-muted-foreground">{{ $basis }}</p>
        </div>
        @if ($canSwitchArchetype)
            <div x-data="{ open: false }" @click.outside="open = false"
                 @keydown.escape="if (open) { open = false; $refs.trigger.focus(); $event.stopPropagation() }" class="relative">
                <button x-ref="trigger" type="button" aria-label="Pilih tampilan dashboard" :aria-expanded="open"
                        @click="open = !open"
                        class="inline-flex min-h-11 items-center gap-2 rounded-lg border border-border bg-card px-3 text-sm font-medium hover:bg-secondary focus-visible:ring-2 focus-visible:ring-ring">
                    Tampilan: {{ $title }}
                    <x-ui.icon name="expand_more" size="sm" />
                </button>
                <nav data-dashboard-view-options x-show="open" x-cloak aria-label="Tampilan dashboard"
                     class="absolute right-0 z-40 mt-1 min-w-44 rounded-lg border border-border bg-card p-1 text-sm shadow-md">
                    @foreach ($dashboardViews as $key => $label)
                        <a @if ($activeArchetype === $key) aria-current="page" @endif
                           href="{{ route('dashboard', ['view' => $key] + $salesFilters) }}"
                           @click="open = false" data-dashboard-link data-dashboard-label="{{ $label }}"
                           class="flex min-h-11 items-center rounded-md px-3 hover:bg-secondary focus-visible:ring-2 focus-visible:ring-ring {{ $activeArchetype === $key ? 'bg-secondary font-semibold' : '' }}">{{ $label }}</a>
                    @endforeach
                </nav>
            </div>
        @endif
    </div>

    @if ($executive)
        @include('dashboard.partials.executive.header-bar')
    @endif
</header>
