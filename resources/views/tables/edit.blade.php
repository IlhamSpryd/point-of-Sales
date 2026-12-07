<x-app-layout>
    @php
        $resolvedStore = $activeStore ?? ($table->store_id ? \App\Modules\Organization\Models\Store::find($table->store_id) : null);
    @endphp
    <div class="space-y-6" data-gsap="page-enter">
        <x-erp.module-sub-nav module="pos-ops" />

        <x-erp.page-header
            title="Edit Table: {{ $table->table_name }}"
            description="Update table specifications, seating capacity, and self-order operational status.">
            <x-slot:breadcrumbs>
                <x-ui.breadcrumbs.item href="{{ route('orders.index') }}">Frontline Desk</x-ui.breadcrumbs.item>
                <x-ui.breadcrumbs.item href="{{ route('tables.index') }}">Table Management</x-ui.breadcrumbs.item>
                <x-ui.breadcrumbs.item active>Edit</x-ui.breadcrumbs.item>
            </x-slot:breadcrumbs>

            <x-slot:actions>
                <div class="flex items-center gap-3">
                    @if($resolvedStore)
                        <div class="hidden sm:inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold bg-secondary text-foreground border border-border">
                            <span class="material-symbols-rounded text-[16px] text-muted-foreground" aria-hidden="true">storefront</span>
                            <span>{{ $resolvedStore->name }}</span>
                        </div>
                    @endif
                    <x-ui.button variant="secondary" href="{{ route('tables.index') }}" class="gap-2" wire:navigate>
                        <span class="material-symbols-rounded text-base">arrow_back</span> Back
                    </x-ui.button>
                </div>
            </x-slot:actions>
        </x-erp.page-header>

        @if ($errors->any())
            <x-ui.alert type="danger" title="Unable to update table" class="rounded-2xl">
                <ul class="list-disc pl-4 space-y-1 text-xs">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </x-ui.alert>
        @endif

        <div class="card-surface overflow-hidden w-full rounded-2xl border border-border shadow-xs">
            <form action="{{ route('tables.update', $table->qr_token ?? $table->secure_token) }}" method="POST" x-data="{ submitting: false }" @submit="submitting = true" class="p-6 md:p-8 space-y-6">
                @csrf
                @method('PUT')

                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <div>
                        <x-form-label for="table_name">Table Name / Number</x-form-label>
                        <x-form-input type="text" id="table_name" name="table_name" value="{{ old('table_name', $table->table_name) }}" 
                               placeholder="e.g. Table 12 / VIP Lounge" required :class="$errors->has('table_name') ? 'input-error' : ''" />
                        @error('table_name')
                            <p class="text-sm text-destructive mt-1.5 font-medium">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <x-form-label for="capacity">Seating Capacity</x-form-label>
                        <x-form-input type="number" id="capacity" name="capacity" value="{{ old('capacity', $table->capacity) }}" min="1" required :class="$errors->has('capacity') ? 'input-error' : ''" />
                        @error('capacity')
                            <p class="text-sm text-destructive mt-1.5 font-medium">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <x-form-label for="area">Area / Floor Section</x-form-label>
                        <div class="relative">
                            <select id="area" name="area" class="form-input w-full px-4 py-2.5 rounded-xl border border-border bg-card text-foreground text-sm appearance-none focus:outline-hidden focus:ring-2 focus:ring-ring/20 transition-all duration-200 shadow-xs {{ $errors->has('area') ? 'border-destructive focus:ring-destructive' : '' }}">
                                <option value="Indoor" {{ old('area', $table->area) === 'Indoor' ? 'selected' : '' }}>Indoor</option>
                                <option value="Outdoor" {{ old('area', $table->area) === 'Outdoor' ? 'selected' : '' }}>Outdoor</option>
                                <option value="Rooftop" {{ old('area', $table->area) === 'Rooftop' ? 'selected' : '' }}>Rooftop</option>
                                <option value="VIP Room" {{ old('area', $table->area) === 'VIP Room' ? 'selected' : '' }}>VIP Room</option>
                            </select>
                            <div class="absolute inset-y-0 right-0 flex items-center px-4 pointer-events-none text-muted-foreground">
                                <span class="material-symbols-rounded text-[20px]">keyboard_arrow_down</span>
                            </div>
                        </div>
                        @error('area')
                            <p class="text-sm text-destructive mt-1.5 font-medium">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <x-form-label for="operational_status">Operational Status</x-form-label>
                        <div class="relative">
                            <select id="operational_status" name="operational_status" class="form-input w-full px-4 py-2.5 rounded-xl border border-border bg-card text-foreground text-sm appearance-none focus:outline-hidden focus:ring-2 focus:ring-ring/20 transition-all duration-200 shadow-xs {{ $errors->has('operational_status') ? 'border-destructive focus:ring-destructive' : '' }}">
                                <option value="available" {{ old('operational_status', $table->operational_status) === 'available' ? 'selected' : '' }}>Available</option>
                                <option value="occupied" {{ old('operational_status', $table->operational_status) === 'occupied' ? 'selected' : '' }}>Occupied</option>
                                <option value="cleaning" {{ old('operational_status', $table->operational_status) === 'cleaning' ? 'selected' : '' }}>Cleaning</option>
                                <option value="reserved" {{ old('operational_status', $table->operational_status) === 'reserved' ? 'selected' : '' }}>Reserved</option>
                                <option value="disabled" {{ old('operational_status', $table->operational_status) === 'disabled' ? 'selected' : '' }}>Disabled</option>
                            </select>
                            <div class="absolute inset-y-0 right-0 flex items-center px-4 pointer-events-none text-muted-foreground">
                                <span class="material-symbols-rounded text-[20px]">keyboard_arrow_down</span>
                            </div>
                        </div>
                        @error('operational_status')
                            <p class="text-sm text-destructive mt-1.5 font-medium">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                <div>
                    <label class="flex items-center gap-3 cursor-pointer">
                        <input type="hidden" name="is_active" value="0">
                        <input type="checkbox" name="is_active" value="1" {{ old('is_active', $table->is_active) ? 'checked' : '' }} class="w-5 h-5 rounded border-border text-primary focus:ring-ring/20 transition-colors">
                        <span class="text-sm font-medium text-foreground">Active Table (Available for guest seating and orders)</span>
                    </label>
                </div>

                <div class="pt-4 border-t border-border flex justify-end">
                    <x-ui.button type="submit" variant="primary" class="gap-2" x-bind:disabled="submitting" x-bind:class="submitting ? 'opacity-60 cursor-not-allowed' : ''">
                        <span x-show="!submitting" class="inline-flex items-center gap-1.5">
                            <span class="material-symbols-rounded text-base">save</span> Update Table
                        </span>
                        <span x-show="submitting" x-cloak>Saving...</span>
                    </x-ui.button>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
