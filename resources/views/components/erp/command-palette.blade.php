@php
    /**
     * REGISTRY-DRIVEN COMMAND PALETTE (ADR-NAV-008)
     *
     * Lazy-loaded via /navigation/command-palette on first open (Wave 11 WS2)
     * so every HTML response avoids embedding 50KB+ inline palette JSON.
     * Visibility continues to be projected server-side by NavigationVisibilityResolver.
     */
    $fetchUrl = auth()->check() ? route('navigation.command-palette', [], false) : null;
@endphp

<x-ui.command :fetch-url="$fetchUrl" :headless="true" />
