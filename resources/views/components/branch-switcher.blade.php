@props(['fullWidth' => false, 'dark' => false, 'align' => 'left'])

@php
    $isDark = $dark || $fullWidth;
    $user = auth()->user();
    $roleName = $user?->role?->name;
    $isOwner = $roleName === 'Owner' || (bool) ($user?->role?->is_admin ?? false);
    $tenantContext = app(\App\Core\Context\TenantContext::class);
    $tenantId = $tenantContext->getTenantId();
    $cacheKey = 'req_branch_switcher_stores_'.$user?->id.'_'.$tenantId;
    $stores = request()->attributes->get($cacheKey);
    if ($stores === null) {
        $allowedStoreIds = $tenantContext->getAllowedStoreIds();
        if (empty($allowedStoreIds) && $user && $tenantId) {
            $allowedStoreIds = app(\App\Core\Context\StoreResolver::class)->allowedStoreIdsFor($user, $tenantId);
        }
        $stores = ! empty($allowedStoreIds)
            ? \App\Modules\Organization\Models\Store::whereIn('id', $allowedStoreIds)->orderBy('id')->get()
            : collect();
        request()->attributes->set($cacheKey, $stores);
    }

    $currentSession = session('active_store_id');
    $isDashboard = request()->routeIs('dashboard');
    $isAll = $isOwner && count($stores) > 1 && ($currentSession === 'all' || $currentSession === null);

    // Check shift status and switching authority (deduplicated per request across desktop/mobile nav renders)
    $shiftCacheKey = 'req_branch_switcher_shift_'.$user?->id.'_'.$tenantId;
    if (request()->attributes->has($shiftCacheKey)) {
        $activeShift = request()->attributes->get($shiftCacheKey);
    } else {
        $activeShift = $user ? $user->getActiveShift($tenantId) : null;
        request()->attributes->set($shiftCacheKey, $activeShift);
    }
    $contextStoreId = $tenantContext->getStoreId();
    $sessionStore = is_numeric($currentSession) ? $stores->firstWhere('id', (int) $currentSession) : null;
    $workStoreId = (int) ($activeShift?->store_id ?? $contextStoreId ?? $sessionStore?->id ?? $stores->first()?->id);
    $currentStore = $stores->firstWhere('id', $workStoreId);
    $activeLabel = $currentStore?->name ?? 'Cabang belum tersedia';
    if (!$isDashboard && $isAll && !$activeShift) {
        $activeLabel = 'All Branches (Consolidated)';
    }
    $canSwitch = $user && ($isOwner || $roleName === 'Manager' || $user->canSwitchStores()) && count($stores) > 1;
@endphp

@if($activeShift)
    {{-- Mode 1: Locked Station Pill (Active Shift in Progress) --}}
    <div class="{{ $isDark ? 'inline-flex items-center gap-2 px-3 py-1.5 text-xs font-medium text-shell-foreground bg-shell-accent/60 border border-shell-border rounded-lg shadow-xs cursor-default select-none' : 'inline-flex items-center gap-2 px-3 py-1.5 text-xs font-medium text-muted-foreground bg-secondary/80 border border-border rounded-lg shadow-xs cursor-default select-none' }} {{ $fullWidth ? 'w-full justify-between' : '' }}"
        title="Cabang kerja mengikuti shift yang masih terbuka.">
        <div class="flex items-center gap-2 min-w-0">
            <x-ui.icon name="lock" size="xs" class="text-muted-foreground shrink-0" />
            <span class="truncate text-left text-xs {{ $fullWidth ? 'max-w-[145px]' : 'max-w-[120px] sm:max-w-[180px] lg:max-w-[220px]' }}">{{ $activeLabel }}</span>
        </div>
        <span class="hidden xl:inline text-[11px] text-muted-foreground">Shift aktif</span>
    </div>
