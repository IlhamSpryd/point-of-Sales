<!-- Top Workspace Context Header (Integrated in Catalog Column) -->
<header class="flex flex-wrap items-center justify-between gap-3 pb-2.5 mb-2.5 shrink-0 border-b border-border/70">
    <div class="flex items-center gap-2.5 min-w-0">
        <h1 class="text-[18px] font-semibold tracking-[-0.02em] leading-tight text-foreground whitespace-nowrap">POS Terminal</h1>
        @if ($this->activeShift && $this->activeShift->status === 'open')
            <a href="{{ route('shifts.index') }}" title="Manage Cashier Shift"
                class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded bg-muted text-foreground text-xs font-medium border border-border hover:bg-secondary transition-colors whitespace-nowrap">
                <span class="w-1.5 h-1.5 rounded-full bg-positive"></span>
                <span class="font-sans tabular-nums">Shift #{{ $this->activeShift->id }}</span>
            </a>
        @endif
        <div class="hidden xl:flex items-center gap-1 px-2.5 py-1 bg-card border border-border rounded-lg text-muted-foreground whitespace-nowrap">
            <span class="material-symbols-rounded text-[14px]">receipt_long</span>
            <span class="text-xs font-sans tabular-nums text-foreground font-medium">
                {{ $pendingOrderCode ? '#' . $pendingOrderCode : ($this->activeShift ? '#SHIFT-' . str_pad((string)$this->activeShift->id, 3, '0', STR_PAD_LEFT) : '#POS-ONLINE') }}
            </span>
        </div>

        <!-- Offline Connectivity, Pending & Failed/Quarantined Queue Badge (P0-03 / F-02) -->
        <div
            x-data="{
                online: navigator.onLine,
                pendingCount: window.ApeironOfflinePos?.getCachedPendingCount?.() ?? 0,
                failedCount: window.ApeironOfflinePos?.getCachedFailedCount?.() ?? 0,
                failedOrders: [],
                showFailedPanel: false,
                syncing: false,
                async refreshFailedList() {
                    if (!window.ApeironOfflinePos?.getFailedOrders) return;
                    this.failedOrders = await window.ApeironOfflinePos.getFailedOrders().catch(() => []);
                    this.failedCount = this.failedOrders.length;
                },
                syncNow() {
                    if (!this.online || this.syncing || !window.ApeironOfflinePos) return;
                    this.syncing = true;
                    window.ApeironOfflinePos.syncPendingOrders()
                        .catch(() => {})
                        .finally(() => {
                            this.syncing = false;
                            this.refreshFailedList();
                        });
                },
                async retryFailed(uuid = null) {
                    if (!this.online || this.syncing || !window.ApeironOfflinePos?.retryFailedOrders) return;
                    this.syncing = true;
                    try {
                        await window.ApeironOfflinePos.retryFailedOrders(uuid);
                    } catch (_) {
                    } finally {
                        this.syncing = false;
                        await this.refreshFailedList();
                        if (this.failedCount === 0) this.showFailedPanel = false;
                    }
                },
                async discardFailed(uuid) {
                    if (!window.ApeironOfflinePos?.removeOrder) return;
                    await window.ApeironOfflinePos.removeOrder(uuid);
                    await this.refreshFailedList();
                    if (this.failedCount === 0) this.showFailedPanel = false;
                }
            }"
            x-init="
                pendingCount = window.ApeironOfflinePos?.getCachedPendingCount?.() ?? 0;
                failedCount = window.ApeironOfflinePos?.getCachedFailedCount?.() ?? 0;
                window.ApeironOfflinePos?.notifyQueueChanged?.();
                refreshFailedList();
            "
            @pos-connectivity-changed.window="online = Boolean($event.detail?.online)"
            @online.window="online = true"
            @offline.window="online = false"
            @offline-queue-updated.window="
                pendingCount = Number($event.detail?.pendingCount ?? $event.detail?.count ?? 0);
                failedCount = Number($event.detail?.failedCount ?? 0);
                if (showFailedPanel || failedCount > 0) { refreshFailedList(); }
            "
            class="relative flex items-center gap-1.5"
        >
            <span
                x-show="!online"
                x-cloak
                data-testid="offline-status-badge"
                class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg border border-warning-border bg-warning-muted text-warning-foreground text-xs font-semibold whitespace-nowrap"
            >
                <span class="w-1.5 h-1.5 rounded-full bg-warning" aria-hidden="true"></span>
                <span>Offline Mode</span>
            </span>

            <button
                type="button"
                x-show="pendingCount > 0"
                x-cloak
                data-testid="offline-queue-badge"
                @click="syncNow()"
                :disabled="!online || syncing"
                title="Offline cash orders waiting to sync"
                class="inline-flex items-center gap-1.5 px-2.5 min-h-[36px] rounded-lg border border-border bg-card text-foreground hover:bg-muted text-xs font-semibold tabular-nums whitespace-nowrap transition-colors disabled:opacity-60 cursor-pointer"
            >
                <span class="material-symbols-rounded text-[14px]" aria-hidden="true">cloud_upload</span>
                <span>Pending Sync:</span>
                <span data-testid="offline-queue-count" x-text="pendingCount"></span>
            </button>

            <button
                type="button"
                x-show="failedCount > 0"
                x-cloak
                data-testid="offline-failed-badge"
                @click="showFailedPanel = !showFailedPanel; if (showFailedPanel) refreshFailedList()"
                :aria-expanded="showFailedPanel.toString()"
                title="Quarantined offline orders rejected by server"
                class="inline-flex items-center gap-1.5 px-2.5 min-h-[36px] rounded-lg border border-destructive-border bg-destructive-muted text-destructive hover:bg-destructive-muted/80 text-xs font-semibold tabular-nums whitespace-nowrap transition-colors cursor-pointer"
            >
                <span class="material-symbols-rounded text-[14px]" aria-hidden="true">error</span>
                <span>Failed Sync:</span>
                <span data-testid="offline-failed-count" x-text="failedCount"></span>
            </button>

            <div
                x-show="showFailedPanel && failedCount > 0"
                x-cloak
                @click.outside="showFailedPanel = false"
                @keydown.escape.window="showFailedPanel = false"
                role="region"
                aria-label="Quarantined offline orders"
                data-testid="offline-failed-panel"
                class="absolute left-0 top-full mt-2 w-80 sm:w-96 z-40 rounded-xl border border-border-strong bg-popover text-popover-foreground shadow-popover p-3 space-y-2.5"
            >
                <div class="flex items-center justify-between gap-2 border-b border-border pb-2">
                    <div>
                        <p class="text-xs font-bold text-foreground">Quarantined Offline Orders</p>
                        <p class="text-[11px] text-muted-foreground">Rejected items isolated so valid orders still sync.</p>
                    </div>
                    <button
                        type="button"
                        @click="retryFailed()"
                        :disabled="!online || syncing"
                        class="px-2.5 py-1 rounded-md bg-primary text-primary-foreground text-[11px] font-semibold disabled:opacity-50 cursor-pointer shrink-0"
                    >
                        Retry All
                    </button>
                </div>

                <div class="max-h-56 overflow-y-auto space-y-2 custom-scrollbar">
                    <template x-for="item in failedOrders" :key="item.offline_client_uuid">
                        <div class="rounded-lg border border-border bg-card p-2.5 space-y-1.5 text-xs">
                            <div class="flex items-center justify-between gap-2">
                                <span class="font-semibold text-foreground tabular-nums truncate" x-text="item.offline_client_uuid"></span>
                                <span class="text-[11px] text-muted-foreground tabular-nums shrink-0" x-text="'Retries: ' + (item.retry_count || 1)"></span>
                            </div>
                            <p class="text-[11px] text-destructive break-words" x-text="item.last_error || 'Server rejected payload'"></p>
                            <div class="flex items-center justify-end gap-1.5 pt-1">
                                <button
                                    type="button"
                                    @click="retryFailed(item.offline_client_uuid)"
                                    :disabled="!online || syncing"
                                    class="px-2 py-1 rounded bg-secondary text-foreground hover:bg-muted text-[11px] font-medium disabled:opacity-50 cursor-pointer"
                                >
                                    Retry
                                </button>
                                <button
                                    type="button"
                                    @click="discardFailed(item.offline_client_uuid)"
                                    class="px-2 py-1 rounded border border-destructive-border text-destructive hover:bg-destructive-muted text-[11px] font-medium cursor-pointer"
                                >
                                    Discard
                                </button>
                            </div>
                        </div>
                    </template>
                </div>
            </div>
        </div>
    </div>

    <div class="flex items-center gap-2 shrink-0">
        <!-- Segmented Channel / Order Type Toggle -->
        @if ($this->supportsFnb())
            <div class="inline-flex p-0.5 bg-muted rounded-lg border border-border min-h-[44px] h-11 items-center">
                <button type="button" wire:click="setOrderType('dine_in')"
                    class="min-h-[40px] px-3 py-1.5 rounded-md {{ $orderType === 'dine_in' ? 'bg-foreground text-background font-semibold shadow-xs' : 'text-muted-foreground hover:text-foreground' }} text-xs font-medium transition-all cursor-pointer">
                    Dine-In
                </button>
                <button type="button" wire:click="setOrderType('takeaway')"
                    class="min-h-[40px] px-3 py-1.5 rounded-md {{ $orderType === 'takeaway' ? 'bg-foreground text-background font-semibold shadow-xs' : 'text-muted-foreground hover:text-foreground' }} text-xs font-medium transition-all cursor-pointer">
                    Takeaway
                </button>
                <button type="button" wire:click="setOrderType('grabfood')"
                    class="min-h-[40px] px-3 py-1.5 rounded-md {{ $orderType === 'grabfood' ? 'bg-foreground text-background font-semibold shadow-xs' : 'text-muted-foreground hover:text-foreground' }} text-xs font-medium transition-all cursor-pointer">
                    GrabFood
                </button>
                <button type="button" wire:click="setOrderType('gofood')"
                    class="min-h-[40px] px-3 py-1.5 rounded-md {{ $orderType === 'gofood' ? 'bg-foreground text-background font-semibold shadow-xs' : 'text-muted-foreground hover:text-foreground' }} text-xs font-medium transition-all cursor-pointer">
                    GoFood
                </button>
            </div>
        @else
            <div class="inline-flex p-0.5 bg-muted rounded-lg border border-border min-h-[44px] h-11 items-center">
                <button type="button" wire:click="setOrderType('counter_retail')"
                    class="min-h-[40px] px-3 py-1.5 rounded-md {{ ($orderType === 'counter_retail' || $orderType === 'dine_in') ? 'bg-foreground text-background font-semibold shadow-xs' : 'text-muted-foreground hover:text-foreground' }} text-xs font-medium transition-all cursor-pointer">
                    Counter POS
                </button>
                <button type="button" wire:click="setOrderType('takeaway')"
                    class="min-h-[40px] px-3 py-1.5 rounded-md {{ $orderType === 'takeaway' ? 'bg-foreground text-background font-semibold shadow-xs' : 'text-muted-foreground hover:text-foreground' }} text-xs font-medium transition-all cursor-pointer">
                    Delivery / Pickup
                </button>
            </div>
        @endif

        @if ($orderType === 'dine_in' && $this->supportsFnb() && $this->isTablesEnabled)
            <div class="relative">
                <select wire:model.live="tableId"
                    class="h-9 pl-8 pr-7 bg-card border border-border hover:bg-muted transition-colors text-foreground text-xs font-medium rounded-lg shadow-2xs appearance-none cursor-pointer focus:outline-none focus:border-foreground focus:ring-1 focus:ring-ring">
                    <option value="">-- Select Table --</option>
                    @foreach ($this->activeTables as $table)
                        @php
                            $isAvailable = in_array($table->operational_status, ['available', 'reserved']);
                            $statusLabel = match($table->operational_status) {
                                'occupied'   => ' (Occupied)',
                                'cleaning'   => ' (Cleaning)',
                                'reserved'   => ' (Reserved)',
                                'available'  => '',
                                default      => ' (' . ucfirst($table->operational_status) . ')',
                            };
                        @endphp
                        <option value="{{ $table->id }}" @disabled(! $isAvailable)>
                            Table {{ $table->table_name }}{{ $statusLabel }}
                        </option>
                    @endforeach
                </select>
                <span class="material-symbols-rounded absolute left-2 top-1/2 -translate-y-1/2 text-[16px] text-muted-foreground pointer-events-none">table_restaurant</span>
                <span class="material-symbols-rounded absolute right-1.5 top-1/2 -translate-y-1/2 text-[16px] text-muted-foreground pointer-events-none">expand_more</span>
            </div>
        @endif

        <!-- Parked Orders & List Button -->
        <button type="button" wire:click="$set('isParkedListOpen', true)"
            class="flex items-center gap-1.5 px-3 h-9 rounded-lg bg-card border border-border hover:bg-muted transition-colors text-foreground text-xs font-medium shadow-2xs cursor-pointer"
            title="Parked Orders List (F9)">
            <span class="material-symbols-rounded text-[16px] text-muted-foreground">pause_circle</span>
            <span class="hidden sm:inline">Parked</span>
            <span class="px-1.5 py-0.5 rounded bg-foreground text-background text-xs font-bold font-sans tabular-nums">{{ $this->parkedCarts->count() }}</span>
        </button>
    </div>
</header>
