@props([
    'id' => null,
    'options' => [],
    'option' => null,
    'height' => 'h-[220px] sm:h-[240px]',
])

@php
    $chartId = $id ?? 'chart-' . uniqid();
    $finalOptions = !empty($options) ? $options : ($option ?? []);
@endphp

<div
    {{ $attributes->merge(['class' => 'relative w-full overflow-hidden']) }}
    x-data="erpChart({ chartId: @js($chartId), options: @js($finalOptions) })"
    wire:ignore
>
    <div x-show="chartError" x-cloak class="flex flex-wrap items-center gap-2 py-2">
        <p role="status" class="text-sm text-destructive">Grafik tidak dapat dimuat.</p>
        <button type="button" @click="retryChart()" class="min-h-11 px-3 text-sm font-medium text-primary focus-visible:ring-2 focus-visible:ring-ring">
            Coba lagi
        </button>
    </div>
    <div
        x-ref="container"
        x-show="!chartError"
        :aria-busy="loading"
        id="{{ $chartId }}"
        class="w-full {{ $height }}"
    ></div>
</div>
