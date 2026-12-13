<div class="py-6 max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
    <x-erp.module-sub-nav module="organization" />

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <h1 class="text-[18px] leading-tight font-bold text-foreground tracking-tight">
                SaaS Subscription & Quota Portal
            </h1>
            <p class="text-sm text-muted-foreground mt-1">
                Overview of active subscription tier, resource quota utilization, and plan entitlements.
            </p>
        </div>
        <div class="flex items-center gap-2">
            <button wire:click="$set('isUpgradeModalOpen', true)"
                class="inline-flex items-center gap-2 px-4 py-2 bg-primary hover:bg-primary/90 text-primary-foreground text-sm font-semibold rounded-xl shadow-sm transition-colors">
                <span class="material-symbols-rounded text-[20px]">upgrade</span>
                Upgrade Plan
            </button>
        </div>
    </div>

    @if (session()->has('message'))
        <div class="p-4 bg-positive border border-positive/30 rounded-xl flex items-center gap-3 text-positive text-sm font-medium">
            <span class="material-symbols-rounded text-positive text-[20px]">check_circle</span>
            {{ session('message') }}
        </div>
    @endif

    @if ($pendingUpgradeRequest)
        <div class="p-4 bg-warning border border-warning/30 rounded-2xl flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 text-warning text-sm font-medium">
            <div class="flex items-center gap-3">
                <span class="material-symbols-rounded text-warning text-[24px]">hourglass_top</span>
                <div>
                    <p class="font-bold">Permintaan Upgrade Paket Sedang Diproses</p>
                    <p class="text-xs text-muted-foreground mt-0.5">
                        Anda telah mengajukan permohonan upgrade ke paket <span class="font-semibold text-foreground">{{ $pendingUpgradeRequest->plan?->name }}</span>. Tim representatif kami sedang meninjau permintaan Anda.
                    </p>
                </div>
            </div>
            <span class="inline-flex self-start sm:self-auto px-2.5 py-1 text-xs font-bold rounded-lg bg-warning text-warning uppercase tracking-wide">
                {{ $pendingUpgradeRequest->status }}
            </span>
        </div>
    @endif

    <!-- Active Plan Summary Card -->
    <div class="bg-card rounded-2xl border border-border p-6 shadow-sm space-y-4">
        <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4">
            <div>
                <span class="text-xs font-semibold uppercase tracking-wider text-primary">Active Plan</span>
                <h2 class="text-[18px] font-semibold tracking-tight text-foreground">{{ $activePlan?->name ?? 'Starter Tier' }}</h2>
                <p class="text-xs text-muted-foreground mt-0.5">Billing Status: <span class="font-semibold text-positive uppercase">{{ $subscription?->status ?? 'ACTIVE' }}</span></p>
            </div>
            <div class="text-right">
                <span class="text-xs text-muted-foreground">Monthly Fee</span>
                <p class="text-xl font-bold text-foreground">Rp {{ number_format((float) ($activePlan?->price ?? 0), 0, ',', '.') }}<span class="text-xs text-muted-foreground font-normal"> / mo</span></p>
            </div>
        </div>
    </div>

    <!-- Usage Quota Meters Grid -->
    <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
        @foreach ([
            ['Physical Stores', 'storefront', $storeUsage, 'Outlets & physical operational branches.'],
            ['POS Registers', 'point_of_sale', $deviceUsage, 'Highest register count in any outlet; limit applies per outlet.'],
            ['Staff & Users', 'group', $userUsage, 'Existing user accounts against the staff invitation limit. Pending invitations are not user accounts.'],
        ] as [$label, $icon, $usage, $description])
            @php
                $limit = $usage['limit'];
                $used = $usage['used'];
                $unlimited = $limit === PHP_INT_MAX;
            @endphp
            <div class="bg-card rounded-2xl border border-border p-5 shadow-sm space-y-3">
                <div class="flex flex-wrap justify-between items-center gap-2">
                    <span class="text-sm font-semibold text-foreground flex items-center gap-2">
                        <span class="material-symbols-rounded text-primary text-xl" aria-hidden="true">{{ $icon }}</span>
                        {{ $label }}
                    </span>
                    <span class="text-xs font-bold text-foreground tabular-nums">{{ $used }} / {{ $unlimited ? 'Unlimited' : $limit }}</span>
                </div>
                @if (!$unlimited && $limit > 0)
                    <meter aria-label="{{ $label }}" aria-valuetext="{{ $used }} used out of {{ $limit }}"
                        min="0" max="{{ $limit }}" value="{{ min($used, $limit) }}" class="block h-2.5 w-full accent-primary">
                    </meter>
                @endif
                <p class="text-xs text-muted-foreground">{{ $description }}</p>
            </div>
        @endforeach
    </div>

    <!-- Upgrade Modal -->
    @if ($isUpgradeModalOpen)
        <x-ui.modal wire:model="isUpgradeModalOpen" title="Upgrade Subscription Tier" maxWidth="lg" onClose="$wire.set('isUpgradeModalOpen', false)">
            <div class="space-y-4">
                <div>
                    <label class="block text-xs font-semibold text-foreground mb-2">Billing Cycle</label>
                    <div class="grid grid-cols-2 gap-2">
                        <button type="button" wire:click="$set('billingCycle', 'monthly')"
                            class="px-3 py-2 rounded-xl border text-xs font-semibold transition-all {{ $billingCycle === 'monthly' ? 'border-primary bg-primary/10 text-foreground ring-2 ring-primary/20' : 'border-border bg-card text-muted-foreground hover:text-foreground' }}">
                            Monthly
                        </button>
                        <button type="button" wire:click="$set('billingCycle', 'annual')"
                            class="px-3 py-2 rounded-xl border text-xs font-semibold transition-all {{ $billingCycle === 'annual' ? 'border-primary bg-primary/10 text-foreground ring-2 ring-primary/20' : 'border-border bg-card text-muted-foreground hover:text-foreground' }}">
                            Annual (12 Months)
                        </button>
                    </div>
                </div>

                <div class="space-y-3">
                    <label class="block text-xs font-semibold text-foreground">Select Target Tier</label>
                    @foreach ($allPlans as $plan)
                        <button type="button" wire:key="plan-{{ $plan->id ?? $loop->index }}" wire:click="$set('selectedPlanId', {{ $plan->id }})"
                            aria-pressed="{{ $selectedPlanId === $plan->id ? 'true' : 'false' }}"
                            class="w-full p-4 text-left rounded-xl border cursor-pointer transition-all focus-visible:ring-2 focus-visible:ring-ring {{ $selectedPlanId === $plan->id ? 'border-primary bg-primary/5 ring-2 ring-primary/20' : 'border-border bg-card hover:border-primary/50' }}">
                            <span class="flex justify-between items-center">
                                <span>
                                    <span class="block font-bold text-foreground text-sm">{{ $plan->name }}</span>
                                    <span class="block text-xs text-muted-foreground">{{ $plan->description ?? 'Enterprise-grade features' }}</span>
                                </span>
                                <span class="text-sm font-bold text-foreground">Rp {{ number_format((float) $plan->price, 0, ',', '.') }}/mo</span>
                            </span>
                        </button>
                    @endforeach
                </div>
            </div>

            <x-slot:footer>
                <div class="flex flex-col sm:flex-row justify-between items-center gap-3 w-full">
                    <button type="button" wire:click="requestPlanUpgrade" class="text-xs text-muted-foreground hover:text-foreground underline transition-colors">
                        Request Sales Assist
                    </button>
                    <div class="flex items-center gap-2">
                        <button type="button" wire:click="$set('isUpgradeModalOpen', false)" class="px-4 py-2 text-muted-foreground hover:text-foreground rounded-xl text-sm font-medium transition-colors">
                            Cancel
                        </button>
                        <button type="button" wire:click="initiatePaymentUpgrade" wire:loading.attr="disabled" wire:target="initiatePaymentUpgrade"
                            class="px-4 py-2 bg-primary text-primary-foreground rounded-xl text-sm font-semibold hover:bg-primary/90 transition-colors shadow-xs disabled:opacity-50">
                            Proceed to Payment
                        </button>
                    </div>
                </div>
            </x-slot:footer>
        </x-ui.modal>
    @endif
</div>
