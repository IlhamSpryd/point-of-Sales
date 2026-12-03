@php
    $shortcuts = config('pos.shortcuts', []);
    $compact = (bool) ($compact ?? false);
@endphp

@if ($compact)
    <span class="text-xs text-muted-foreground flex items-center gap-1.5 flex-wrap">
        @foreach ($shortcuts as $shortcut)
            <span class="inline-flex items-center gap-1">
                <x-ui.kbd>{{ $shortcut['key'] }}</x-ui.kbd>
                <span>{{ $shortcut['short'] ?? $shortcut['label'] }}</span>
            </span>@if (! $loop->last)<span>&bull;</span>@endif
        @endforeach
    </span>
@else
    <div class="flex items-center gap-4 flex-wrap">
        @foreach ($shortcuts as $shortcut)
            <span class="inline-flex items-center gap-1.5">
                <x-ui.kbd>{{ $shortcut['key'] }}</x-ui.kbd>
                <span>{{ $shortcut['label'] }}</span>
            </span>
        @endforeach
    </div>
@endif

