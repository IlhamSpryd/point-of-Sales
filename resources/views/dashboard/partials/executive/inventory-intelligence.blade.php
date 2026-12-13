{{-- ========================================================================= --}}
{{-- SECTION E: INVENTORY INTELLIGENCE — COMPACT 14" SCALE & ZERO PILLS        --}}
{{-- ========================================================================= --}}
@php
    $inv = $executiveData['inventory_intelligence'] ?? [];
    $sum = $inv['summary'] ?? [];
    $stockRows = $inv['stock_control_table'] ?? [];
    $totalSkus = $sum['total_skus'] ?? null;
    $lowStock = $sum['low_stock_count'] ?? null;
    $outOfStock = $sum['out_of_stock_count'] ?? null;
@endphp

<section aria-label="Inventory Intelligence" class="rounded-[10px] border border-border bg-card p-3.5 sm:p-4 space-y-3">
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
        <div>
            <h2 class="text-sm font-semibold text-foreground">Saldo inventori saat ini</h2>
            <p class="text-xs text-muted-foreground mt-0.5">Mengikuti cakupan cabang, terlepas dari periode penjualan. Saldo yang belum tercatat tidak dihitung sebagai nol.</p>
        </div>
    </div>

    <div class="grid grid-cols-2 md:grid-cols-4 rounded-md border border-border bg-secondary divide-y md:divide-y-0 md:divide-x divide-border">
        <div class="p-2.5">
            <div class="text-[10.5px] text-muted-foreground font-medium">SKU dengan Saldo Tercatat</div>
            <div class="text-sm font-bold tabular-nums text-foreground mt-0.5">{{ $totalSkus === null ? '—' : number_format($totalSkus) }}</div>
        </div>
        <div class="p-2.5">
            <div class="text-[10.5px] text-muted-foreground font-medium">Low-Stock Items</div>
            <div class="text-sm font-bold tabular-nums text-warning mt-0.5">{{ $lowStock === null ? '—' : number_format($lowStock).' SKU' }}</div>
        </div>
        <div class="p-2.5">
            <div class="text-[10.5px] text-muted-foreground font-medium">Out-of-Stock</div>
            <div class="text-sm font-bold tabular-nums text-destructive mt-0.5">{{ $outOfStock === null ? '—' : number_format($outOfStock).' SKU' }}</div>
        </div>
        <div class="p-2.5">
            <div class="text-[10.5px] text-muted-foreground font-medium">Valuasi Saldo Tercatat</div>
            <div class="text-sm font-bold tabular-nums text-foreground mt-0.5">{{ $sum['valuation_formatted'] ?? '—' }}</div>
            @if ($sum['valuation_is_partial'] ?? false)
                <p class="text-[11px] text-muted-foreground">Sebagian SKU belum memiliki biaya tercatat.</p>
            @elseif ($totalSkus !== null && ($sum['valuation'] ?? null) === null)
                <p class="text-[11px] text-muted-foreground">Biaya saldo belum tersedia.</p>
            @endif
        </div>
    </div>

    <!-- 7-Column Stock Control Table -->
    <div class="overflow-x-auto -mx-3.5 sm:-mx-4 px-3.5 sm:px-4">
        <table class="w-full min-w-[720px] text-xs text-left border-collapse">
            <thead>
                <tr class="border-b border-border text-muted-foreground font-semibold text-[11px]">
                    <th scope="col" class="py-2 pr-3">Product Name</th>
                    <th scope="col" class="py-2 px-3">SKU</th>
                    <th scope="col" class="py-2 px-3">Category</th>
                    <th scope="col" class="py-2 px-3 text-right">Current Stock</th>
                    <th scope="col" class="py-2 px-3 text-right">Minimum Stock</th>
                    <th scope="col" class="py-2 px-3">Stock Status</th>
                    <th scope="col" class="py-2 pl-3 text-right">Recommended Action</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border/60">
                @forelse($stockRows as $idx => $item)
                    @php
                        $isOut = $item['status'] === 'out_of_stock';
                    @endphp
                    <tr wire:key="stock-ctrl-row-{{ $item['product_id'] ?? $idx }}"
                        class="hover:bg-secondary/30 transition-colors">
                        <td class="py-2 pr-3 font-semibold text-foreground">{{ $item['name'] }}</td>
                        <td class="py-2 px-3 font-mono text-[10.5px] text-muted-foreground">{{ $item['sku'] }}</td>
                        <td class="py-2 px-3 text-muted-foreground">{{ $item['category'] }}</td>
                        <td class="py-2 px-3 text-right tabular-nums font-bold {{ $isOut ? 'text-destructive' : 'text-warning' }}">
                            {{ $item['current_stock'] }} pcs
                        </td>
                        <td class="py-2 px-3 text-right tabular-nums text-muted-foreground">{{ $item['min_stock'] }} pcs</td>
                        <td class="py-2 px-3">
                            <span class="inline-flex items-center gap-1.5 text-[11px] font-semibold {{ $isOut ? 'text-destructive' : 'text-warning' }}">
                                <span class="w-1.5 h-1.5 rounded-full {{ $isOut ? 'bg-destructive' : 'bg-warning' }} shrink-0"></span>
                                <span>{{ $isOut ? 'Out of Stock' : 'Low Stock' }}</span>
                            </span>
                        </td>
                        <td class="py-2 pl-3 text-right">
                            <a href="{{ route('purchasing.orders.index') }}" wire:navigate
                               class="text-[11px] font-semibold text-foreground hover:underline inline-flex items-center gap-1">
                                <span>{{ $item['action'] }}</span>
                                <span class="material-symbols-rounded text-sm">arrow_forward</span>
                            </a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="py-6 text-center text-xs text-muted-foreground">
                            {{ $totalSkus === null ? 'Saldo inventori belum tersedia untuk cakupan ini.' : 'Tidak ada stok rendah atau habis pada saldo yang tersedia.' }}
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
