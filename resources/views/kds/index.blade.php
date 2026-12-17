<!DOCTYPE html>
<html lang="en" data-theme="kds-dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>KDS - Apeiron System</title>

    <!-- Self-Hosted Fonts Preload (Offline Resilience for Kitchen TV Display) -->
    <link rel="preload" href="{{ asset('fonts/plus-jakarta-sans.woff2') }}" as="font" type="font/woff2" crossorigin>
    <link rel="preload" href="{{ asset('fonts/material-symbols-rounded.woff2') }}" as="font" type="font/woff2" crossorigin>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    
    <!-- Livewire Styles untuk standalone KDS -->
    @livewireStyles
</head>
<body class="bg-card font-sans antialiased text-foreground p-4 lg:p-8 h-screen overflow-hidden flex flex-col">
    
    <!-- KDS Header / Nav -->
    <header class="flex flex-wrap items-center justify-between gap-3 mb-6 shrink-0">
        <div class="flex items-center gap-4">
            <a href="{{ route('home') }}" aria-label="Kembali ke beranda" class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-secondary border border-border shadow-sm hover:bg-card transition-colors" wire:navigate>
                <span class="material-symbols-rounded text-[20px]" aria-hidden="true">arrow_back</span>
            </a>
            <div>
                <h1 class="text-[18px] leading-tight font-bold tracking-tight leading-none">Kitchen Display</h1>
                <p class="text-sm font-medium text-muted-foreground mt-1">Real-time Kitchen Status</p>
            </div>
        </div>
        
        <div class="flex items-center gap-3">
            <div
                x-data="{
                    state: navigator.onLine ? (window.Echo?.connector?.pusher?.connection?.state === 'connected' ? 'connected' : (window.Echo ? 'reconnecting' : 'polling')) : 'offline',
                    get label() {
                        if (this.state === 'connected') return 'Connected';
                        if (this.state === 'reconnecting') return 'Reconnecting';
                        if (this.state === 'polling') return 'Polling (30s)';
                        return 'Offline';
                    },
                    get dotClass() {
                        if (this.state === 'connected') return 'bg-positive animate-pulse';
                        if (this.state === 'reconnecting') return 'bg-warning animate-pulse';
                        if (this.state === 'polling') return 'bg-info';
                        return 'bg-destructive';
                    },
                    syncBrowserConnectivity() {
                        if (!navigator.onLine) {
                            this.state = 'offline';
                        } else if (!window.Echo) {
                            this.state = 'polling';
                        } else {
                            const raw = window.Echo?.connector?.pusher?.connection?.state;
                            if (raw === 'connected') this.state = 'connected';
                            else if (raw === 'connecting' || raw === 'initialized') this.state = 'reconnecting';
                            else this.state = 'offline';
                        }
                    }
                }"
                @online.window="syncBrowserConnectivity()"
                @offline.window="state = 'offline'"
                @kds-echo-status.window="if ($event.detail?.state) state = $event.detail.state"
                data-testid="kds-connection-badge"
                :data-connection-state="state"
                role="status"
                aria-live="polite"
                class="hidden md:flex items-center gap-2 px-3 py-1.5 bg-secondary border border-border rounded-lg shadow-sm text-sm font-bold"
            >
                <span class="w-2 h-2 rounded-full" :class="dotClass" aria-hidden="true"></span>
                <span x-text="label">Polling (30s)</span>
            </div>
            <div class="px-3 py-1.5 bg-primary text-card-foreground rounded-lg text-sm font-bold tabular-nums shadow-sm">
                {{ now()->format('H:i') }}
            </div>
        </div>
    </header>

    <!-- KDS Board Container -->
    <main class="flex-1 overflow-y-auto lg:overflow-hidden min-h-0">
        {{ $slot }}
    </main>

    <!-- Livewire Scripts -->
    @livewireScripts

    @stack('scripts')
</body>
</html>
