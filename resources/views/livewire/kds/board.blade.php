<div
    wire:poll.30s.visible="$refresh"
    data-echo-required="true"
    x-data="{
        echoChannelName: null,
        pusherConnection: null,
        stateChangeHandler: null,
        emitConnectionState(rawState) {
            let normalized = 'offline';
            if (!navigator.onLine) {
                normalized = 'offline';
            } else if (!rawState) {
                normalized = 'polling';
            } else if (rawState === 'connected') {
                normalized = 'connected';
            } else if (rawState === 'connecting' || rawState === 'initialized') {
                normalized = 'reconnecting';
            }
            window.dispatchEvent(new CustomEvent('kds-echo-status', { detail: { state: normalized } }));
        },
        async init() {
            const tenantId = {{ (int) ($tenantId ?? 0) }};
            if (tenantId <= 0) {
                this.emitConnectionState(null);
                return;
            }
            const echo = window.Echo || (typeof window.loadEcho === 'function' ? await window.loadEcho() : null);
            if (!echo) {
                this.emitConnectionState(null);
                return;
            }

            const conn = echo.connector?.pusher?.connection || null;
            if (conn) {
                this.pusherConnection = conn;
                this.emitConnectionState(conn.state);
                this.stateChangeHandler = ({ current }) => this.emitConnectionState(current);
                if (typeof conn.bind === 'function') {
                    conn.bind('state_change', this.stateChangeHandler);
                }
            } else {
                this.emitConnectionState('connected');
            }

            const channelName = {{ (int) ($storeId ?? 0) }} > 0
                ? 'kds.tenant.{{ (int) ($tenantId ?? 0) }}.store.{{ (int) ($storeId ?? 0) }}'
                : 'kds.tenant.{{ (int) ($tenantId ?? 0) }}';
            this.echoChannelName = channelName;
            echo.private(channelName)
                .listen('.kds.item.updated', () => {
                    $wire.$refresh();
                })
                .listen('.kds.order.created', () => {
                    $wire.$refresh();
                });
        },
        destroy() {
            if (this.pusherConnection && this.stateChangeHandler && typeof this.pusherConnection.unbind === 'function') {
                this.pusherConnection.unbind('state_change', this.stateChangeHandler);
            }
            this.pusherConnection = null;
            this.stateChangeHandler = null;
            if (this.echoChannelName && window.Echo) {
                window.Echo.leave(this.echoChannelName);
                this.echoChannelName = null;
            }
        }
    }"
    class="space-y-6"
    data-gsap="page-enter"
