<x-app-layout>
    <x-erp.module-sub-nav module="pos-ops" />
    <x-slot name="header">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4" data-gsap="page-enter">
            <div>
                <div class="flex items-center gap-2.5">
                    <h2 class="font-bold text-xl text-foreground tracking-tight">
                        {{ __('Order Details: ') . $order->order_code }}
                    </h2>
                    @php
                        $statusVal = $order->order_status->value ?? (string) $order->order_status;
                        $statusDot = match($statusVal) {
                            'paid', 'completed' => 'bg-success',
                            'pending' => 'bg-warning',
                            'void', 'cancelled' => 'bg-destructive',
                            default => 'bg-neutral'
                        };
                    @endphp
                    <span class="inline-flex items-center gap-1.5 text-xs text-foreground font-medium">
                        <span class="w-1.5 h-1.5 rounded-full {{ $statusDot }}"></span>
                        {{ ucfirst($statusVal) }}
                    </span>
                </div>
                <p class="text-xs text-muted-foreground mt-1">
                    {{ $order->created_at->format('d M Y, H:i') }} WIB &bull; Cashier: {{ $order->user->name ?? 'POS Cashier' }}
                </p>
            </div>

            <div class="flex items-center gap-2">
                @if ($order->control_transferred_at !== null)
                    <span class="text-xs text-muted-foreground tabular-nums">Diserahkan · {{ $order->business_date?->format('d M Y') }}</span>
                @else
                    @can('confirmHandover', $order)
                        <form method="POST" action="{{ route('orders.confirm-handover', $order->order_code) }}">
                            @csrf
                            <x-ui.button type="submit" variant="outline" class="min-h-11 text-xs">Konfirmasi serah terima</x-ui.button>
                        </form>
                    @endcan
                @endif
                @if (in_array($statusVal, ['paid', 'completed'], true))
                    <a href="{{ route('transaction.receipt', $order->order_code) }}" target="_blank" rel="noopener noreferrer">
                        <x-ui.button variant="primary" class="h-9 text-xs" x-on:click="window.erpMotion?.pulseHighlight($el)">
                            <span class="material-symbols-rounded text-[16px]">print</span>
                            <span>{{ ($order->print_count ?? 0) > 0 ? __('Reprint (#') . (($order->print_count ?? 0) + 1) . ')' : __('Print Receipt') }}</span>
                        </x-ui.button>
                    </a>
                @endif
                <a href="{{ route('orders.index') }}" wire:navigate>
                    <x-ui.button variant="outline" class="h-9 text-xs">
                        <span class="material-symbols-rounded text-[16px]">arrow_back</span>
                        <span>{{ __('Back') }}</span>
                    </x-ui.button>
                </a>
            </div>
        </div>
    </x-slot>

    <div class="py-6" data-gsap="page-enter">
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            <div class="card-surface p-6 rounded-xl border border-border space-y-6">
                <div class="flex justify-between items-center border-b border-border pb-4">
                    <div>
                        <span class="text-[11px] text-muted-foreground uppercase tracking-wider font-semibold">{{ __('Order Code') }}</span>
                        <p class="text-lg font-bold text-foreground font-sans">{{ $order->order_code }}</p>
                        <p class="text-xs text-muted-foreground">{{ $order->created_at->format('d M Y, H:i') }} WIB</p>
                    </div>
                    <div class="flex items-center gap-2">
                        <span class="inline-flex items-center gap-1.5 text-xs text-foreground font-medium">
                            <span class="w-1.5 h-1.5 rounded-full {{ $statusDot }}"></span>
                            {{ ucfirst($statusVal) }}
                        </span>
                        @if ($order->orderReturns && $order->orderReturns->isNotEmpty())
                            <span class="text-xs text-warning font-medium">
                                ({{ __('Returns Recorded:') }} {{ $order->orderReturns->count() }}x)
                            </span>
                        @endif
                    </div>
                </div>

                <div class="space-y-2.5">
                    <h3 class="font-bold text-foreground text-xs uppercase tracking-wider">{{ __('Order Items') }}</h3>
                    <div class="divide-y border-border border border-border rounded-xl overflow-hidden">
                        @foreach($order->orderItems as $item)
                            @php
                                $returnedQty = $order->orderReturns->flatMap->returnItems->where('order_item_id', $item->id)->sum('quantity_returned');
                            @endphp
                            <div class="p-3.5 flex justify-between items-center text-xs bg-card hover:bg-secondary/50 transition-colors">
                                <div>
                                    <span class="font-bold text-foreground text-sm">{{ $item->product->product_name ?? 'Product' }}</span>
                                    <span class="text-muted-foreground font-semibold"> &times; {{ $item->qty }} pcs</span>
                                    @if ($returnedQty > 0)
                                        <span class="text-warning font-semibold text-[11px] ml-1.5">
                                            (Returned: {{ $returnedQty }} pcs)
                                        </span>
                                    @endif
                                    @if($item->notes)
                                        <p class="text-muted-foreground italic text-[11px] mt-0.5">{{ $item->notes }}</p>
                                    @endif
                                </div>
                                <span class="font-bold text-foreground tabular-nums text-sm">Rp {{ number_format((float) $item->order_subtotal, 0, ',', '.') }}</span>
                            </div>
                        @endforeach
                    </div>
                </div>

                {{-- Return & Disposition History --}}
                @if ($order->orderReturns && $order->orderReturns->isNotEmpty())
                    <div class="space-y-3 pt-2">
                        <h3 class="font-bold text-warning text-xs uppercase tracking-wider">{{ __('Return & Inventory Disposition History') }}</h3>
                        <div class="space-y-2.5">
                            @foreach ($order->orderReturns as $ret)
                                <div wire:key="return-history-{{ $ret->id }}" class="bg-warning-muted/60 border border-warning rounded-xl p-4 text-xs space-y-2">
                                    <div class="flex justify-between items-center font-bold text-warning border-b border-warning pb-2">
                                        <div class="flex items-center gap-2">
                                            <span class="font-sans text-sm">{{ $ret->return_number }}</span>
                                            <span class="text-xs text-muted-foreground font-medium">({{ $ret->return_type }})</span>
                                        </div>
                                        <span class="text-muted-foreground font-normal">{{ $ret->created_at->format('d/m/Y H:i') }}</span>
                                    </div>
                                    <p class="text-muted-foreground"><strong class="text-foreground">{{ __('Reason:') }}</strong> {{ $ret->reason }}</p>
                                    <p class="tabular-nums text-foreground">Diskon dibalik: Rp {{ number_format($ret->discount_reversed, 2, ',', '.') }}</p>
                                    <div class="space-y-1.5 pt-1">
                                        @foreach ($ret->returnItems as $retItem)
                                            <div wire:key="returned-line-{{ $retItem->id }}" class="flex justify-between items-center bg-card p-2 rounded-lg border border-warning">
                                                <span class="font-medium">{{ $retItem->quantity_returned }}× {{ $retItem->orderItem->product->product_name ?? 'Item' }}</span>
                                                <div class="flex items-center gap-2">
                                                    <span class="text-xs text-muted-foreground font-medium">({{ $retItem->disposition }})</span>
                                                    <span class="font-bold tabular-nums">Bruto Rp {{ number_format($retItem->line_writeoff_or_refund_amount, 2, ',', '.') }}</span>
                                                </div>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif

                {{-- Payment Refunds History --}}
                @if ($order->paymentRefunds && $order->paymentRefunds->isNotEmpty())
                    <div class="space-y-3 pt-2">
                        <h3 class="font-bold text-destructive text-xs uppercase tracking-wider">{{ __('Payment Refund History') }}</h3>
                        <div class="space-y-2">
                            @foreach ($order->paymentRefunds as $refund)
                                <div class="bg-destructive-muted/50 border border-destructive rounded-xl p-3.5 text-xs space-y-1.5">
                                    <div class="flex justify-between items-center">
                                        <span class="font-sans font-bold text-destructive">{{ $refund->refund_number }}</span>
                                        <span class="font-bold text-destructive tabular-nums text-sm">Rp {{ number_format($refund->amount, 0, ',', '.') }}</span>
                                    </div>
                                    <div class="grid grid-cols-2 gap-2 text-muted-foreground text-[11px]">
                                        <div>Method: <strong class="text-foreground uppercase">{{ $refund->refund_method }}</strong></div>
                                        <div>Status: <strong class="text-positive uppercase">{{ $refund->financial_status }}</strong></div>
                                        @if ($refund->is_method_override)
                                            <div class="col-span-2 text-destructive font-medium">Cash Exception: {{ $refund->method_override_reason ?? 'Supervisor Approved' }}</div>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif

                <div class="border-t border-border pt-4 space-y-1.5 text-xs">
                    <div class="flex justify-between text-muted-foreground">
                        <span>{{ __('Subtotal') }}</span>
                        <span class="tabular-nums font-semibold">Rp {{ number_format((float) $order->subtotal_amount, 0, ',', '.') }}</span>
                    </div>
                    @if ($order->discount_amount > 0)
                        <div class="flex justify-between text-destructive font-semibold">
                            <span>{{ __('Discount') }}</span>
                            <span class="tabular-nums">- Rp {{ number_format((float) $order->discount_amount, 0, ',', '.') }}</span>
                        </div>
                    @endif
                    <div class="flex justify-between text-muted-foreground">
                        <span>{{ __('Tax') }}</span>
                        <span class="tabular-nums font-semibold">Rp {{ number_format((float) $order->tax_amount, 0, ',', '.') }}</span>
                    </div>
                    @if ($order->service_charge_amount > 0)
                        <div class="flex justify-between text-muted-foreground">
                            <span>{{ __('Service Charge') }}</span>
                            <span class="tabular-nums font-semibold">Rp {{ number_format((float) $order->service_charge_amount, 0, ',', '.') }}</span>
                        </div>
                    @endif
                    <div class="flex justify-between text-base font-bold text-foreground pt-2.5 border-t border-border">
                        <span>{{ __('Total Amount') }}</span>
                        <span class="tabular-nums">Rp {{ number_format((float) $order->order_amount, 0, ',', '.') }}</span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
