<x-app-layout>
    <x-slot name="header">
        <h2 class="font-bold text-xl text-foreground leading-tight">
            {{ __('Cashier Shift') }}
        </h2>
    </x-slot>

    <div class="py-8">
        <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-erp.module-sub-nav module="pos-ops" />
            <livewire:shift-manager />
        </div>
    </div>
</x-app-layout>
