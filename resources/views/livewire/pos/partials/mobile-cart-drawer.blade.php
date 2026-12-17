<!-- MOBILE & TABLET DRAWER / FLOATING TRIGGER -->
<div class="md:hidden" x-data="{ isMobileCartOpen: false }">
    {{-- Floating Cart Summary Bar (Tampil di mobile saat keranjang tidak kosong) --}}
    @if(count($this->cartLines) > 0)
        <div class="fixed bottom-0 inset-x-0 z-40 bg-card/95 backdrop-blur-md border-t border-border px-4 py-3 shadow-lg flex items-center justify-between gap-3 select-none">
            <div class="min-w-0">
                <span class="text-xs font-medium text-muted-foreground block">Total ({{ count($this->cartLines) }} {{ count($this->cartLines) === 1 ? 'Item' : 'Items' }})</span>
                <span class="text-base font-bold text-foreground font-sans tabular-nums">
                    Rp {{ number_format($this->totalAmount, 0, ',', '.') }}
                </span>
            </div>

            <button type="button"
                @click="$dispatch('open-drawer', 'pos-mobile-cart-drawer')"
                class="min-h-11 shrink-0 px-4 py-2.5 bg-foreground hover:opacity-90 text-background font-medium text-xs rounded-xl shadow-sm active:scale-95 transition-all flex items-center gap-2 focus-visible:ring-2 focus-visible:ring-ring">
                <span class="material-symbols-rounded text-[20px]">shopping_bag</span>
                <span>View Order</span>
                <span class="bg-secondary text-foreground text-xs px-1.5 py-0.5 rounded font-sans tabular-nums font-semibold border border-border">
                    {{ count($this->cartLines) }}
                </span>
            </button>
        </div>
    @endif

    {{-- DevDojo Drawer for Mobile/Tablet Cart --}}
    <x-ui.drawer id="pos-mobile-cart-drawer" position="right" maxWidth="md">
        <x-slot:header>
            <div class="flex items-center gap-2">
                <span class="text-base font-semibold text-foreground">Current Order</span>
                <span class="bg-foreground text-background text-xs font-sans tabular-nums px-1.5 py-0.5 rounded font-semibold">
                    {{ count($this->cartLines) }}
                </span>
            </div>
        </x-slot:header>

        <div class="flex flex-col h-full -mx-6 -my-5">
            {{-- Customer Selection in Mobile --}}
            <div class="p-3 border-b border-border bg-muted">
                @unless ($pendingOrderId)
                    <div class="relative" x-data="{ showResults: false }">
                        @if ($customerId)
                            <div class="flex items-center justify-between gap-2 bg-card rounded-lg px-3 py-2 border border-border shadow-xs">
                                <span class="flex items-center gap-1.5 text-xs font-semibold text-foreground truncate">
                                    <span class="material-symbols-rounded text-[16px] text-muted-foreground">person</span>
                                    {{ $customerName }}
                                </span>
                                <button type="button" wire:click="clearCustomer" aria-label="Remove customer from order" class="text-muted-foreground hover:text-destructive transition-colors">
                                    <span class="material-symbols-rounded text-[16px] block">close</span>
                                </button>
                            </div>
                        @else
                            <div class="relative">
                                <span class="material-symbols-rounded absolute left-3 top-1/2 -translate-y-1/2 text-[16px] text-muted-foreground pointer-events-none">person_add</span>
                                <input type="text" wire:model.live.debounce.300ms="customerSearch"
                                    x-on:focus="showResults = true" x-on:click.outside="showResults = false"
                                    placeholder="Customer (optional)..."
                                    class="w-full h-8 pl-9 pr-3 text-xs bg-card border border-border rounded-lg text-foreground placeholder-muted-foreground focus:border-foreground focus:outline-none focus:ring-1 focus:ring-ring transition-colors" />
                            </div>

                            @if (mb_strlen(trim($customerSearch)) >= 2)
                                <div x-show="showResults" x-cloak wire:loading.class="opacity-50"
                                    class="absolute z-40 mt-1 w-full bg-card rounded-xl border border-border shadow-xl overflow-hidden max-h-48 overflow-y-auto custom-scrollbar">
                                    @forelse ($this->customerResults as $c)
                                        <button type="button" wire:key="customer-mobile-{{ $c->id }}"
                                            wire:click="selectCustomer({{ $c->id }}, '{{ addslashes($c->name) }}')"
                                            x-on:click="showResults = false"
                                            class="w-full flex items-center justify-between gap-2 px-3 py-2 text-left hover:bg-muted transition-colors border-b border-border last:border-0 text-xs">
                                            <span class="font-medium text-foreground">{{ $c->name }}</span>
                                            <span class="text-xs text-muted-foreground font-sans tabular-nums">{{ $c->phone ?? '-' }}</span>
                                        </button>
                                    @empty
                                        <div class="px-3 py-2 text-xs text-muted-foreground text-center">No customers found.</div>
                                    @endforelse
                                </div>
                            @endif
                        @endif
                    </div>
                @endunless
            </div>

            {{-- Isi Cart Items & Summary --}}
            <div class="flex-1 flex flex-col overflow-hidden min-h-0 bg-card p-3">
                @include('livewire.pos.partials.cart-items')
                @include('livewire.pos.partials.cart-summary')
            </div>
        </div>
    </x-ui.drawer>
</div>
