@php
    // Variabel dari pemanggil: $item (OrderItem), $variant ('pending' | 'brewing' | 'ready')
    $order = $item->order;
    $orderChannel = $order->order_channel ?? null;
    $orderTypeValue = $order->order_type?->value ?? (string) $order->order_type;
    $isOfdOrder = in_array($orderChannel, ['grabfood', 'gofood'], true) || in_array($orderTypeValue, ['grabfood', 'gofood'], true);
    $ofdProvider = strtoupper($orderChannel ?: ($orderTypeValue ?? 'OFD'));
    $ofdCode = $order->external_short_code ? '#' . $order->external_short_code : ($order->external_order_id ? '#' . substr($order->external_order_id, 0, 8) : '');

    $isTakeaway = $orderTypeValue === 'takeaway';
    $place = $isOfdOrder ? ($ofdProvider . ($ofdCode ? ' ' . $ofdCode : '')) : ($order->table?->table_name ?? ($isTakeaway ? 'Takeaway' : 'Cashier'));
    $options = collect($item->options ?? []);
    $showSla = $variant !== 'ready';
    $sla = $showSla ? $item->slaLevel() : 'ok';
    $isMine = (int) $item->processed_by === (int) auth()->id();
    $canOverride = in_array(auth()->user()?->role?->name, ['Owner', 'Manager'], true);
    $canProcess = in_array(auth()->user()?->role?->name, ['Owner', 'Manager', 'Barista', 'Cook'], true);
@endphp

