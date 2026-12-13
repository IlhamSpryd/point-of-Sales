<div x-show="drawerError" x-cloak class="space-y-2">
    <p role="status" class="text-sm text-destructive" x-text="drawerError"></p>
    <button type="button" @click="retryDrawer?.()" class="min-h-11 text-sm font-medium text-primary underline focus-visible:ring-2 focus-visible:ring-ring">
        Coba lagi
    </button>
</div>
