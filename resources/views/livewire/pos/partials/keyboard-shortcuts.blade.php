{{-- BAR PINTASAN KEYBOARD POS (Single Source of Truth: config/pos.php) --}}
<div class="hidden md:flex items-center justify-between px-4 lg:px-6 py-2 bg-muted border-t border-border text-xs text-muted-foreground shrink-0 select-none">
    @include('livewire.pos.partials.shortcut-legend', ['compact' => false])

    <div class="flex items-center gap-1.5 text-muted-foreground">
        <span class="w-1.5 h-1.5 rounded-full bg-success"></span>
        <span>Cashier Mode Active</span>
    </div>
</div>
