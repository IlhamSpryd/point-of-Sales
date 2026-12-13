{{-- ========================================================================= --}}
{{-- ARCHETYPE VIEW 2: BRANCH OPERATIONS (Store Manager & Supervisor Control)  --}}
{{-- ========================================================================= --}}
@if($activeArchetype === 'branch_ops')
    <section class="space-y-4" aria-label="Operasi cabang">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="text-sm text-muted-foreground"><strong class="font-semibold text-foreground">{{ count($managerData['shifts'] ?? []) }} shift terbuka.</strong> Periksa kas shift dan antrean persetujuan.</p>
            <a href="{{ route('shifts.index') }}" wire:navigate class="inline-flex min-h-11 items-center rounded-lg bg-primary px-3 text-sm font-semibold text-primary-foreground focus-visible:ring-2 focus-visible:ring-ring">Periksa shift</a>
        </div>

        {{-- Branch Core KPIs --}}
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
            <x-erp.stat-card
                label="Penjualan cabang hari ini"
                hint="Penjualan net"
                :value="$managerData['today_kpi']['net_sales_formatted'] ?? '—'"
            />
            <x-erp.stat-card
                label="Dokumen penjualan"
                hint="Diakui pada tanggal bisnis ini"
                :value="isset($managerData['todayTransactionCount']) ? number_format($managerData['todayTransactionCount'], 0, ',', '.') : '—'"
            />
            <x-erp.stat-card
                label="Active Drawer Cash"
                hint="Float + cash in drawer"
                :value="'Rp ' . number_format($managerData['activeDrawerCash'] ?? 0, 0, ',', '.')"
            />
        </div>

        {{-- Operational Approval Queue & In-Place Slide-Over Action Trigger --}}
        <div class="card-surface rounded-xl border border-border p-5 shadow-xs">
            <div class="flex items-center justify-between mb-4">
                <div class="flex items-center gap-2">
                    <span class="material-symbols-rounded text-warning text-xl">admin_panel_settings</span>
                    <h2 class="text-sm font-semibold text-foreground">Menunggu persetujuan</h2>
                </div>
                <span class="text-xs font-semibold px-2 py-0.5 rounded-md bg-warning-muted text-warning border border-warning-border">
                    {{ count($managerData['approvalQueue'] ?? []) }} Pending
                </span>
            </div>

            <div class="divide-y divide-border/60">
                @forelse($managerData['approvalQueue'] ?? [] as $approvalItem)
                    <div class="py-3.5 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                        <div>
                            <div class="flex items-center gap-2">
                                <span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase {{ $approvalItem['type'] === 'VOID' ? 'bg-destructive-muted text-destructive border border-destructive-border' : ($approvalItem['type'] === 'DISCOUNT_OVERRIDE' ? 'bg-warning-muted text-warning border border-warning-border' : 'bg-primary/10 text-primary border border-primary/20') }}">
                                    {{ $approvalItem['type'] }}
                                </span>
                                <span class="font-bold text-xs text-foreground">#{{ $approvalItem['ticket_no'] }}</span>
                                <span class="text-xs font-bold text-foreground tabular-nums">· Rp {{ number_format($approvalItem['amount'], 0, ',', '.') }}</span>
                            </div>
                            <div class="text-xs text-muted-foreground mt-1">
                                Cashier: <span class="font-semibold text-foreground">{{ $approvalItem['cashier_name'] }}</span> · Reason: <span class="italic text-foreground">"{{ $approvalItem['reason'] }}"</span> · {{ $approvalItem['created_at'] }}
                            </div>
                        </div>
                        <button type="button"
                                @click="openApprovalDrawer(@js($approvalItem))"
                                class="inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold bg-primary text-primary-foreground hover:opacity-90 shadow-2xs cursor-pointer transition-all shrink-0">
                            <span class="material-symbols-rounded text-sm">lock_open</span>
                            <span>Review &amp; Authorize</span>
                        </button>
                    </div>
                @empty
                    <div class="py-6 text-center text-xs text-muted-foreground">
                        Tidak ada permintaan yang menunggu persetujuan.
                    </div>
                @endforelse
            </div>
        </div>

        {{-- Cashier Scorecard & Hourly Traffic Grid --}}
        <div class="grid grid-cols-1 items-start lg:grid-cols-2 gap-4">
            {{-- Cashier Scorecard --}}
            <div class="card-surface rounded-xl border border-border p-5 shadow-xs">
                <h2 class="text-sm font-semibold text-foreground mb-3">Ringkasan kasir hari ini</h2>
                <div class="overflow-x-auto">
                    <table class="w-full text-xs text-left">
                        <thead class="border-b border-border/80 text-muted-foreground font-semibold">
                            <tr>
                                <th scope="col" class="pb-2">Cashier</th>
                                <th scope="col" class="pb-2 text-right">Transactions</th>
                                <th scope="col" class="pb-2 text-right">Total Sales</th>
                                <th scope="col" class="pb-2 text-right">Avg Basket</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border/60">
                            @forelse($managerData['cashierScorecard'] ?? [] as $score)
                                <tr class="hover:bg-muted/30">
                                    <td class="py-2.5 font-semibold text-foreground">{{ $score['name'] }}</td>
                                    <td class="py-2.5 text-right tabular-nums">{{ $score['transactions_count'] }} tx</td>
                                    <td class="py-2.5 text-right font-bold tabular-nums text-foreground">Rp {{ number_format($score['sales_total'], 0, ',', '.') }}</td>
                                    <td class="py-2.5 text-right tabular-nums text-muted-foreground">Rp {{ number_format($score['avg_basket'], 0, ',', '.') }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="py-4 text-center text-muted-foreground">No active cashier records found today.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            {{-- Hourly Traffic Table --}}
            <details class="card-surface self-start rounded-xl border border-border p-4">
                <summary class="cursor-pointer min-h-11 text-sm font-semibold text-foreground focus-visible:ring-2 focus-visible:ring-ring">Pesanan dibayar menurut jam dibuat (07.00–23.00 WIB)</summary>
                <div class="space-y-2">
                    @foreach($managerData['hourlyTraffic'] ?? [] as $slot)
                        <div class="flex items-center justify-between text-xs p-2 rounded-lg bg-muted/30 border border-border/40">
                            <div class="flex items-center gap-2">
                                <span class="material-symbols-rounded text-sm text-muted-foreground">schedule</span>
                                <span class="font-medium text-foreground">{{ $slot['hour'] }}</span>
                            </div>
                            <div class="flex items-center gap-4">
                                <span class="text-muted-foreground tabular-nums">{{ $slot['count'] }} orders</span>
                                <span class="font-bold text-foreground tabular-nums">Rp {{ number_format($slot['amount'], 0, ',', '.') }}</span>
                            </div>
                        </div>
                    @endforeach
                </div>
            </details>
        </div>
    </section>
@endif