<article wire:key="{{ $variant }}-{{ $item->id }}" data-gsap="kds-card"
         class="rounded-2xl border border-border bg-card p-4 shadow-xs transition-all duration-200 hover:shadow-md hover:border-border">

    <div class="flex items-start justify-between gap-3">
        <div class="min-w-0">
            <p class="font-sans text-[10px] 3xl:text-xs font-bold uppercase tracking-widest text-muted-foreground">{{ $order->order_code }}</p>
            <p class="mt-0.5 truncate text-base font-black text-foreground leading-tight">{{ $place }}</p>
        </div>
        <div class="flex items-center gap-1.5 shrink-0">
            @php
                $orderStatusVal = $order->order_status?->value ?? (string) $order->order_status;
                $isPaid = in_array($orderStatusVal, ['paid', 'completed'], true);
            @endphp
            <x-ui.badge :variant="$isPaid ? 'success' : 'warning'">
                {{ $isPaid ? 'PAID' : 'OPEN TAB' }}
            </x-ui.badge>
            @if ($isOfdOrder)
                <x-ui.badge variant="primary" class="font-bold">
                    {{ $ofdProvider }}{{ $ofdCode ? ' · ' . $ofdCode : '' }}
                </x-ui.badge>
            @else
                <x-ui.badge :variant="$isTakeaway ? 'primary' : 'secondary'">
                    {{ $isTakeaway ? 'Takeaway' : 'Dine-in' }}
                </x-ui.badge>
            @endif
        </div>
    </div>

    <div class="mt-2.5 flex items-baseline gap-2">
        <span class="rounded-lg border border-border bg-secondary px-2 py-0.5 text-xs font-black text-foreground tabular-nums">{{ $item->qty }}×</span>
        <span class="text-sm 3xl:text-base font-bold leading-snug text-foreground">{{ $item->product->product_name }}</span>
    </div>

    @if ($variant !== 'ready' && $options->isNotEmpty())
        <div class="mt-2 flex flex-wrap gap-1">
            @foreach ($options as $opt)
                <span class="rounded-md border border-border bg-secondary px-2 py-0.5 text-[11px] font-semibold text-muted-foreground">{{ $opt['name'] ?? $opt['modifier_name'] ?? '' }}</span>
            @endforeach
        </div>
    @endif

    @if ($variant !== 'ready' && $item->notes)
        <p class="mt-2 flex gap-1.5 rounded-xl border border-warning bg-warning-muted/60 px-3 py-1.5 text-xs font-medium text-warning">
            <span class="material-symbols-rounded text-[14px] text-warning mt-0.5">sticky_note_2</span>
            <span>{{ $item->notes }}</span>
        </p>
    @endif

    <div class="mt-3 flex flex-wrap items-center gap-2 text-xs">
        @if ($showSla)
            <x-ui.badge :variant="match($sla) {
                'critical' => 'destructive',
                'warning' => 'warning',
                default => 'secondary'
            }" class="{{ $sla === 'critical' ? 'animate-pulse' : '' }}">
                <span class="material-symbols-rounded text-[14px] mr-1">schedule</span>
                {{ $item->slaMinutesElapsed() }} min
            </x-ui.badge>
        @endif

        @if ($variant !== 'pending')
            <span class="inline-flex items-center gap-1 text-muted-foreground text-[11px]">
                <span class="material-symbols-rounded text-[14px]">person</span>
                {{ $item->processedBy->name ?? '-' }}
            </span>
        @endif

        @if ($variant === 'ready')
            <span class="inline-flex items-center gap-1 text-positive font-bold text-[11px]">
                <span class="material-symbols-rounded text-[14px]">check</span>
                {{ $item->updated_at->format('H:i') }}
            </span>
        @endif
    </div>

    @if ($variant === 'pending')
        @if ($canProcess)
            <button type="button"
                    x-data="{ submitting: false }"
                    @click.prevent="if (submitting) return; submitting = true; window.erpMotion?.pulseHighlight($el); Promise.resolve($wire.claim({{ $item->id }})).finally(() => { submitting = false; })"
                    :disabled="submitting"
                    :aria-busy="submitting ? 'true' : 'false'"
                    wire:loading.attr="disabled"
                    wire:target="claim({{ $item->id }})"
                    class="mt-3.5 flex min-h-[44px] min-w-[44px] w-full items-center justify-center rounded-xl bg-primary text-xs font-bold text-primary-foreground shadow-sm transition-all duration-200 hover:bg-primary/90 active:scale-[0.98] disabled:cursor-wait disabled:opacity-60">
                <span wire:loading.remove wire:target="claim({{ $item->id }})" x-show="!submitting" class="flex items-center gap-1.5">
                    <span class="material-symbols-rounded text-[16px]">skillet</span> Start Prep
                </span>
                <span wire:loading wire:target="claim({{ $item->id }})" x-show="submitting" x-cloak class="flex items-center gap-1.5">
                    <span class="h-3.5 w-3.5 animate-spin rounded-full border-2 border-current/30 border-t-current"></span> Processing…
                </span>
            </button>
        @endif
    @elseif ($variant === 'brewing')
        @if ($isMine || $canOverride)
            <div class="mt-3.5 flex gap-2">
                @if ($isMine)
                    <button type="button"
                            x-data="{ submitting: false }"
                            @click.prevent="if (submitting) return; submitting = true; window.erpMotion?.pulseHighlight($el); Promise.resolve($wire.markReady({{ $item->id }})).finally(() => { submitting = false; })"
                            :disabled="submitting"
                            :aria-busy="submitting ? 'true' : 'false'"
                            wire:loading.attr="disabled"
                            wire:target="markReady({{ $item->id }})"
                            class="flex min-h-[44px] min-w-[44px] flex-1 items-center justify-center rounded-xl bg-positive text-xs font-bold text-on-positive shadow-sm transition-all duration-200 hover:bg-positive active:scale-[0.98] disabled:cursor-wait disabled:opacity-60">
                        <span wire:loading.remove wire:target="markReady({{ $item->id }})" x-show="!submitting" class="flex items-center gap-1.5">
                            <span class="material-symbols-rounded text-[16px]">check_circle</span> Complete
                        </span>
                        <span wire:loading wire:target="markReady({{ $item->id }})" x-show="submitting" x-cloak class="flex items-center gap-1.5">
                            <span class="h-3.5 w-3.5 animate-spin rounded-full border-2 border-current/30 border-t-current"></span> Processing…
                        </span>
                    </button>
                @endif
                <button type="button"
                        x-data="{ submitting: false }"
                        @click.prevent="if (submitting) return; submitting = true; window.erpMotion?.pulseHighlight($el); Promise.resolve($wire.release({{ $item->id }})).finally(() => { submitting = false; })"
                        :disabled="submitting"
                        :aria-busy="submitting ? 'true' : 'false'"
                        wire:loading.attr="disabled"
                        wire:target="release({{ $item->id }})"
                        title="Release item" aria-label="Release item"
                        class="flex min-h-[44px] min-w-[44px] items-center justify-center rounded-xl border border-border bg-card text-muted-foreground shadow-sm transition-all duration-200 hover:bg-secondary active:scale-[0.98] disabled:cursor-wait disabled:opacity-60 {{ $isMine ? '' : 'flex-1 gap-1.5 text-xs font-bold' }}">
                    <span wire:loading.remove wire:target="release({{ $item->id }})" x-show="!submitting" class="flex items-center gap-1">
                        <span class="material-symbols-rounded text-[20px]">undo</span>
                        @unless ($isMine) Release @endunless
                    </span>
                    <span wire:loading wire:target="release({{ $item->id }})" x-show="submitting" x-cloak class="h-3.5 w-3.5 animate-spin rounded-full border-2 border-border border-t-foreground"></span>
                </button>
            </div>
        @else
            <p class="mt-3.5 text-center text-xs font-medium text-muted-foreground">Being prepared by {{ $item->processedBy->name ?? 'another staff' }}</p>
        @endif
    @elseif ($variant === 'ready')
        @if ($canProcess && ($isMine || $canOverride))
            <button type="button"
                    x-data="{ submitting: false }"
                    @click.prevent="if (submitting) return; submitting = true; window.erpMotion?.pulseHighlight($el); Promise.resolve($wire.recall({{ $item->id }})).finally(() => { submitting = false; })"
                    :disabled="submitting"
                    :aria-busy="submitting ? 'true' : 'false'"
                    wire:loading.attr="disabled"
                    wire:target="recall({{ $item->id }})"
                    class="mt-3.5 flex min-h-[44px] min-w-[44px] w-full items-center justify-center rounded-xl border border-border bg-card shadow-sm transition-all duration-200 hover:bg-secondary active:scale-[0.98] disabled:cursor-wait disabled:opacity-60 text-xs font-bold text-foreground">
                <span wire:loading.remove wire:target="recall({{ $item->id }})" x-show="!submitting" class="flex items-center gap-1.5">
                    <span class="material-symbols-rounded text-[20px]">undo</span> Recall to Prep
                </span>
                <span wire:loading wire:target="recall({{ $item->id }})" x-show="submitting" x-cloak class="h-3.5 w-3.5 animate-spin rounded-full border-2 border-border border-t-foreground"></span>
            </button>
        @endif
    @endif
</article>
