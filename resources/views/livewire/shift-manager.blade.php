<div x-data="{
    openCloseModal: false,
    expectedCash: {{ (int) ($expectedCash ?? 0) }},
    countedCash: 0,
    syncCashDisplays() {
        const counted = parseInt(this.countedCash) || 0;
        const countedEl = document.getElementById('close-shift-counted-cash');
        if (countedEl) countedEl.textContent = 'Rp ' + counted.toLocaleString('id-ID');
        const delta = counted - this.expectedCash;
        const deltaEl = document.getElementById('close-shift-cash-discrepancy');
        if (deltaEl) {
            deltaEl.textContent = (delta >= 0 ? '+Rp ' : '-Rp ') + Math.abs(delta).toLocaleString('id-ID');
            deltaEl.classList.toggle('text-success', delta === 0);
            deltaEl.classList.toggle('text-destructive', delta !== 0);
        }
    }
}"
    @shift-closed.window="openCloseModal = false; countedCash = 0;"
    data-gsap="page-enter">
    @if(!$activeShift)
        {{-- Form Open Shift --}}
        <div class="bg-card rounded-3xl p-8 border border-border shadow-sm max-w-lg mx-auto text-center" data-gsap="kpi-card">
            <h3 class="text-xl font-bold text-foreground mb-2">Open Cashier Shift</h3>
            <p class="text-sm text-muted-foreground mb-8">Select an active terminal, count physical opening cash in the drawer, and verify your PIN.</p>

            @if ($errors->any())
                <div class="p-3.5 mb-5 rounded-xl bg-destructive-muted border border-destructive text-destructive text-xs flex items-center gap-2 text-left" role="alert">
                    <span class="material-symbols-rounded text-[18px] shrink-0">error</span>
                    <span>{{ $errors->first('selectedDeviceId') ?: ($errors->first('deviceId') ?: $errors->first()) }}</span>
                </div>
            @endif

            <form wire:submit.prevent="openShift" class="text-left space-y-5">
                {{-- Terminal / Device Selection --}}
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-muted-foreground mb-2">Cashier Terminal / Device</label>
                    <div class="relative">
                        <select wire:model="selectedDeviceId" class="w-full px-4 py-3 bg-secondary border border-border rounded-xl focus:ring-1 focus:ring-ring focus:border-primary transition-all text-xs font-bold text-foreground outline-none">
                            <option value="">-- Select Terminal Device --</option>
                            @foreach($devices as $device)
                                @php
                                    $isOccupied = in_array((int) $device->id, $occupiedDeviceIds ?? [], true);
                                @endphp
                                <option value="{{ $device->id }}">
                                    {{ $device->device_name }} ({{ $device->device_code }}) {{ $isOccupied ? '— [Sedang Aktif / Digunakan]' : '— [Tersedia]' }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    @error('selectedDeviceId') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                    @error('deviceId') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                </div>

                {{-- Opening Balance --}}
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-muted-foreground mb-2">Opening Drawer Cash</label>
                    <div class="relative">
                        <span class="absolute inset-y-0 left-0 flex items-center pl-4 font-bold text-muted-foreground">Rp</span>
                        <input type="number" wire:model="opening_balance" required min="0" class="w-full pl-12 pr-4 py-3 bg-secondary border border-border rounded-xl focus:ring-1 focus:ring-ring focus:border-primary transition-all font-sans font-bold text-base outline-none" placeholder="0">
                    </div>
                    @error('opening_balance') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                </div>

                {{-- Cashier PIN --}}
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-muted-foreground mb-2">Cashier PIN (6 Digits)</label>
                    <div class="relative">
                        <input type="password" wire:model="cashierPin" maxlength="6" class="w-full px-4 py-3 bg-secondary border border-border rounded-xl focus:ring-1 focus:ring-ring focus:border-primary transition-all font-sans font-bold text-base tracking-widest text-center outline-none" placeholder="••••••">
                    </div>
                    @error('cashierPin') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                </div>

                <button type="submit" wire:loading.attr="disabled" wire:target="openShift"
                    x-on:click="window.erpMotion?.pulseHighlight($el)"
                    class="w-full disabled:opacity-60 disabled:cursor-wait bg-foreground hover:opacity-90 text-background font-bold py-3.5 rounded-xl shadow-md active:scale-[0.98] transition-all flex justify-center items-center gap-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                    <span wire:loading wire:target="openShift" class="h-4 w-4 animate-spin rounded-full border-2 border-current/30 border-t-current"></span>
                    <span>Start Shift Session</span>
                </button>
            </form>
        </div>
    @else
        {{-- Active Shift Dashboard --}}
        <div class="space-y-6">

            {{-- Operational Context Header --}}
            <div class="bg-card rounded-3xl p-6 border border-border shadow-sm flex flex-col md:flex-row items-start md:items-center justify-between gap-4">
                <div class="flex items-center gap-4">
                    <div class="w-12 h-12 rounded-2xl bg-positive-muted border border-positive flex items-center justify-center text-positive">
                        <span class="material-symbols-rounded text-[28px]">point_of_sale</span>
                    </div>
                    <div>
                        <div class="flex items-center gap-2.5">
                            <h3 class="text-lg font-bold text-foreground">Shift #{{ $activeShift->id }}</h3>
                            @if($activeShift->status === 'handover_pending')
                                <span class="inline-flex items-center gap-1.5 text-xs text-foreground font-medium">
                                    <span class="w-1.5 h-1.5 rounded-full bg-warning"></span>
                                    Handover Pending
                                </span>
                            @else
                                <span class="inline-flex items-center gap-1.5 text-xs text-foreground font-medium">
                                    <span class="w-1.5 h-1.5 rounded-full bg-success animate-pulse"></span>
                                    Active
                                </span>
                            @endif
                        </div>
                        <p class="text-xs text-muted-foreground mt-1">
                            Opened by <span class="font-bold text-foreground">{{ $activeShift->user->name ?? 'Cashier' }}</span> 
                            at <span class="font-medium text-foreground">{{ $activeShift->opened_at->format('d M Y, H:i') }}</span>
                            @if($activeShift->device)
                                &bull; Terminal: <span class="font-bold text-foreground">{{ $activeShift->device->device_name }} ({{ $activeShift->device->device_code }})</span>
                            @endif
                        </p>
                    </div>
                </div>

                {{-- Action Buttons --}}
                <div class="flex flex-wrap items-center gap-2 w-full md:w-auto">
                    <button type="button" wire:click="$set('isMovementModalOpen', true)"
                        x-on:click="window.erpMotion?.pulseHighlight($el)"
                        class="px-3.5 py-2 rounded-xl border border-border bg-card text-xs font-bold text-foreground hover:bg-secondary active:scale-95 transition-all shadow-sm flex items-center gap-1.5">
                        <span class="material-symbols-rounded text-[20px]">account_balance_wallet</span> Cash In / Out
                    </button>
                    <button type="button" wire:click="$set('isHandoverModalOpen', true)"
                        x-on:click="window.erpMotion?.pulseHighlight($el)"
                        class="px-3.5 py-2 rounded-xl border border-border bg-card text-xs font-bold text-foreground hover:bg-secondary active:scale-95 transition-all shadow-sm flex items-center gap-1.5">
                        <span class="material-symbols-rounded text-[20px]">swap_horiz</span> Handover
                    </button>
                    <button type="button" x-on:click="expectedCash = {{ (int) ($expectedCash ?? 0) }}; openCloseModal = true; syncCashDisplays(); window.erpMotion?.pulseHighlight($el)"
                        class="px-4 py-2 rounded-xl bg-foreground text-background text-xs font-bold hover:opacity-90 active:scale-95 transition-all shadow-sm flex items-center gap-1.5">
                        <span class="material-symbols-rounded text-[20px]">lock</span> Close Shift
                    </button>
                    @if(auth()->user()?->role?->is_admin || in_array(auth()->user()?->role?->name, ['Owner', 'Manager', 'Supervisor'], true))
                        <button type="button" wire:click="$set('isForceCloseModalOpen', true)"
                            x-on:click="window.erpMotion?.pulseHighlight($el)"
                            class="px-3 py-2 rounded-xl border border-destructive bg-destructive-muted text-destructive text-xs font-bold hover:bg-destructive-muted active:scale-95 transition-all flex items-center gap-1">
                            <span class="material-symbols-rounded text-[20px]">gavel</span> Force Close
                        </button>
                    @endif
                </div>
            </div>

            {{-- Pending Handover Panel (If any) --}}
            @if($pendingHandover)
                <div class="bg-warning-muted border border-warning rounded-2xl p-5 shadow-sm">
                    <div>
                        <h4 class="font-bold text-sm text-warning">Confirm Shift Handover</h4>
                            <p class="text-xs text-warning mt-1">
                                Cashier <span class="font-bold">{{ $pendingHandover->fromUser?->name }}</span> is handing over shift to <span class="font-bold">{{ $pendingHandover->toUser?->name }}</span>.
                                Counted cash at handover: <span class="font-sans font-bold">Rp {{ number_format($pendingHandover->counted_cash_at_handover, 0, ',', '.') }}</span>
                                @if($pendingHandover->cash_discrepancy != 0)
                                    (Cash discrepancy: <span class="font-sans font-bold text-destructive">Rp {{ number_format($pendingHandover->cash_discrepancy, 0, ',', '.') }}</span>)
                                @endif
                            </p>
                            @if($pendingHandover->notes)
                                <p class="text-xs text-warning mt-1 italic">Notes: {{ $pendingHandover->notes }}</p>
                            @endif

                            <div class="mt-3 flex flex-wrap items-center gap-2.5">
                                <div>
                                    <input type="password" wire:model="cashierPin" placeholder="Recipient Cashier PIN" maxlength="6"
                                        class="px-3 py-1.5 bg-card border border-warning rounded-xl text-xs font-sans font-bold text-center tracking-wider focus:ring-1 focus:ring-warning outline-none">
                                </div>
                                @if($pendingHandover->cash_discrepancy != 0)
                                    <div>
                                        <input type="password" wire:model="supervisorPin" placeholder="Supervisor PIN" maxlength="6"
                                            class="px-3 py-1.5 bg-card border border-destructive rounded-xl text-xs font-sans font-bold text-center tracking-wider focus:ring-1 focus:ring-destructive outline-none">
                                    </div>
                                @endif
                                <button type="button" wire:click="acceptHandover({{ $pendingHandover->id }})"
                                    x-on:click="window.erpMotion?.pulseHighlight($el)"
                                    class="px-3.5 py-1.5 bg-positive hover:bg-positive text-positive-foreground text-xs font-bold rounded-xl shadow-sm active:scale-95 transition-all">
                                    Accept Handover
                                </button>
                                <button type="button" wire:click="cancelHandover({{ $pendingHandover->id }})"
                                    class="px-3 py-1.5 border border-border bg-card hover:bg-secondary text-foreground text-xs font-semibold rounded-xl active:scale-95 transition-all">
                                    Cancel
                                </button>
                            </div>
                        </div>
                    </div>
            @endif

            {{-- KPI Summary Cards --}}
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <div class="bg-card rounded-2xl p-5 border border-border shadow-sm" data-gsap="kpi-card">
                    <span class="text-[11px] font-bold uppercase tracking-wider text-muted-foreground block mb-1.5">Opening Balance</span>
                    <p class="text-xl font-black text-foreground font-sans tabular-nums">Rp {{ number_format($activeShift->opening_balance, 0, ',', '.') }}</p>
                    <span class="text-xs text-muted-foreground mt-1 block">Drawer cash balance when shift opened</span>
                </div>

                <div class="bg-card rounded-2xl p-5 border border-border shadow-sm" data-gsap="kpi-card">
                    <span class="text-[11px] font-bold uppercase tracking-wider text-positive block mb-1.5">Cash Sales Revenue</span>
                    <p class="text-xl font-black text-positive font-sans tabular-nums">+ Rp {{ number_format($cashSales, 0, ',', '.') }}</p>
                    <span class="text-xs text-muted-foreground mt-1 block">Total cash transactions during this shift</span>
                    @if(($offlineVarianceOrdersCount ?? 0) > 0 || ($offlineCashVariance ?? 0) !== 0)
                        <div class="mt-2 pt-2 border-t border-border text-[11px] font-semibold text-destructive">
                            Offline Sync Variance: {{ $offlineCashVariance >= 0 ? '+Rp ' : '-Rp ' }}{{ number_format(abs((int) ($offlineCashVariance ?? 0)), 0, ',', '.') }} ({{ (int) ($offlineVarianceOrdersCount ?? 0) }} orders)
                        </div>
                    @endif
                </div>

                @php
                    $totalCashIn = $cashMovements->where('type.value', 'cash_in')->sum('amount');
                    $totalCashOut = $cashMovements->where('type.value', 'cash_out')->sum('amount');
                @endphp
                <div class="bg-card rounded-2xl p-5 border border-border shadow-sm" data-gsap="kpi-card">
                    <span class="text-[11px] font-bold uppercase tracking-wider text-warning block mb-1.5">Drawer Cash Movements</span>
                    <p class="text-base font-bold text-foreground font-sans tabular-nums">
                        <span class="text-positive">+{{ number_format($totalCashIn, 0, ',', '.') }}</span> / 
                        <span class="text-destructive">-{{ number_format($totalCashOut, 0, ',', '.') }}</span>
                    </p>
                    <span class="text-xs text-muted-foreground mt-1 block">Cash-In vs Cash-Out</span>
                </div>

                <div class="bg-card rounded-2xl p-5 border border-border shadow-sm" data-gsap="kpi-card">
                    <span class="text-[11px] font-bold uppercase tracking-wider text-foreground block mb-1.5">Expected Drawer Cash</span>
                    <p class="text-[20px] font-semibold text-foreground font-sans tabular-nums">Rp {{ number_format($expectedCash, 0, ',', '.') }}</p>
                    <span class="text-xs text-muted-foreground mt-1 block">Expected cash balance at closing</span>
                </div>
            </div>

            {{-- Drawer Cash Movement History --}}
            <div class="bg-card rounded-2xl p-5 border border-border shadow-sm">
                <div class="flex items-center justify-between mb-4">
                    <div>
                        <h4 class="font-bold text-sm text-foreground">Drawer Cash Movement History</h4>
                        <p class="text-xs text-muted-foreground mt-0.5">Record of cash in, cash out, and cash drops for the active shift.</p>
                    </div>
                    <button type="button" wire:click="$set('isMovementModalOpen', true)"
                        x-on:click="window.erpMotion?.pulseHighlight($el)"
                        class="px-3 py-1.5 rounded-xl bg-secondary hover:bg-muted text-xs font-bold text-foreground transition-all flex items-center gap-1">
                        <span class="material-symbols-rounded text-[16px]">add</span> Add Movement
                    </button>
                </div>

                <div class="overflow-x-auto">
                    <table class="table-standard w-full min-w-full text-left text-xs">
                        <thead>
                            <tr class="border-b border-border text-muted-foreground uppercase tracking-wider font-semibold">
                                <th scope="col" class="py-2.5 px-3">Time</th>
                                <th scope="col" class="py-2.5 px-3">Type</th>
                                <th scope="col" class="py-2.5 px-3">Category</th>
                                <th scope="col" class="py-2.5 px-3 text-right">Amount</th>
                                <th scope="col" class="py-2.5 px-3">Reason / Note</th>
                                <th scope="col" class="py-2.5 px-3">Operator</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border">
                            @forelse($cashMovements as $move)
                                <tr wire:key="cash-move-{{ $move->id ?? $loop->index }}" class="hover:bg-secondary/50 transition-colors">
                                    <td class="py-2.5 px-3 text-muted-foreground">{{ $move->created_at->format('H:i:s') }}</td>
                                    <td class="py-2.5 px-3">
                                        <span class="text-xs text-foreground font-medium font-sans">
                                            {{ $move->type->value === 'cash_in' ? 'Cash In' : 'Cash Out' }}
                                        </span>
                                    </td>
                                    <td class="py-2.5 px-3 font-medium text-foreground">{{ $move->category->value }}</td>
                                    <td class="py-2.5 px-3 font-sans font-bold text-right tabular-nums {{ $move->type->value === 'cash_in' ? 'text-positive' : 'text-destructive' }}">
                                        {{ $move->type->value === 'cash_in' ? '+' : '-' }} Rp {{ number_format($move->amount, 0, ',', '.') }}
                                    </td>
                                    <td class="py-2.5 px-3 text-muted-foreground max-w-xs truncate">{{ $move->reason }}</td>
                                    <td class="py-2.5 px-3 text-muted-foreground">{{ $move->createdBy->name ?? '-' }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="py-8 text-center text-muted-foreground">No drawer cash movements recorded in this shift.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            {{-- Shift Handover History --}}
            @if($handovers->isNotEmpty())
                <div class="bg-card rounded-2xl p-5 border border-border shadow-sm">
                    <h4 class="font-bold text-sm text-foreground mb-1">Shift Handover History</h4>
                    <p class="text-xs text-muted-foreground mb-4">List of operational cashier transfers during this shift.</p>

                    <div class="overflow-x-auto">
                        <table class="table-standard w-full min-w-full text-left text-xs">
                            <thead>
                                <tr class="border-b border-border text-muted-foreground uppercase tracking-wider font-semibold">
                                    <th scope="col" class="py-2.5 px-3">Time</th>
                                    <th scope="col" class="py-2.5 px-3">From Cashier</th>
                                    <th scope="col" class="py-2.5 px-3">To Cashier</th>
                                    <th scope="col" class="py-2.5 px-3 text-right">Counted Cash</th>
                                    <th scope="col" class="py-2.5 px-3 text-right">Discrepancy</th>
                                    <th scope="col" class="py-2.5 px-3">Status</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-border">
                                @foreach($handovers as $ho)
                                    <tr wire:key="ho-{{ $ho->id ?? $loop->index }}">
                                        <td class="py-2.5 px-3 text-muted-foreground">{{ $ho->initiated_at->format('d/m H:i') }}</td>
                                        <td class="py-2.5 px-3 font-medium text-foreground">{{ $ho->fromUser?->name }}</td>
                                        <td class="py-2.5 px-3 font-medium text-foreground">{{ $ho->toUser?->name }}</td>
                                        <td class="py-2.5 px-3 font-sans font-bold text-right tabular-nums">Rp {{ number_format($ho->counted_cash_at_handover, 0, ',', '.') }}</td>
                                        <td class="py-2.5 px-3 font-sans text-right tabular-nums {{ $ho->cash_discrepancy != 0 ? 'text-destructive font-bold' : 'text-muted-foreground' }}">
                                            Rp {{ number_format($ho->cash_discrepancy, 0, ',', '.') }}
                                        </td>
                                        <td class="py-2.5 px-3">
                                            @php
                                                $hoDot = match($ho->status) {
                                                    'accepted' => 'bg-success',
                                                    'cancelled' => 'bg-destructive',
                                                    default => 'bg-warning',
                                                };
                                            @endphp
                                            <span class="inline-flex items-center gap-1.5 text-xs text-foreground font-medium">
                                                <span class="w-1.5 h-1.5 rounded-full {{ $hoDot }}"></span>
                                                {{ ucfirst($ho->status) }}
                                            </span>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif
        </div>

        {{-- Modals kept mounted outside activeShift @if/@else branch so Alpine x-teleport teardown never outlives component state --}}
    @endif

        {{-- Record Cash Movement Modal (Cash-In / Cash-Out / Cash Drop) --}}
        <x-ui.modal wire:model="isMovementModalOpen" maxWidth="md">
            <x-slot:header>
                <div>
                    <span class="text-base font-bold text-foreground">Record Cash Movement</span>
                </div>
            </x-slot:header>

            <form id="cash-movement-form" wire:submit.prevent="recordCashMovement" class="space-y-4">
                {{-- Movement Type --}}
                <div class="grid grid-cols-2 gap-2 p-1 bg-secondary rounded-xl">
                    <label class="flex items-center justify-center py-2 text-xs font-bold rounded-lg cursor-pointer transition-all {{ $movementType === 'cash_in' ? 'bg-card text-foreground shadow-sm' : 'text-muted-foreground' }}">
                        <input type="radio" wire:model.live="movementType" value="cash_in" class="sr-only"> Cash In
                    </label>
                    <label class="flex items-center justify-center py-2 text-xs font-bold rounded-lg cursor-pointer transition-all {{ $movementType === 'cash_out' ? 'bg-card text-foreground shadow-sm' : 'text-muted-foreground' }}">
                        <input type="radio" wire:model.live="movementType" value="cash_out" class="sr-only"> Cash Out
                    </label>
                </div>

                {{-- Movement Category --}}
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-muted-foreground mb-1">Category</label>
                    <select wire:model="movementCategory" class="w-full px-3.5 py-2.5 bg-secondary border border-border rounded-xl text-xs font-bold text-foreground focus:bg-card focus:ring-1 focus:ring-ring outline-none">
                        @if($movementType === 'cash_in')
                            <option value="restock_change">Restock Change (Float / Small Bills)</option>
                            <option value="correction">Cash In Correction</option>
                        @else
                            <option value="petty_expense">Petty Cash Expense</option>
                            <option value="bank_deposit">Cash Drop / Bank Deposit</option>
                            <option value="owner_withdrawal">Owner Withdrawal</option>
                            <option value="correction">Cash Out Correction</option>
                        @endif
                    </select>
                </div>

                {{-- Amount --}}
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-muted-foreground mb-1">Amount (Rp)</label>
                    <input type="number" wire:model="movementAmount" required min="1" class="w-full px-3.5 py-2.5 bg-secondary border border-border rounded-xl font-sans font-bold text-sm text-foreground focus:bg-card focus:ring-1 focus:ring-ring outline-none" placeholder="0">
                    @error('movementAmount') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                </div>

                {{-- Reason / Description --}}
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-muted-foreground mb-1">Reason / Note</label>
                    <textarea wire:model="movementReason" required rows="2" class="w-full px-3.5 py-2.5 bg-secondary border border-border rounded-xl text-xs text-foreground focus:bg-card focus:ring-1 focus:ring-ring outline-none resize-none" placeholder="e.g. Added small change bills..."></textarea>
                    @error('movementReason') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                </div>

                {{-- Supervisor PIN if Cash-Out --}}
                @if($movementType === 'cash_out')
                    <div>
                        <label class="block text-xs font-bold uppercase tracking-wider text-destructive mb-1">Supervisor PIN (Cash Out Authorization)</label>
                        <input type="password" wire:model="movementSupervisorPin" maxlength="6" class="w-full px-3.5 py-2.5 bg-destructive-muted/40 border border-destructive rounded-xl text-center font-sans font-bold text-sm tracking-widest text-destructive focus:bg-card focus:ring-1 focus:ring-destructive outline-none" placeholder="••••••">
                        @error('movementSupervisorPin') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                    </div>
                @endif
            </form>

            <x-slot:footer>
                <div class="flex items-center justify-end gap-2 w-full">
                    <button type="button" wire:click="$set('isMovementModalOpen', false)" class="px-4 py-2 rounded-xl border border-border text-xs font-semibold text-muted-foreground hover:bg-secondary transition-colors">
                        Cancel
                    </button>
                    <button type="submit" form="cash-movement-form" wire:loading.attr="disabled"
                        x-on:click="window.erpMotion?.pulseHighlight($el)"
                        class="px-4 py-2 rounded-xl bg-foreground text-background text-xs font-bold hover:opacity-90 shadow-sm active:scale-95 transition-all disabled:opacity-50">
                        Save Movement
                    </button>
                </div>
            </x-slot:footer>
        </x-ui.modal>

        {{-- Shift Handover Modal --}}
        <x-ui.modal wire:model="isHandoverModalOpen" maxWidth="md">
            <x-slot:header>
                <div>
                    <span class="text-base font-bold text-foreground">Initiate Shift Handover</span>
                </div>
            </x-slot:header>

            <form id="handover-form" wire:submit.prevent="initiateHandover" class="space-y-4">
                {{-- Select Recipient Cashier --}}
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-muted-foreground mb-1">Recipient Cashier</label>
                    <select wire:model="handoverToUserId" required class="w-full px-3.5 py-2.5 bg-secondary border border-border rounded-xl text-xs font-bold text-foreground focus:bg-card focus:ring-1 focus:ring-ring outline-none">
                        <option value="">-- Select Recipient Cashier --</option>
                        @foreach($eligibleCashiers as $c)
                            <option value="{{ $c->id }}">{{ $c->name }} ({{ $c->role?->name ?? 'Cashier' }})</option>
                        @endforeach
                    </select>
                    @error('handoverToUserId') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                </div>

                {{-- Counted Cash at Handover --}}
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-muted-foreground mb-1">Counted Physical Cash (Rp)</label>
                    <input type="number" wire:model="handoverCountedCash" required min="0" class="w-full px-3.5 py-2.5 bg-secondary border border-border rounded-xl font-sans font-bold text-sm text-foreground focus:bg-card focus:ring-1 focus:ring-ring outline-none" placeholder="0">
                    @error('handoverCountedCash') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                </div>

                {{-- Notes --}}
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-muted-foreground mb-1">Handover Notes (Optional)</label>
                    <textarea wire:model="handoverNotes" rows="2" class="w-full px-3.5 py-2.5 bg-secondary border border-border rounded-xl text-xs text-foreground focus:bg-card focus:ring-1 focus:ring-ring outline-none resize-none" placeholder="Operational notes..."></textarea>
                </div>

                {{-- Transferring Cashier PIN --}}
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-muted-foreground mb-1">Transferring Cashier PIN</label>
                    <input type="password" wire:model="cashierPin" maxlength="6" class="w-full px-3.5 py-2.5 bg-secondary border border-border rounded-xl text-center font-sans font-bold text-sm tracking-widest focus:bg-card focus:ring-1 focus:ring-ring outline-none" placeholder="••••••">
                    @error('cashierPin') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                </div>
            </form>

            <x-slot:footer>
                <div class="flex items-center justify-end gap-2 w-full">
                    <button type="button" wire:click="$set('isHandoverModalOpen', false)" class="px-4 py-2 rounded-xl border border-border text-xs font-semibold text-muted-foreground hover:bg-secondary transition-colors">
                        Cancel
                    </button>
                    <button type="submit" form="handover-form" wire:loading.attr="disabled"
                        x-on:click="window.erpMotion?.pulseHighlight($el)"
                        class="px-4 py-2 rounded-xl bg-foreground text-background text-xs font-bold hover:opacity-90 shadow-sm active:scale-95 transition-all disabled:opacity-50">
                        Submit Handover
                    </button>
                </div>
            </x-slot:footer>
        </x-ui.modal>

        {{-- Normal Close Shift Modal (Alpine controlled) --}}
        <x-ui.modal name="close-shift-modal" x-model="openCloseModal" maxWidth="md">
            <x-slot:header>
                <div>
                    <h3 class="text-base font-bold text-foreground">
                        Close Cashier Shift Session
                    </h3>
                </div>
            </x-slot:header>

            <form id="close-shift-form" wire:submit.prevent="closeShift" class="space-y-4">
                @error('closeShift')
                    <p role="alert" class="rounded-lg border border-destructive-border bg-destructive-muted p-3 text-sm text-destructive">{{ $message }}</p>
                @enderror

                @php
                    $cashDiscrepancy = (int) $closing_balance - (int) $expectedCash;
                @endphp

                {{-- Cash Reconciliation Live --}}
                <div class="p-3.5 bg-muted rounded-xl border border-border space-y-1.5 text-xs">
                    <div class="flex justify-between text-muted-foreground">
                        <span>Expected Drawer Cash:</span>
                        <span class="font-sans font-bold text-foreground">Rp {{ number_format($expectedCash, 0, ',', '.') }}</span>
                    </div>
                    <div class="flex justify-between text-muted-foreground">
                        <span>Counted Physical Cash:</span>
                        <span class="font-sans font-bold text-foreground" id="close-shift-counted-cash">Rp {{ number_format((int) $closing_balance, 0, ',', '.') }}</span>
                    </div>
                    <div class="flex justify-between pt-1.5 border-t border-border font-bold">
                        <span>Cash Discrepancy:</span>
                        <span class="font-sans {{ $cashDiscrepancy === 0 ? 'text-success' : 'text-destructive' }}" id="close-shift-cash-discrepancy">{{ $cashDiscrepancy >= 0 ? '+Rp ' : '-Rp ' }}{{ number_format(abs($cashDiscrepancy), 0, ',', '.') }}</span>
                    </div>
                    @if(($offlineVarianceOrdersCount ?? 0) > 0 || ($offlineCashVariance ?? 0) !== 0)
                        <div class="flex justify-between pt-1.5 border-t border-border font-semibold text-destructive">
                            <span>Offline Catalog Variance ({{ (int) ($offlineVarianceOrdersCount ?? 0) }} orders):</span>
                            <span class="font-sans">{{ ($offlineCashVariance ?? 0) >= 0 ? '+Rp ' : '-Rp ' }}{{ number_format(abs((int) ($offlineCashVariance ?? 0)), 0, ',', '.') }}</span>
                        </div>
                    @endif
                </div>

                {{-- Total Physical Cash --}}
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-muted-foreground mb-1">Counted Physical Cash in Drawer</label>
                    <input type="number" wire:model="closing_balance" x-on:input="countedCash = parseInt($event.target.value) || 0; syncCashDisplays()" required min="0" class="w-full px-3.5 py-2.5 bg-background border border-border rounded-xl font-sans font-bold text-sm text-foreground focus:ring-1 focus:ring-ring outline-none" placeholder="0">
                </div>

                {{-- Active Cashier PIN --}}
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-muted-foreground mb-1">Cashier PIN</label>
                    <input type="password" wire:model="cashierPin" maxlength="6" class="w-full px-3.5 py-2.5 bg-background border border-border rounded-xl text-center font-sans font-bold text-sm tracking-widest focus:ring-1 focus:ring-ring outline-none" placeholder="••••••">
                    @error('cashierPin') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                </div>

                <div>
                    <label for="close-shift-supervisor-pin" class="block text-xs font-bold text-muted-foreground mb-1">Supervisor PIN (required when variance exceeds tolerance)</label>
                    <input id="close-shift-supervisor-pin" type="password" wire:model="closeSupervisorPin" inputmode="numeric" maxlength="6" autocomplete="off"
                        class="min-h-[44px] w-full px-3.5 py-2.5 bg-background border border-border rounded-xl text-sm text-foreground focus:ring-1 focus:ring-ring outline-none">
                    @error('closeSupervisorPin') <span role="alert" class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                    @error('supervisor_pin') <span role="alert" class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                </div>

                {{-- Discrepancy Notes --}}
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-muted-foreground mb-1">Notes / Discrepancy Explanation</label>
                    <textarea wire:model="notes" rows="2" class="w-full px-3.5 py-2.5 bg-background border border-border rounded-xl text-xs text-foreground focus:ring-1 focus:ring-ring outline-none resize-none" placeholder="Notes regarding discrepancy if any..."></textarea>
                </div>
            </form>

            <x-slot:footer>
                <div class="flex items-center justify-end gap-2 w-full">
                <button type="button" x-on:click="openCloseModal = false" class="px-4 py-2 rounded-xl border border-border text-xs font-semibold text-muted-foreground hover:bg-muted transition-colors">
                        Cancel
                    </button>
                    <button type="submit" form="close-shift-form" wire:loading.attr="disabled"
                        x-on:click="window.erpMotion?.pulseHighlight($el)"
                        class="px-4 py-2 rounded-xl bg-primary text-primary-foreground text-xs font-bold hover:bg-primary/90 shadow-sm active:scale-95 transition-all disabled:opacity-50">
                        Confirm Close Shift
                    </button>
                </div>
            </x-slot:footer>
        </x-ui.modal>

        {{-- Force Close Shift Modal (Supervisor / Manager Only) --}}
        <x-ui.modal wire:model="isForceCloseModalOpen" maxWidth="md">
            <x-slot:header>
                <div class="text-destructive">
                    <span class="text-base font-bold">Force Close Shift</span>
                </div>
            </x-slot:header>

            <form id="force-close-form" wire:submit.prevent="forceCloseShift" class="space-y-4">
                <p class="text-xs text-muted-foreground">
                    This action is reserved for Supervisors/Managers to forcibly close an abandoned or problematic shift.
                </p>

                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-muted-foreground mb-1">Counted Physical Cash in Drawer</label>
                    <input type="number" wire:model="closing_balance" required min="0" class="w-full px-3.5 py-2.5 bg-secondary border border-border rounded-xl font-sans font-bold text-sm text-foreground focus:bg-card focus:ring-1 focus:ring-ring outline-none" placeholder="0">
                </div>

                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-destructive mb-1">Force Close Reason (Required)</label>
                    <textarea wire:model="forceCloseReason" required rows="2" class="w-full px-3.5 py-2.5 bg-destructive-muted/30 border border-destructive rounded-xl text-xs text-foreground focus:bg-card focus:ring-1 focus:ring-destructive outline-none resize-none" placeholder="e.g. Cashier suddenly taken ill, shift handed over to supervisor..."></textarea>
                    @error('forceCloseReason') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                </div>

                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-destructive mb-1">Supervisor PIN (Authorization)</label>
                    <input type="password" wire:model="forceCloseSupervisorPin" maxlength="6" required class="w-full px-3.5 py-2.5 bg-destructive-muted/50 border border-destructive rounded-xl text-center font-sans font-bold text-sm tracking-widest text-destructive focus:bg-card focus:ring-1 focus:ring-destructive outline-none" placeholder="••••••">
                    @error('forceCloseSupervisorPin') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                </div>
            </form>

            <x-slot:footer>
                <div class="flex items-center justify-end gap-2 w-full">
                    <button type="button" wire:click="$set('isForceCloseModalOpen', false)" class="px-4 py-2 rounded-xl border border-border text-xs font-semibold text-muted-foreground hover:bg-secondary transition-colors">
                        Cancel
                    </button>
                    <button type="submit" form="force-close-form" wire:loading.attr="disabled"
                        x-on:click="window.erpMotion?.pulseHighlight($el)"
                        class="px-4 py-2 rounded-xl bg-destructive hover:bg-destructive text-destructive-foreground text-xs font-bold shadow-sm active:scale-95 transition-all disabled:opacity-50">
                        Execute Force Close
                    </button>
                </div>
            </x-slot:footer>
        </x-ui.modal>
</div>
