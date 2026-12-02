<div data-gsap="page-enter">
    @include('inventory.partials.sub-nav')
    <div class="flex flex-col sm:flex-row items-start sm:items-center justify-between mb-4 gap-4">
        <div>
            <h4 class="text-xl font-bold text-foreground tracking-tight">
                {{ $ledgerMode === 'products' ? 'Product Stock Ledger' : 'Raw Material Stock History' }}
            </h4>
            <p class="text-sm font-medium text-muted-foreground mt-1">
                {{ $ledgerMode === 'products' ? 'SKU inventory stock movement ledger and immutable audit trail' : 'Historical stock movement ledger and immutable audit trail' }}
            </p>
        </div>
        <div class="flex items-center gap-3">
            <div role="tablist" aria-label="Stock ledger mode" class="inline-flex items-center p-0.5 rounded-medium bg-secondary border border-border">
                <button type="button"
                        wire:click="setLedgerMode('products')"
                        class="px-3 py-1.5 rounded-small text-xs font-semibold transition-colors {{ $ledgerMode === 'products' ? 'bg-card text-foreground shadow-xs' : 'text-muted-foreground hover:text-foreground' }}">
                    Product Stock
                </button>
                <button type="button"
                        wire:click="setLedgerMode('ingredients')"
                        class="px-3 py-1.5 rounded-small text-xs font-semibold transition-colors {{ $ledgerMode !== 'products' ? 'bg-card text-foreground shadow-xs' : 'text-muted-foreground hover:text-foreground' }}">
                    Raw Materials
                </button>
            </div>
            <x-ui.button type="button" variant="secondary" wire:navigate href="{{ $ledgerMode === 'products' ? route('products.index') : route('inventory.ingredients') }}">
                <span class="material-symbols-rounded text-[20px]">arrow_back</span> Back
            </x-ui.button>
        </div>
    </div>

    <x-erp.filter-bar :search-model="false" :reset-method="null" class="mb-4">
        <x-slot:filters>
            @if($ledgerMode === 'products')
                <div class="relative w-full sm:w-56">
                    <select wire:model.live="product_id" class="h-9 w-full px-3 pr-8 rounded-medium border border-input bg-background text-foreground text-xs font-semibold focus-visible:ring-1 focus-visible:ring-ring outline-none appearance-none">
                        <option value="">All Products</option>
                        @foreach($products as $prod)
                            <option value="{{ $prod->id }}">{{ $prod->product_name }}</option>
                        @endforeach
                    </select>
                    <div class="absolute inset-y-0 right-0 flex items-center px-2 pointer-events-none text-muted-foreground">
                        <span class="material-symbols-rounded text-[20px]">keyboard_arrow_down</span>
                    </div>
                </div>

                <div class="relative w-full sm:w-56">
                    <select wire:model.live="type" class="h-9 w-full px-3 pr-8 rounded-medium border border-input bg-background text-foreground text-xs font-semibold focus-visible:ring-1 focus-visible:ring-ring outline-none appearance-none">
                        <option value="">All Movement Types</option>
                        <option value="sale_deduction">Sales Deduction (Out)</option>
                        <option value="goods_receipt">Goods Receipt (In)</option>
                        <option value="transfer_in">Transfer In</option>
                        <option value="transfer_out">Transfer Out</option>
                        <option value="adjustment_in">Adjustment In</option>
                        <option value="adjustment_out">Adjustment Out</option>
                        <option value="opname_adjustment">Opname Adjustment</option>
                        <option value="supplier_return_out">Supplier Return (Out)</option>
                        <option value="restore_compensation">Order Cancellation (In)</option>
                    </select>
                    <div class="absolute inset-y-0 right-0 flex items-center px-2 pointer-events-none text-muted-foreground">
                        <span class="material-symbols-rounded text-[20px]">keyboard_arrow_down</span>
                    </div>
                </div>
            @else
                <div class="relative w-full sm:w-56">
                    <select wire:model.live="ingredient_id" class="h-9 w-full px-3 pr-8 rounded-medium border border-input bg-background text-foreground text-xs font-semibold focus-visible:ring-1 focus-visible:ring-ring outline-none appearance-none">
                        <option value="">All Raw Materials</option>
                        @foreach($ingredients as $ing)
                            <option value="{{ $ing->id }}">{{ $ing->name }}</option>
                        @endforeach
                    </select>
                    <div class="absolute inset-y-0 right-0 flex items-center px-2 pointer-events-none text-muted-foreground">
                        <span class="material-symbols-rounded text-[20px]">keyboard_arrow_down</span>
                    </div>
                </div>

                <div class="relative w-full sm:w-56">
                    <select wire:model.live="type" class="h-9 w-full px-3 pr-8 rounded-medium border border-input bg-background text-foreground text-xs font-semibold focus-visible:ring-1 focus-visible:ring-ring outline-none appearance-none">
                        <option value="">All Movement Types</option>
                        <option value="sale_deduction">Sales Deduction (Out)</option>
                        <option value="purchase_receipt">Purchase Receipt (In)</option>
                        <option value="waste">Waste / Damaged (Out)</option>
                        <option value="adjustment">Manual Adjustment</option>
                        <option value="restore_compensation">Order Cancellation (In)</option>
                    </select>
                    <div class="absolute inset-y-0 right-0 flex items-center px-2 pointer-events-none text-muted-foreground">
                        <span class="material-symbols-rounded text-[20px]">keyboard_arrow_down</span>
                    </div>
                </div>
            @endif

            <div class="flex items-center gap-1.5 text-xs text-muted-foreground">
                <input type="date"
                       wire:model.live="startDate"
                       aria-label="Start Date"
                       class="h-9 px-2.5 rounded-medium border border-input bg-background text-foreground text-xs font-semibold focus-visible:ring-1 focus-visible:ring-ring outline-none font-sans">
                <span>-</span>
                <input type="date"
                       wire:model.live="endDate"
                       aria-label="End Date"
                       class="h-9 px-2.5 rounded-medium border border-input bg-background text-foreground text-xs font-semibold focus-visible:ring-1 focus-visible:ring-ring outline-none font-sans">
                @if($startDate !== '' || $endDate !== '')
                    <button type="button"
                            wire:click="clearDates"
                            class="h-9 px-2.5 rounded-medium border border-border bg-secondary text-foreground text-xs font-semibold hover:bg-accent transition-colors">
                        All
                    </button>
                @endif
            </div>
        </x-slot:filters>
    </x-erp.filter-bar>

    <x-erp.data-table
        loading-target="ledgerMode, product_id, ingredient_id, type, startDate, endDate, clearDates"
        :is-empty="$movements->isEmpty()"
        empty-title="No Movement History"
        empty-description="Stock movement history will appear automatically when transactions, goods receipts, or adjustments occur."
        empty-icon="history"
        :colspan="5"
    >
                <x-slot:head>
                    <th scope="col" class="h-8 px-3 py-2 text-[10.5px] uppercase tracking-wider text-xs font-semibold text-muted-foreground uppercase tracking-wider">Timestamp</th>
                    <th scope="col" class="h-8 px-3 py-2 text-[10.5px] uppercase tracking-wider text-xs font-semibold text-muted-foreground uppercase tracking-wider">{{ $ledgerMode === 'products' ? 'Product SKU' : 'Raw Material' }}</th>
                    <th scope="col" class="h-8 px-3 py-2 text-[10.5px] uppercase tracking-wider text-xs font-semibold text-muted-foreground uppercase tracking-wider">Type</th>
                    <th scope="col" class="h-8 px-3 py-2 text-[10.5px] uppercase tracking-wider text-xs font-semibold text-muted-foreground uppercase tracking-wider text-right font-sans tabular-nums numeric">Quantity</th>
                    <th scope="col" class="h-8 px-3 py-2 text-[10.5px] uppercase tracking-wider text-xs font-semibold text-muted-foreground uppercase tracking-wider">Reason / Notes</th>
                </x-slot:head>
                    @foreach ($movements as $movement)
                        <tr wire:key="movement-{{ $ledgerMode }}-{{ $movement->id ?? $loop->index }}" class="hover:bg-secondary transition-colors duration-150">
                            <td class="px-3 py-2 text-[12px] whitespace-nowrap">
                                <div class="text-sm text-foreground">{{ $movement->created_at?->format('d M Y') ?? '-' }}</div>
                                <div class="text-xs text-muted-foreground">{{ $movement->created_at?->format('H:i') ?? '' }}</div>
                            </td>
                            <td class="px-3 py-2 text-[12px] whitespace-nowrap">
                                @if($ledgerMode === 'products')
                                    <span class="text-sm font-semibold text-foreground">{{ $movement->product->product_name ?? '-' }}</span>
                                    @if($movement->product?->product_code)
                                        <span class="block text-[11px] text-muted-foreground">{{ $movement->product->product_code }}</span>
                                    @endif
                                @else
                                    <span class="text-sm font-semibold text-foreground">{{ $movement->ingredient->name ?? '-' }}</span>
                                @endif
                            </td>
                            <td class="px-3 py-2 text-[12px] whitespace-nowrap">
                                @php
                                    $typeVal = $movement->type instanceof \BackedEnum ? $movement->type->value : $movement->type;
                                    $typeStr = match($typeVal) {
                                        'sale_deduction' => 'Sales Deduction',
                                        'purchase_receipt' => 'Purchase Receipt',
                                        'goods_receipt' => 'Goods Receipt',
                                        'goods_receipt_reversal' => 'Goods Receipt Reversal',
                                        'transfer_in' => 'Transfer In',
                                        'transfer_out' => 'Transfer Out',
                                        'adjustment_in' => 'Adjustment In',
                                        'adjustment_out' => 'Adjustment Out',
                                        'opname_adjustment' => 'Opname Adjustment',
                                        'supplier_return_out' => 'Supplier Return',
                                        'waste' => 'Waste / Damaged',
                                        'adjustment' => 'Manual Adjustment',
                                        'restore_compensation' => 'Order Reversal',
                                        default => ucwords(str_replace('_', ' ', (string) $typeVal))
                                    };
                                @endphp
                                <span class="text-xs text-muted-foreground font-medium">
                                    {{ $typeStr }}
                                </span>
                            </td>
                            <td class="px-3 py-2 text-[12px] whitespace-nowrap text-right tabular-nums">
                                @if($movement->quantity > 0)
                                    <span class="text-sm font-semibold text-positive">+{{ $ledgerMode === 'products' ? number_format((float) $movement->quantity, 0) : number_format((float) $movement->quantity, 2).' '.($movement->ingredient->unit ?? '') }}</span>
                                @else
                                    <span class="text-sm font-semibold text-destructive">{{ $ledgerMode === 'products' ? number_format((float) $movement->quantity, 0) : number_format((float) $movement->quantity, 2).' '.($movement->ingredient->unit ?? '') }}</span>
                                @endif
                            </td>
                            <td class="px-3 py-2 text-[12px]">
                                <span class="text-sm text-muted-foreground truncate max-w-xs block" title="{{ $movement->reason }}">
                                    {{ $movement->reason ?: '-' }}
                                </span>
                            </td>
                        </tr>
                    @endforeach
                    @if($movements->hasPages())
                        <x-slot:pagination>
                            {{ $movements->links() }}
                        </x-slot:pagination>
                    @endif
            </x-erp.data-table>
</div>