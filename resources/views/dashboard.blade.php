<x-app-layout>
    <div x-data="dashboardNavigation" @click="follow($event)" @popstate.window="restore()"
         data-dashboard-path="{{ request()->getBaseUrl().'/dashboard' }}" class="w-full min-w-0">
        <div data-dashboard-pending x-show="pending" x-cloak role="status"
             class="sticky top-0 z-30 border-b border-border bg-card px-3 py-2 text-sm text-foreground">
            <span x-text="pending"></span>
        </div>
        <div x-show="error" x-cloak role="alert" class="mb-3 border border-destructive-border bg-destructive-muted px-3 py-2 text-sm text-destructive">
            Tampilan baru tidak dapat dimuat. Data sebelumnya masih ditampilkan.
            <button type="button" @click="retry()" class="ms-2 underline focus-visible:ring-2 focus-visible:ring-ring">Coba lagi</button>
        </div>
        @include('dashboard.partials.workspace')
    </div>
</x-app-layout>