@elseif(! $canSwitch)
    {{-- Mode 2: Frontline Single-Store Station Badge (Read-Only Pill for Cashiers & Regular Staff) --}}
    <div class="{{ $isDark ? 'inline-flex items-center gap-2 px-3 py-1.5 text-xs font-medium text-shell-foreground bg-shell-accent/60 border border-shell-border rounded-lg shadow-xs cursor-default select-none' : 'inline-flex items-center gap-2 px-3 py-1.5 text-xs font-medium text-foreground bg-card border border-border rounded-lg shadow-xs cursor-default select-none' }} {{ $fullWidth ? 'w-full' : '' }}"
        title="{{ count($stores) === 1 ? 'Hanya satu cabang yang diizinkan' : 'Pemilihan cabang mengikuti izin pengguna' }}">
        <span class="shrink-0 w-2 h-2 rounded-full bg-success"></span>
        <span class="truncate text-left text-xs {{ $fullWidth ? 'max-w-[180px]' : 'max-w-[140px] sm:max-w-[200px] lg:max-w-[240px]' }} font-medium">{{ $activeLabel }}</span>
    </div>
@else
    {{-- Mode 3: Enterprise Interactive Switcher (Owner, Admin, Authorized Managers) --}}
    <div x-data="{ open: false, search: '' }" class="relative {{ $fullWidth ? 'w-full block' : 'inline-block' }} text-left" @click.outside="open = false"
         @keydown.escape="if (open) { open = false; $refs.trigger.focus(); $event.stopPropagation() }">
        {{-- Trigger Button (Ghost Control) --}}
        <button x-ref="trigger" type="button" @click="open = !open" :aria-expanded="open.toString()" aria-label="Select active branch"
            class="inline-flex items-center gap-1.5 px-2 py-1 text-xs font-medium text-foreground hover:bg-secondary rounded-md transition-colors cursor-pointer select-none focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring {{ $fullWidth ? 'w-full justify-between' : '' }}">
            <div class="flex items-center gap-1.5 min-w-0">
                <span class="truncate text-left text-xs {{ $fullWidth ? 'max-w-[145px]' : 'max-w-[120px] sm:max-w-[180px] lg:max-w-[220px]' }}">{{ $activeLabel }}</span>
            </div>
            <x-ui.icon name="expand_more" size="sm" class="text-muted-foreground transition-transform duration-150 shrink-0" ::class="open ? 'rotate-180' : ''" />
        </button>

        {{-- Dropdown Menu --}}
        <div x-show="open" x-cloak
            x-transition:enter="transition ease-out duration-150"
            x-transition:enter-start="opacity-0 scale-95 translate-y-1"
            x-transition:enter-end="opacity-100 scale-100 translate-y-0"
            x-transition:leave="transition ease-in duration-100"
            x-transition:leave-start="opacity-100 scale-100 translate-y-0"
            x-transition:leave-end="opacity-0 scale-95 translate-y-1"
            class="absolute {{ $align === 'right' ? 'right-0' : 'left-0' }} mt-2 w-64 max-w-[calc(100vw-4rem)] {{ $isDark ? 'bg-shell text-shell-foreground-active border-shell-border' : 'bg-card text-foreground border-border' }} rounded-lg shadow-md border p-1.5 z-50 overflow-hidden">
            
            <div class="px-2.5 py-1.5 text-[10px] font-semibold uppercase tracking-wider text-muted-foreground flex items-center justify-between border-b {{ $isDark ? 'border-shell-border' : 'border-border' }} mb-1">
                <span>Pilih cabang kerja</span>
                <span class="text-[9px] {{ $isDark ? 'bg-shell-accent text-muted-foreground border-shell-border' : 'bg-secondary text-muted-foreground border-border' }} font-medium px-1.5 py-0.5 rounded border">{{ count($stores) }} Branches</span>
            </div>

            @if(count($stores) > 4)
            <div class="px-2 pb-1.5">
                <input type="text" x-model="search" placeholder="Search branch..."
                    class="w-full px-2.5 py-1 text-xs rounded-md border {{ $isDark ? 'bg-shell-accent border-shell-border text-shell-foreground-active placeholder:text-muted-foreground' : 'bg-secondary border-border text-foreground placeholder:text-muted-foreground' }} focus:outline-none focus:ring-1 focus:ring-ring" />
            </div>
            @endif

            <div class="max-h-72 overflow-y-auto space-y-0.5 pr-1 custom-scrollbar">
                @if($isOwner && !$isDashboard)
                {{-- All Stores (Consolidation) Option for Owner --}}
                <form action="{{ route('store.switch') }}" method="POST"
                    x-show="!search || 'all branches consolidated'.includes(search.toLowerCase())"
                    @submit="if (window.apeironPosCartDirty && !confirm('You have an active order in the POS terminal. Switching branches will discard the active cart. Continue?')) { $event.preventDefault(); return false; } else if (window.apeironPosCartDirty) { window.apeironPosCartDirty = false; }">
                    @csrf
                    <input type="hidden" name="store_id" value="all">
                    <button type="submit"
                        class="w-full text-left px-2.5 py-2 rounded-lg text-xs flex items-center justify-between transition-all duration-150 cursor-pointer {{ $isAll ? ($isDark ? 'bg-shell-accent text-shell-foreground-active border border-shell-border' : 'bg-warning-muted border border-warning-border text-warning') : ($isDark ? 'text-shell-foreground hover:bg-shell-accent hover:text-shell-foreground-active' : 'text-muted-foreground hover:bg-secondary hover:text-foreground') }}">
                        <div class="flex items-center gap-2.5 truncate">
                            <x-ui.icon name="domain" size="md" class="{{ $isAll ? 'text-warning' : 'text-warning' }}" />
                            <div class="truncate">
                                <p class="font-bold {{ $isAll ? 'text-warning' : ($isDark ? 'text-shell-foreground-active' : 'text-foreground') }}">All Branches (Consolidated)</p>
                                <p class="text-[10px] {{ $isAll ? 'text-warning' : 'text-muted-foreground' }}">Aggregated total across all {{ count($stores) }} branches</p>
                            </div>
                        </div>
                        @if($isAll)
                            <x-ui.icon name="check_circle" size="sm" class="text-warning" />
                        @endif
                    </button>
                </form>
                <div class="border-t {{ $isDark ? 'border-shell-border' : 'border-border' }} my-1" x-show="!search"></div>
                @endif

                {{-- Specific Stores List --}}
                @foreach($stores as $st)
                    @php $isSelected = ($isDashboard || !$isAll) && $workStoreId === (int) $st->id; @endphp
                    <form action="{{ route('store.switch') }}" method="POST"
                        x-show="!search || @js(strtolower($st->name)).includes(search.toLowerCase())"
                        @if ($isDashboard)
                            @formdata="
                                const workspace = document.querySelector('[data-dashboard-view]');
                                if (workspace) {
                                    $event.formData.set('dashboard_view', workspace.dataset.dashboardView);
                                    $event.formData.set('dashboard_period', workspace.dataset.dashboardPeriod);
                                }
                            "
                        @endif
                        @submit="if (window.apeironPosCartDirty && !confirm('You have an active order in the POS terminal. Switching branches will discard the active cart. Continue?')) { $event.preventDefault(); return false; } else if (window.apeironPosCartDirty) { window.apeironPosCartDirty = false; }">
                        @csrf
                        <input type="hidden" name="store_id" value="{{ $st->id }}">
                        <button type="submit"
                            class="w-full text-left px-2.5 py-2 rounded-lg text-xs flex items-center justify-between transition-all duration-150 cursor-pointer {{ $isSelected ? 'bg-success-muted border border-success-border text-success font-semibold' : ($isDark ? 'text-shell-foreground hover:bg-shell-accent hover:text-shell-foreground-active' : 'text-muted-foreground hover:bg-secondary hover:text-foreground') }}">
                            <div class="flex items-center gap-2.5 truncate">
                                <x-ui.icon name="store" size="sm" class="{{ $isSelected ? 'text-success' : 'text-muted-foreground' }}" />
                                <div class="truncate">
                                    <p class="truncate {{ $isSelected ? 'text-success font-semibold' : ($isDark ? 'text-shell-foreground-active' : 'text-foreground') }}">{{ $st->name }}</p>
                                    <p class="text-[10px] text-muted-foreground truncate">{{ Str::limit($st->address, 34) }}</p>
                                </div>
                            </div>
                            @if($isSelected)
                                <x-ui.icon name="check_circle" size="sm" class="text-success" />
                            @endif
                        </button>
                    </form>
                @endforeach
            </div>
        </div>
    </div>
@endif