>

    @error('kds')
        <x-ui.alert variant="destructive" class="mb-4">
            <div class="flex items-center justify-between w-full">
                <span>{{ $message }}</span>
                <button wire:click="dismissError" type="button" aria-label="Dismiss error alert" class="ml-4 rounded-lg p-1 hover:bg-destructive-muted">
                    <span class="material-symbols-rounded text-[16px]">close</span>
                </button>
            </div>
        </x-ui.alert>
    @enderror

    {{-- Station Filter Bar (FINDING-P2-05) --}}
    <div class="flex flex-wrap items-center justify-between gap-3 card-surface bg-card border border-border rounded-2xl px-3 sm:px-5 py-3 shadow-xs">
        <div class="flex flex-wrap items-center gap-2">
            <span class="material-symbols-rounded text-muted-foreground text-lg">tune</span>
            <span class="text-xs font-bold uppercase tracking-wider text-muted-foreground">Stasiun:</span>
        </div>
        <div class="flex items-center gap-2">
            <button
                type="button"
                wire:click="setStationFilter('all')"
                class="min-h-[44px] min-w-[44px] px-3.5 py-1.5 rounded-xl text-xs font-semibold transition-all cursor-pointer {{ $stationFilter === 'all' ? 'bg-primary text-primary-foreground shadow-xs' : 'bg-muted text-muted-foreground hover:text-foreground' }}">
                Semua Stasiun
            </button>
            <button
                type="button"
                wire:click="setStationFilter('kitchen')"
                class="min-h-[44px] min-w-[44px] px-3.5 py-1.5 rounded-xl text-xs font-semibold transition-all cursor-pointer {{ $stationFilter === 'kitchen' ? 'bg-warning text-on-warning shadow-xs' : 'bg-muted text-muted-foreground hover:text-foreground' }}">
                Kitchen (Food)
            </button>
            <button
                type="button"
                wire:click="setStationFilter('bar')"
                class="min-h-[44px] min-w-[44px] px-3.5 py-1.5 rounded-xl text-xs font-semibold transition-all cursor-pointer {{ $stationFilter === 'bar' ? 'bg-primary text-primary-foreground shadow-xs' : 'bg-muted text-muted-foreground hover:text-foreground' }}">
                Bar (Drinks)
            </button>
            <button
                type="button"
                wire:click="setStationFilter('dessert')"
                class="min-h-[44px] min-w-[44px] px-3.5 py-1.5 rounded-xl text-xs font-semibold transition-all cursor-pointer {{ $stationFilter === 'dessert' ? 'bg-primary text-primary-foreground shadow-xs' : 'bg-muted text-muted-foreground hover:text-foreground' }}">
                Dessert & Pastry
            </button>
        </div>
    </div>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3 3xl:gap-8 4xl:grid-cols-4">

        {{-- COLUMN 1: QUEUED --}}
        <section aria-labelledby="kds-pending" class="bg-card border border-border rounded-2xl flex flex-col overflow-hidden shadow-xs">
            <header class="flex items-center justify-between border-b border-border bg-secondary/70 px-5 py-3.5">
                <h3 id="kds-pending" class="flex items-center gap-2 font-bold text-sm text-foreground">
                    <span class="size-2.5 rounded-full bg-primary"></span> Queued
                </h3>
                <span class="rounded-lg bg-primary px-2.5 py-0.5 text-xs font-black text-primary-foreground tabular-nums">{{ $this->pendingItems->count() }}</span>
            </header>
            <div class="custom-scrollbar max-h-[70vh] flex-1 space-y-3 overflow-y-auto p-4">
                @forelse ($this->pendingItems as $item)
                    @include('livewire.kds.partials.ticket', ['item' => $item, 'variant' => 'pending'])
                @empty
                    <div class="flex flex-col items-center py-16 text-center text-muted-foreground">
                        <div class="mb-3 flex h-14 w-14 items-center justify-center rounded-2xl bg-secondary border border-border shadow-xs">
                            <span class="material-symbols-rounded text-[28px] text-muted-foreground">pending_actions</span>
                        </div>
                        <p class="text-xs font-semibold">No orders queued.</p>
                    </div>
                @endforelse
            </div>
        </section>

        {{-- COLUMN 2: IN PREPARATION --}}
        <section aria-labelledby="kds-brewing" class="bg-card border border-border rounded-2xl flex flex-col overflow-hidden shadow-xs">
            <header class="flex items-center justify-between border-b border-border bg-secondary/70 px-5 py-3.5">
                <h3 id="kds-brewing" class="flex items-center gap-2 font-bold text-sm text-warning">
                    <span class="size-2.5 animate-pulse rounded-full bg-warning"></span> Preparing
                </h3>
                <span class="rounded-lg bg-warning px-2.5 py-0.5 text-xs font-black text-on-warning tabular-nums">{{ $this->brewingItems->count() }}</span>
            </header>
            <div class="custom-scrollbar max-h-[70vh] flex-1 space-y-3 overflow-y-auto p-4">
                @forelse ($this->brewingItems as $item)
                    @include('livewire.kds.partials.ticket', ['item' => $item, 'variant' => 'brewing'])
                @empty
                    <div class="flex flex-col items-center py-16 text-center text-muted-foreground">
                        <div class="mb-3 flex h-14 w-14 items-center justify-center rounded-2xl bg-secondary border border-border shadow-xs">
                            <span class="material-symbols-rounded text-[28px] text-warning">coffee_maker</span>
                        </div>
                        <p class="text-xs font-semibold">No items currently in preparation.</p>
                    </div>
                @endforelse
            </div>
        </section>

        {{-- COLUMN 3: READY TO SERVE --}}
        <section aria-labelledby="kds-ready" class="bg-card border border-border rounded-2xl flex flex-col overflow-hidden shadow-xs">
            <header class="flex items-center justify-between border-b border-border bg-secondary/70 px-5 py-3.5">
                <h3 id="kds-ready" class="flex items-center gap-2 font-bold text-sm text-positive">
                    <span class="size-2.5 rounded-full bg-positive"></span> Ready to Serve
                </h3>
                <span class="rounded-lg bg-positive px-2.5 py-0.5 text-xs font-black text-on-positive tabular-nums">{{ $this->readyItems->count() }}</span>
            </header>
            <div class="custom-scrollbar max-h-[70vh] flex-1 space-y-3 overflow-y-auto p-4">
                @forelse ($this->readyItems as $item)
                    @include('livewire.kds.partials.ticket', ['item' => $item, 'variant' => 'ready'])
                @empty
                    <div class="flex flex-col items-center py-16 text-center text-muted-foreground">
                        <div class="mb-3 flex h-14 w-14 items-center justify-center rounded-2xl bg-secondary border border-border shadow-xs">
                            <span class="material-symbols-rounded text-[28px] text-positive">check_circle</span>
                        </div>
                        <p class="text-xs font-semibold">No items ready yet today.</p>
                    </div>
                @endforelse
            </div>
        </section>
    </div>
</div>

@assets
<script src="{{ asset('vendor/qz-tray.js') }}"></script>
<x-qz-print />
@endassets
