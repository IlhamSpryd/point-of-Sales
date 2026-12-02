<div class="space-y-6" data-gsap="page-enter">
    @include('customers.partials.sub-nav')

    <!-- Page Header -->
    <x-erp.page-header
        title="Loyalty & Value Instruments"
        description="Manage promotional campaign vouchers, PIN-encrypted gift cards, and customer store credit balances.">
        <x-slot:breadcrumbs>
            <x-ui.breadcrumbs.item href="{{ route('customers.index') }}">Dashboard</x-ui.breadcrumbs.item>
            <x-ui.breadcrumbs.item href="{{ route('customers.index') }}">Customers</x-ui.breadcrumbs.item>
            <x-ui.breadcrumbs.item active>Loyalty & Value Instruments</x-ui.breadcrumbs.item>
        </x-slot:breadcrumbs>

        <x-slot:actions>
            <x-ui.button variant="secondary" href="{{ route('customers.index') }}" class="gap-2">
                <span class="material-symbols-rounded text-base">contacts</span>
                Customer Directory
            </x-ui.button>
            @if ($activeTab === 'vouchers')
                <x-ui.button variant="primary" wire:click="$set('showVoucherModal', true)" class="gap-2">
                    <span class="material-symbols-rounded text-base">confirmation_number</span>
                    Create Voucher
                </x-ui.button>
            @elseif ($activeTab === 'gift_cards')
                <x-ui.button variant="primary" wire:click="$set('showGiftCardModal', true)" class="gap-2">
                    <span class="material-symbols-rounded text-base">card_giftcard</span>
                    Issue Gift Card
                </x-ui.button>
            @elseif ($activeTab === 'store_credits')
                <x-ui.button variant="primary" wire:click="$set('showStoreCreditModal', true)" class="gap-2">
                    <span class="material-symbols-rounded text-base">account_balance_wallet</span>
                    Deposit Store Credit
                </x-ui.button>
            @endif
        </x-slot:actions>
    </x-erp.page-header>

    <!-- Flash Messages -->
    @if (session()->has('message'))
        <x-ui.alert type="success" title="Success" class="rounded-2xl">
            {{ session('message') }}
        </x-ui.alert>
    @endif

    @if (session()->has('error'))
        <x-ui.alert type="danger" title="Error Encountered" class="rounded-2xl">
            {{ session('error') }}
        </x-ui.alert>
    @endif

    <!-- Tabs Navigation -->
    <div class="flex items-center border-b border-border gap-6">
        <button wire:click="$set('activeTab', 'vouchers')" class="pb-3 text-sm font-semibold border-b-2 transition flex items-center gap-2 {{ $activeTab === 'vouchers' ? 'border-primary text-primary ' : 'border-transparent text-muted-foreground hover:text-foreground ' }}">
            <span class="material-symbols-rounded text-lg">confirmation_number</span>
            Promo Vouchers
        </button>
        <button wire:click="$set('activeTab', 'gift_cards')" class="pb-3 text-sm font-semibold border-b-2 transition flex items-center gap-2 {{ $activeTab === 'gift_cards' ? 'border-primary text-primary ' : 'border-transparent text-muted-foreground hover:text-foreground ' }}">
            <span class="material-symbols-rounded text-lg">card_giftcard</span>
            Gift Cards
        </button>
        <button wire:click="$set('activeTab', 'store_credits')" class="pb-3 text-sm font-semibold border-b-2 transition flex items-center gap-2 {{ $activeTab === 'store_credits' ? 'border-primary text-primary ' : 'border-transparent text-muted-foreground hover:text-foreground ' }}">
            <span class="material-symbols-rounded text-lg">account_balance_wallet</span>
            Store Credit
        </button>
    </div>

    <!-- Search Toolbar -->
    <div class="card-surface p-4 rounded-2xl border border-border flex items-center justify-between gap-4">
        <div class="relative flex-1 max-w-md">
            <span class="material-symbols-rounded absolute left-3.5 top-1/2 -translate-y-1/2 text-muted-foreground text-lg">search</span>
            <input type="text" wire:model.live.debounce.300ms="search" placeholder="Search by code, name, card number, or customer..." class="w-full pl-10 pr-4 py-2 rounded-xl text-sm bg-secondary border border-border text-foreground focus:ring-2 focus:ring-ring/20 focus:outline-hidden">
        </div>
    </div>

    <!-- Tab 1: Vouchers -->
    @if ($activeTab === 'vouchers')
        {{-- Enterprise Pricing Engine Guidance --}}
        <div class="p-4 rounded-2xl border border-border bg-muted/40 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4">
            <div>
                <h5 class="text-sm font-semibold text-foreground">Manajemen Kampanye Voucher & Promosi (Modul Pricing)</h5>
                <p class="text-xs text-muted-foreground mt-0.5 leading-relaxed">
                    Konfigurasi kuota penukaran, kuota per pelanggan, masa aktif berulang, dan aturan otomatisasi promosi dikelola secara terpusat pada Modul 04 Pricing & Promotions.
                </p>
            </div>
            <a href="{{ route('pricing.vouchers.index') }}" wire:navigate class="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold rounded-xl bg-background border border-border hover:bg-muted text-foreground transition-colors shrink-0 shadow-xs">
                <span>Buka Master Vouchers</span>
                <span class="material-symbols-rounded text-sm">arrow_forward</span>
            </a>
        </div>

        <div class="card-surface rounded-2xl border border-border overflow-hidden shadow-xs">
            <div class="overflow-x-auto">
                <table class="table-standard w-full min-w-full text-left border-collapse text-sm">
                    <thead>
                        <tr class="border-b border-border bg-secondary/50 /50 text-xs font-semibold text-muted-foreground uppercase tracking-wider">
                            <th scope="col" class="h-8 px-3 py-2 text-[10.5px] uppercase tracking-wider">Code & Name</th>
                            <th scope="col" class="h-8 px-3 py-2 text-[10.5px] uppercase tracking-wider">Discount Type</th>
                            <th scope="col" class="h-8 px-3 py-2 text-[10.5px] uppercase tracking-wider text-right">Discount Value</th>
                            <th scope="col" class="h-8 px-3 py-2 text-[10.5px] uppercase tracking-wider text-right">Min. Spend</th>
                            <th scope="col" class="h-8 px-3 py-2 text-[10.5px] uppercase tracking-wider">Usage</th>
                            <th scope="col" class="h-8 px-3 py-2 text-[10.5px] uppercase tracking-wider">Validity</th>
                            <th scope="col" class="h-8 px-3 py-2 text-[10.5px] uppercase tracking-wider text-center">Status</th>
                            <th scope="col" class="h-8 px-3 py-2 text-[10.5px] uppercase tracking-wider text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @forelse ($vouchers as $voucher)
                            <tr class="hover:bg-secondary/50 transition">
                                <td class="px-3 py-2 text-[12px]">
                                    <div class="font-bold text-foreground flex items-center gap-2 font-sans">
                                        <span class="text-xs font-mono font-bold text-foreground">{{ $voucher->voucher_code }}</span>
                                    </div>
                                    <div class="text-xs text-muted-foreground mt-1">{{ $voucher->name }}</div>
                                </td>
                                <td class="px-3 py-2 text-[12px]">
                                    <span class="text-xs text-muted-foreground font-medium">
                                        {{ $voucher->discount_type->value === 'PERCENTAGE' ? 'Percentage (%)' : 'Fixed Amount (Rp)' }}
                                    </span>
                                </td>
                                <td class="px-3 py-2 text-[12px] font-semibold text-right text-foreground font-sans tabular-nums">
                                    @if ($voucher->discount_type->value === 'PERCENTAGE')
                                        {{ number_format((float) $voucher->discount_value, 0) }}%
                                        @if ($voucher->max_discount_amount)
                                            <span class="block text-[11px] text-muted-foreground font-normal">Max. Rp {{ number_format((float) $voucher->max_discount_amount, 2, ',', '.') }}</span>
                                        @endif
                                    @else
                                        Rp {{ number_format((float) $voucher->discount_value, 2, ',', '.') }}
                                    @endif
                                </td>
                                <td class="px-3 py-2 text-[12px] text-right text-foreground font-sans tabular-nums">
                                    Rp {{ number_format((float) $voucher->min_order_amount, 2, ',', '.') }}
                                </td>
                                <td class="px-3 py-2 text-[12px]">
                                    <div class="text-xs font-medium text-foreground">
                                        {{ $voucher->times_used }} / {{ $voucher->max_uses_global ?? '∞' }}
                                    </div>
                                </td>
                                <td class="px-3 py-2 text-[12px] text-xs text-muted-foreground">
                                    @if ($voucher->valid_until)
                                        Until {{ \Carbon\Carbon::parse($voucher->valid_until)->format('d M Y') }}
                                    @else
                                        No Expiry
                                    @endif
                                </td>
                                <td class="px-3 py-2 text-[12px]">
                                    <span class="inline-flex items-center gap-1.5 text-xs text-foreground font-medium">
                                        <span class="w-1.5 h-1.5 rounded-full {{ $voucher->is_active ? 'bg-success' : 'bg-neutral' }}"></span>
                                        {{ $voucher->is_active ? 'Active' : 'Inactive' }}
                                    </span>
                                </td>
                                <td class="px-3 py-2 text-[12px] text-right whitespace-nowrap">
                                    <x-ui.table-actions>
                                        @if ($voucher->is_active)
                                            <x-ui.table-action-item icon="pause_circle" variant="destructive" wire:click="deactivateVoucher({{ $voucher->id }})" wire:confirm="Deactivate this voucher?">
                                                Deactivate Voucher
                                            </x-ui.table-action-item>
                                        @else
                                            <x-ui.table-action-item icon="play_circle" wire:click="activateVoucher({{ $voucher->id }})" wire:confirm="Activate this voucher?">
                                                Activate Voucher
                                            </x-ui.table-action-item>
                                        @endif
                                    </x-ui.table-actions>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="8" class="px-6 py-10 text-center text-muted-foreground">
                                    No promotional vouchers registered.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($vouchers->hasPages())
                <div class="p-4 border-t border-border">
                    {{ $vouchers->links() }}
                </div>
            @endif
        </div>

    <!-- Tab 2: Gift Cards -->
    @elseif ($activeTab === 'gift_cards')
        <div class="card-surface rounded-2xl border border-border overflow-hidden shadow-xs">
            <div class="overflow-x-auto">
                <table class="table-standard w-full min-w-full text-left border-collapse text-sm">
                    <thead>
                        <tr class="border-b border-border bg-secondary/50 /50 text-xs font-semibold text-muted-foreground uppercase tracking-wider">
                            <th scope="col" class="h-8 px-3 py-2 text-[10.5px] uppercase tracking-wider">Card Number</th>
                            <th scope="col" class="h-8 px-3 py-2 text-[10.5px] uppercase tracking-wider">Customer</th>
                            <th scope="col" class="h-8 px-3 py-2 text-[10.5px] uppercase tracking-wider text-right">Initial Balance</th>
                            <th scope="col" class="h-8 px-3 py-2 text-[10.5px] uppercase tracking-wider text-right">Current Balance</th>
                            <th scope="col" class="h-8 px-3 py-2 text-[10.5px] uppercase tracking-wider">Expiry Date</th>
                            <th scope="col" class="h-8 px-3 py-2 text-[10.5px] uppercase tracking-wider text-center">Status</th>
                            <th scope="col" class="h-8 px-3 py-2 text-[10.5px] uppercase tracking-wider text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @forelse ($giftCards as $card)
                            <tr class="hover:bg-secondary/50 transition">
                                <td class="px-3 py-2 text-[12px] font-sans font-bold text-foreground">
                                    {{ $card->masked_card_number }}
                                </td>
                                <td class="px-3 py-2 text-[12px]">
                                    @if ($card->customer)
                                        <div class="font-medium text-foreground">{{ $card->customer->name }}</div>
                                        <div class="text-xs text-muted-foreground font-sans">{{ $card->customer->customer_code }}</div>
                                    @else
                                        <span class="text-xs text-muted-foreground italic">Anonymous / Bearer</span>
                                    @endif
                                </td>
                                <td class="px-3 py-2 text-[12px] text-right text-muted-foreground font-sans tabular-nums">
                                    Rp {{ number_format((float) $card->initial_amount, 2, ',', '.') }}
                                </td>
                                <td class="px-3 py-2 text-[12px] text-right font-semibold text-positive font-sans tabular-nums">
                                    Rp {{ number_format((float) $card->current_balance, 2, ',', '.') }}
                                </td>
                                <td class="px-3 py-2 text-[12px] text-xs text-muted-foreground">
                                    @if ($card->expires_at)
                                        {{ \Carbon\Carbon::parse($card->expires_at)->format('d M Y') }}
                                    @else
                                        No Expiry
                                    @endif
                                </td>
                                <td class="px-3 py-2 text-[12px]">
                                    @php
                                        $gcDot = match($card->status->value) {
                                            'ACTIVE' => 'bg-success',
                                            'BLOCKED' => 'bg-destructive',
                                            default => 'bg-neutral',
                                        };
                                    @endphp
                                    <span class="inline-flex items-center gap-1.5 text-xs text-foreground font-medium">
                                        <span class="w-1.5 h-1.5 rounded-full {{ $gcDot }}"></span>
                                        {{ $card->status->value }}
                                    </span>
                                </td>
                                <td class="px-3 py-2 text-[12px] text-right whitespace-nowrap">
                                    <x-ui.table-actions>
                                        @if ($card->status->value === 'ACTIVE')
                                            <x-ui.table-action-item icon="lock" variant="destructive" wire:click="freezeGiftCard({{ $card->id }})" wire:confirm="Freeze this gift card?">
                                                Freeze Card
                                            </x-ui.table-action-item>
                                        @elseif ($card->status->value === 'BLOCKED')
                                            <x-ui.table-action-item icon="lock_open" wire:click="unfreezeGiftCard({{ $card->id }})" wire:confirm="Unfreeze this gift card?">
                                                Unfreeze Card
                                            </x-ui.table-action-item>
                                        @endif
                                    </x-ui.table-actions>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="px-6 py-10 text-center text-muted-foreground">
                                    No gift cards issued yet.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($giftCards->hasPages())
                <div class="p-4 border-t border-border">
                    {{ $giftCards->links() }}
                </div>
            @endif
        </div>

    <!-- Tab 3: Store Credits -->
    @elseif ($activeTab === 'store_credits')
        <div class="card-surface rounded-2xl border border-border overflow-hidden shadow-xs">
            <div class="overflow-x-auto">
                <table class="table-standard w-full min-w-full text-left border-collapse text-sm">
                    <thead>
                        <tr class="border-b border-border bg-secondary/50 /50 text-xs font-semibold text-muted-foreground uppercase tracking-wider">
                            <th scope="col" class="h-8 px-3 py-2 text-[10.5px] uppercase tracking-wider">Customer</th>
                            <th scope="col" class="h-8 px-3 py-2 text-[10.5px] uppercase tracking-wider text-center">Account Status</th>
                            <th scope="col" class="h-8 px-3 py-2 text-[10.5px] uppercase tracking-wider text-right">Store Credit Balance</th>
                            <th scope="col" class="h-8 px-3 py-2 text-[10.5px] uppercase tracking-wider">Last Updated</th>
                            <th scope="col" class="h-8 px-3 py-2 text-[10.5px] uppercase tracking-wider text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @forelse ($storeCredits as $sc)
                            <tr class="hover:bg-secondary/50 transition">
                                <td class="px-3 py-2 text-[12px]">
                                    <div class="font-bold text-foreground">{{ $sc->customer->name ?? '-' }}</div>
                                    <div class="text-xs text-muted-foreground font-sans">{{ $sc->customer->customer_code ?? '' }}</div>
                                </td>
                                <td class="px-3 py-2 text-[12px]">
                                    <span class="inline-flex items-center gap-1.5 text-xs text-foreground font-medium">
                                        <span class="w-1.5 h-1.5 rounded-full {{ $sc->status->value === 'ACTIVE' ? 'bg-success' : 'bg-destructive' }}"></span>
                                        {{ $sc->status->value }}
                                    </span>
                                </td>
                                <td class="px-3 py-2 text-[12px] text-right font-bold text-positive font-sans tabular-nums text-base">
                                    Rp {{ number_format((float) $sc->current_balance, 2, ',', '.') }}
                                </td>
                                <td class="px-3 py-2 text-[12px] text-xs text-muted-foreground">
                                    {{ $sc->updated_at ? $sc->updated_at->diffForHumans() : '-' }}
                                </td>
                                <td class="px-3 py-2 text-[12px] text-right whitespace-nowrap">
                                    <x-ui.table-actions>
                                        <x-ui.table-action-item icon="add" wire:click="$set('store_credit_customer_id', {{ $sc->customer_id }}); $set('showStoreCreditModal', true)">
                                            Top Up Balance
                                        </x-ui.table-action-item>
                                    </x-ui.table-actions>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="px-6 py-10 text-center text-muted-foreground">
                                    No store credit accounts registered.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($storeCredits->hasPages())
                <div class="p-4 border-t border-border">
                    {{ $storeCredits->links() }}
                </div>
            @endif
        </div>
    @endif

    <!-- MODAL: CREATE VOUCHER -->
    @if ($showVoucherModal)
    <x-ui.modal wire:model="showVoucherModal" maxWidth="lg">
        <x-slot:title>
            Create New Promotional Voucher
        </x-slot:title>

        <x-slot:content>
            <div class="space-y-4 text-sm">
                <div>
                    <x-ui.label for="voucher_code">Voucher Code *</x-ui.label>
                    <x-ui.input type="text" id="voucher_code" wire:model="voucher_code" placeholder="e.g., SAVE20" class="uppercase font-sans" />
                    @error('voucher_code') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                </div>

                <div>
                    <x-ui.label for="voucher_name">Voucher / Campaign Name *</x-ui.label>
                    <x-ui.input type="text" id="voucher_name" wire:model="voucher_name" placeholder="e.g., B2B Shopping Day Discount" />
                    @error('voucher_name') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <x-ui.label for="voucher_discount_type">Discount Type</x-ui.label>
                        <x-ui.select id="voucher_discount_type" wire:model.live="voucher_discount_type">
                            <option value="PERCENTAGE">Percentage (%)</option>
                            <option value="FIXED_AMOUNT">Fixed Amount (Rp)</option>
                        </x-ui.select>
                    </div>
                    <div>
                        <x-ui.label for="voucher_discount_value">Discount Value *</x-ui.label>
                        <x-ui.input type="number" step="0.01" id="voucher_discount_value" wire:model="voucher_discount_value" placeholder="{{ $voucher_discount_type === 'PERCENTAGE' ? '15' : '50000' }}" />
                        @error('voucher_discount_value') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <x-ui.label for="voucher_max_discount">Max Discount (Rp)</x-ui.label>
                        <x-ui.input type="number" step="0.01" id="voucher_max_discount" wire:model="voucher_max_discount" placeholder="Leave empty for unlimited" />
                    </div>
                    <div>
                        <x-ui.label for="voucher_min_order">Min. Spend (Rp)</x-ui.label>
                        <x-ui.input type="number" step="0.01" id="voucher_min_order" wire:model="voucher_min_order" />
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <x-ui.label for="voucher_max_uses">Total Usage Limit</x-ui.label>
                        <x-ui.input type="number" id="voucher_max_uses" wire:model="voucher_max_uses" />
                    </div>
                    <div>
                        <x-ui.label for="voucher_valid_until">Valid Until</x-ui.label>
                        <x-ui.input type="date" id="voucher_valid_until" wire:model="voucher_valid_until" />
                    </div>
                </div>
            </div>
        </x-slot:content>

        <x-slot:footer>
            <div class="flex items-center justify-end gap-3">
                <x-ui.button variant="secondary" wire:click="$set('showVoucherModal', false)">
                    Cancel
                </x-ui.button>
                <x-ui.button variant="primary" wire:click="createVoucher">
                    Save Voucher
                </x-ui.button>
            </div>
        </x-slot:footer>
    </x-ui.modal>
    @endif

    <!-- MODAL: ISSUE GIFT CARD -->
    @if ($showGiftCardModal)
    <x-ui.modal wire:model="showGiftCardModal" maxWidth="lg">
        <x-slot:title>
            Issue Gift Card
        </x-slot:title>

        <x-slot:content>
            <div class="space-y-4 text-sm">
                <div>
                    <x-ui.label for="gift_card_number">Card Number (Optional / Auto-generated)</x-ui.label>
                    <x-ui.input type="text" id="gift_card_number" wire:model="gift_card_number" placeholder="Leave empty to auto-generate" class="font-sans" />
                    @error('gift_card_number') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <x-ui.label for="gift_card_amount">Initial Balance (Rp) *</x-ui.label>
                        <x-ui.input type="number" step="0.01" id="gift_card_amount" wire:model="gift_card_amount" placeholder="100000" />
                        @error('gift_card_amount') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                    </div>
                    <div>
                        <x-ui.label for="gift_card_pin">Secret PIN (4-8 Digits) *</x-ui.label>
                        <x-ui.input type="password" id="gift_card_pin" wire:model="gift_card_pin" placeholder="••••" class="font-sans" />
                        @error('gift_card_pin') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                    </div>
                </div>

                <div>
                    <x-ui.label for="gift_card_customer_id">Link to Customer (Optional)</x-ui.label>
                    <x-ui.input type="text" wire:model.live.debounce.250ms="customerSearch" placeholder="Search customer name, code, or phone..." class="mb-2 text-xs" />
                    <x-ui.select id="gift_card_customer_id" wire:model="gift_card_customer_id">
                        <option value="">-- Unlinked Customer (Bearer Card) --</option>
                        @foreach ($customers as $c)
                            <option value="{{ $c->id }}">{{ $c->name }} ({{ $c->customer_code }})</option>
                        @endforeach
                    </x-ui.select>
                </div>

                <div>
                    <x-ui.label for="gift_card_expires_at">Expires At</x-ui.label>
                    <x-ui.input type="date" id="gift_card_expires_at" wire:model="gift_card_expires_at" />
                </div>
            </div>
        </x-slot:content>

        <x-slot:footer>
            <div class="flex items-center justify-end gap-3">
                <x-ui.button variant="secondary" wire:click="$set('showGiftCardModal', false)">
                    Cancel
                </x-ui.button>
                <x-ui.button variant="primary" wire:click="issueGiftCard">
                    Issue Card
                </x-ui.button>
            </div>
        </x-slot:footer>
    </x-ui.modal>
    @endif

    <!-- MODAL: DEPOSIT STORE CREDIT -->
    @if ($showStoreCreditModal)
    <x-ui.modal wire:model="showStoreCreditModal" maxWidth="lg">
        <x-slot:title>
            Deposit Store Credit Balance
        </x-slot:title>

        <x-slot:content>
            <div class="space-y-4 text-sm">
                <div>
                    <x-ui.label for="store_credit_customer_id">Select Customer *</x-ui.label>
                    <x-ui.input type="text" wire:model.live.debounce.250ms="customerSearch" placeholder="Search customer name, code, or phone..." class="mb-2 text-xs" />
                    <x-ui.select id="store_credit_customer_id" wire:model="store_credit_customer_id">
                        <option value="">-- Select Customer --</option>
                        @foreach ($customers as $c)
                            <option value="{{ $c->id }}">{{ $c->name }} ({{ $c->customer_code }})</option>
                        @endforeach
                    </x-ui.select>
                    @error('store_credit_customer_id') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                </div>

                <div>
                    <x-ui.label for="store_credit_amount">Deposit Amount (Rp) *</x-ui.label>
                    <x-ui.input type="number" step="0.01" id="store_credit_amount" wire:model="store_credit_amount" placeholder="50000" />
                    @error('store_credit_amount') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                </div>

                <div>
                    <x-ui.label for="store_credit_notes">Notes / Deposit Reason</x-ui.label>
                    <x-ui.input type="text" id="store_credit_notes" wire:model="store_credit_notes" placeholder="e.g., Loyalty bonus, cash refund, or goodwill compensation" />
                </div>
            </div>
        </x-slot:content>

        <x-slot:footer>
            <div class="flex items-center justify-end gap-3">
                <x-ui.button variant="secondary" wire:click="$set('showStoreCreditModal', false)">
                    Cancel
                </x-ui.button>
                <x-ui.button variant="primary" wire:click="issueStoreCredit">
                    Deposit Credit
                </x-ui.button>
            </div>
        </x-slot:footer>
    </x-ui.modal>
    @endif
</div>
