<div class="space-y-6" data-gsap="page-enter">
    @include('customers.partials.sub-nav')

    <!-- Header -->
    <x-erp.page-header
        title="Customer Directory (CRM)"
        description="Manage individual (B2C) and corporate (B2B) customers, shipping addresses, and contact persons.">
        <x-slot:breadcrumbs>
            <x-ui.breadcrumbs.item href="{{ route('customers.index') }}">Dashboard</x-ui.breadcrumbs.item>
            <x-ui.breadcrumbs.item href="{{ route('customers.index') }}">Customers</x-ui.breadcrumbs.item>
            <x-ui.breadcrumbs.item active>Customer Directory</x-ui.breadcrumbs.item>
        </x-slot:breadcrumbs>

        <x-slot:actions>
            <x-ui.button variant="secondary" href="{{ route('customers.groups.index') }}" class="gap-2">
                <span class="material-symbols-rounded text-base">folder_shared</span>
                Customer Groups
            </x-ui.button>
            @can('create', \App\Modules\Customers\Models\Customer::class)
            <x-ui.button variant="primary" wire:click="create" wire:loading.attr="disabled" class="gap-2">
                <span class="material-symbols-rounded text-base">person_add</span>
                Add Customer
            </x-ui.button>
            @endcan
        </x-slot:actions>
    </x-erp.page-header>

    <!-- Flash Messages -->
    @if (session()->has('message'))
        <x-ui.alert type="success" title="Success" class="rounded-2xl">
            {{ session('message') }}
        </x-ui.alert>
    @endif

    @if (session()->has('error'))
        <x-ui.alert type="danger" title="An Error Occurred" class="rounded-2xl">
            {{ session('error') }}
        </x-ui.alert>
    @endif

    <!-- Filter & Toolbar -->
    <div class="card-surface p-4 rounded-2xl flex flex-col md:flex-row md:items-center justify-between gap-4 border border-border">
        <div class="flex-1 max-w-md">
            <div class="relative">
                <span class="material-symbols-rounded absolute left-3.5 top-1/2 -translate-y-1/2 text-muted-foreground text-lg">search</span>
                <input type="text" wire:model.live.debounce.300ms="search" placeholder="Search name, code, company, phone, email..." class="w-full pl-10 pr-4 py-2 text-sm rounded-xl border border-border bg-card focus:outline-hidden focus:ring-2 focus:ring-ring/20">
            </div>
        </div>
        <div class="flex flex-wrap items-center gap-3">
            <x-ui.select wire:model.live="typeFilter" class="w-auto text-sm">
                <option value="">All Types</option>
                <option value="INDIVIDUAL">Individual (B2C)</option>
                <option value="COMPANY">Company (B2B)</option>
            </x-ui.select>
            <x-ui.select wire:model.live="groupFilter" class="w-auto text-sm">
                <option value="">All Groups</option>
                @foreach($customerGroups as $grp)
                    <option value="{{ $grp->id }}">{{ $grp->name }}</option>
                @endforeach
            </x-ui.select>
            <x-ui.select wire:model.live="statusFilter" class="w-auto text-sm">
                <option value="">All Statuses</option>
                <option value="active">Active</option>
                <option value="inactive">Inactive</option>
            </x-ui.select>
        </div>
    </div>

    @php
        $customerColumns = [
            ['key' => 'name', 'label' => 'Code & Name', 'sortable' => true],
            ['key' => 'customer_type', 'label' => 'Type & Group'],
            ['key' => 'phone', 'label' => 'Contact'],
            ['key' => 'address', 'label' => 'Primary Address'],
            ['key' => 'is_active', 'label' => 'Status', 'align' => 'center'],
            ['key' => 'actions', 'label' => 'Action', 'align' => 'right'],
        ];
    @endphp

    <!-- Data Table -->
    <x-erp.data-table
        :columns="$customerColumns"
        :rows="$customers"
        loading-target="search, typeFilter, groupFilter, statusFilter"
        :is-empty="$customers->isEmpty()"
        empty-title="No customer data matches the search criteria."
        empty-description="Add a new customer to register customer records."
        empty-icon="person_off"
        :colspan="6"
    >
        @foreach($customers as $c)
                    <tr wire:key="customer-row-{{ $c->id }}" class="hover:bg-muted/40 transition-colors">
                        <td class="px-3 py-2 text-[12px]">
                            <div class="font-semibold text-foreground">{{ $c->name }}</div>
                            <div class="flex items-center gap-2 mt-0.5">
                                <span class="text-xs font-sans text-muted-foreground">{{ $c->customer_code }}</span>
                                @if($c->isCompany() && $c->company_name)
                                    <span class="text-xs text-muted-foreground font-medium">({{ $c->company_name }})</span>
                                @endif
                            </div>
                        </td>
                        <td class="px-3 py-2 text-[12px]">
                            <div class="flex flex-col gap-1">
                                <span class="text-xs text-foreground font-medium">{{ $c->isCompany() ? 'B2B (Company)' : 'B2C (Individual)' }}</span>
                                @if($c->group)
                                    <span class="text-xs text-muted-foreground font-medium">{{ $c->group->name }}</span>
                                @endif
                            </div>
                        </td>
                        <td class="px-3 py-2 text-[12px]">
                            <div class="text-xs space-y-0.5">
                                @if($c->phone)
                                    <div class="flex items-center gap-1.5 text-foreground font-sans">
                                        <span class="material-symbols-rounded text-xs text-muted-foreground">call</span>
                                        {{ $c->phone }}
                                    </div>
                                @endif
                                @if($c->email)
                                    <div class="flex items-center gap-1.5 text-muted-foreground font-sans">
                                        <span class="material-symbols-rounded text-xs text-muted-foreground">mail</span>
                                        {{ $c->email }}
                                    </div>
                                @endif
                                @if(!$c->phone && !$c->email)
                                    <span class="text-muted-foreground italic">-</span>
                                @endif
                            </div>
                        </td>
                        <td class="px-3 py-2 text-[12px] max-w-xs">
                            @php
                                $addr = $c->defaultShippingAddress ?? $c->defaultBillingAddress ?? $c->addresses->first();
                            @endphp
                            @if($addr)
                                <div class="text-xs text-muted-foreground line-clamp-2">
                                    {{ $addr->address_line1 }}{{ $addr->city ? ', '.$addr->city : '' }}
                                </div>
                            @else
                                <span class="text-xs text-muted-foreground italic">No address yet</span>
                            @endif
                        </td>
                        <td class="px-3 py-2 text-[12px]">
                            <span class="inline-flex items-center gap-1.5 text-xs text-foreground font-medium">
                                <span class="w-1.5 h-1.5 rounded-full {{ $c->is_active ? 'bg-success' : 'bg-neutral' }}"></span>
                                {{ $c->is_active ? 'Active' : 'Inactive' }}
                            </span>
                        </td>
                        <td class="px-3 py-2 text-[12px] text-right whitespace-nowrap">
                            <x-ui.table-actions>
                                @can('viewConsolidatedStatement', $c)
                                    <x-ui.table-action-item icon="receipt_long" wire:click="openStatement({{ $c->id }})">
                                        Statement &amp; History
                                    </x-ui.table-action-item>
                                @endcan
                                <x-ui.table-action-item icon="home_pin" wire:click="openAddresses({{ $c->id }})">
                                    Manage Addresses
                                </x-ui.table-action-item>
                                @if($c->isCompany())
                                    <x-ui.table-action-item icon="contacts" wire:click="openContacts({{ $c->id }})">
                                        B2B Contacts
                                    </x-ui.table-action-item>
                                @endif
                                @can('merge', $c)
                                    <x-ui.table-action-item icon="merge" wire:click="openMerge({{ $c->id }})">
                                        Merge Customer
                                    </x-ui.table-action-item>
                                @endcan
                                @can('update', $c)
                                    <x-ui.table-action-item icon="edit" wire:click="edit({{ $c->id }})">
                                        Edit Customer
                                    </x-ui.table-action-item>
                                @endcan
                                @can('delete', $c)
                                    <x-ui.table-action-item icon="delete" variant="destructive" wire:click="delete({{ $c->id }})" wire:confirm="Are you sure you want to deactivate this customer?">
                                        Deactivate
                                    </x-ui.table-action-item>
                                @endcan
                            </x-ui.table-actions>
                        </td>
                    </tr>
        @endforeach
    </x-erp.data-table>

    <!-- Modal 1: Customer Form -->
    @if($showModal)
    <x-ui.modal wire:model="showModal" maxWidth="2xl">
        <x-slot:title>
            {{ $isEditing ? 'Edit Customer' : 'Add New Customer' }}
        </x-slot:title>

        <x-slot:content>
            <form id="customerForm" wire:submit="save" class="space-y-4">
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <x-ui.label for="customer_type">Customer Type *</x-ui.label>
                        <x-ui.select id="customer_type" wire:model.live="customer_type">
                            <option value="INDIVIDUAL">Individual (B2C / Retail)</option>
                            <option value="COMPANY">Company / Business Entity (B2B)</option>
                        </x-ui.select>
                        @error('customer_type') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <x-ui.label for="customer_group_id">Customer Group / Segment</x-ui.label>
                        <x-ui.select id="customer_group_id" wire:model="customer_group_id">
                            <option value="">-- No Group (General) --</option>
                            @foreach($customerGroups as $grp)
                                <option value="{{ $grp->id }}">{{ $grp->name }} ({{ $grp->default_discount_rate }}% Discount)</option>
                            @endforeach
                        </x-ui.select>
                        @error('customer_group_id') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                    </div>

                    <div class="{{ $customer_type === 'COMPANY' ? 'md:col-span-1' : 'md:col-span-2' }}">
                        <x-ui.label for="name">
                            {{ $customer_type === 'COMPANY' ? 'Contact Name / PIC *' : 'Customer Full Name *' }}
                        </x-ui.label>
                        <x-ui.input type="text" id="name" wire:model="name" placeholder="e.g. John Doe" />
                        @error('name') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                    </div>

                    @if($customer_type === 'COMPANY')
                    <div>
                        <x-ui.label for="company_name">Company / Business Name</x-ui.label>
                        <x-ui.input type="text" id="company_name" wire:model="company_name" placeholder="e.g. Acme Corp LLC" />
                        @error('company_name') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <x-ui.label for="tax_id">Tax ID (NPWP)</x-ui.label>
                        <x-ui.input type="text" id="tax_id" wire:model="tax_id" placeholder="e.g. 01.234.567.8-901.000" />
                        @error('tax_id') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <x-ui.label for="business_registration_no">Business Registration No. (NIB)</x-ui.label>
                        <x-ui.input type="text" id="business_registration_no" wire:model="business_registration_no" placeholder="Business License / Registration Number" />
                        @error('business_registration_no') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                    </div>
                    @endif

                    <div>
                        <x-ui.label for="phone">Phone Number / WhatsApp</x-ui.label>
                        <x-ui.input type="text" id="phone" wire:model="phone" placeholder="e.g. +628123456789" />
                        @error('phone') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <x-ui.label for="email">Email Address</x-ui.label>
                        <x-ui.input type="email" id="email" wire:model="email" placeholder="e.g. customer@domain.com" />
                        @error('email') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                    </div>

                    @if($customer_type === 'INDIVIDUAL')
                    <div>
                        <x-ui.label for="date_of_birth">Date of Birth (For Birthday Promotions)</x-ui.label>
                        <x-ui.input type="date" id="date_of_birth" wire:model="date_of_birth" />
                        @error('date_of_birth') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                    </div>
                    @endif
                </div>

                <div class="pt-3 border-t border-border flex items-center gap-6">
                    <label class="inline-flex items-center gap-2 cursor-pointer">
                        <input type="checkbox" wire:model="is_active" class="rounded border-border text-primary shadow-xs focus:ring-ring">
                        <span class="text-xs font-medium text-foreground">Active Account Status</span>
                    </label>

                    <label class="inline-flex items-center gap-2 cursor-pointer">
                        <input type="checkbox" wire:model="is_loyalty_eligible" class="rounded border-border text-primary shadow-xs focus:ring-ring">
                        <span class="text-xs font-medium text-foreground">Eligible for Loyalty Points</span>
                    </label>
                </div>
            </form>
        </x-slot:content>

        <x-slot:footer>
            <div class="flex items-center justify-end gap-3">
                <x-ui.button variant="secondary" wire:click="$set('showModal', false)">
                    Cancel
                </x-ui.button>
                <x-ui.button variant="primary" wire:click="save" wire:loading.attr="disabled">
                    {{ $isEditing ? 'Save Changes' : 'Create Customer' }}
                </x-ui.button>
            </div>
        </x-slot:footer>
    </x-ui.modal>
    @endif

    <!-- Modal 2: Manage Addresses -->
    @if($showAddressModal)
    <x-ui.modal wire:model="showAddressModal" maxWidth="2xl">
        <x-slot:title>
            Manage Customer Addresses
        </x-slot:title>

        <x-slot:content>
            @if($activeCustomer)
            <div class="space-y-6">
                <div class="text-xs text-muted-foreground -mt-2">
                    Customer: <strong class="text-foreground">{{ $activeCustomer->name }}</strong> ({{ $activeCustomer->customer_code }})
                </div>

                @if (session()->has('address_message'))
                    <x-ui.alert type="success" size="sm" class="rounded-xl">
                        {{ session('address_message') }}
                    </x-ui.alert>
                @endif

                <!-- Saved Addresses List -->
                <div class="space-y-3">
                    <h4 class="text-xs font-semibold text-muted-foreground uppercase">Saved Addresses</h4>
                    <div class="space-y-2 max-h-48 overflow-y-auto pr-1">
                        @forelse($activeAddresses as $addr)
                        <div wire:key="addr-item-{{ $addr->id }}" class="p-3 rounded-xl border border-border bg-muted/30 flex items-start justify-between gap-3">
                            <div>
                                <div class="flex items-center gap-2">
                                    <span class="text-xs font-semibold text-foreground">{{ $addr->label ?: 'Address' }}</span>
                                    <span class="text-xs text-muted-foreground font-medium">({{ $addr->address_type }})</span>
                                    @if($addr->is_default_shipping)
                                        <span class="text-xs text-muted-foreground font-medium">(Default Shipping)</span>
                                    @endif
                                    @if($addr->is_default_billing)
                                        <span class="text-xs text-muted-foreground font-medium">(Default Billing)</span>
                                    @endif
                                </div>
                                <p class="text-xs text-muted-foreground mt-1">{{ $addr->formatted_address }}</p>
                                @if($addr->recipient_name)
                                    <p class="text-[11px] text-muted-foreground mt-0.5">Recipient: {{ $addr->recipient_name }} ({{ $addr->phone }})</p>
                                @endif
                            </div>
                            <div class="flex items-center gap-1">
                                <button wire:click="editAddress({{ $addr->id }})" class="p-1 text-muted-foreground hover:text-accent">
                                    <span class="material-symbols-rounded text-sm">edit</span>
                                </button>
                                <button wire:click="deleteAddress({{ $addr->id }})" wire:confirm="Delete this address?" class="p-1 text-muted-foreground hover:text-destructive">
                                    <span class="material-symbols-rounded text-sm">delete</span>
                                </button>
                            </div>
                        </div>
                        @empty
                        <p class="text-xs text-muted-foreground italic">No saved addresses yet.</p>
                        @endforelse
                    </div>
                </div>

                <!-- Form Add/Edit Address -->
                <div class="pt-4 border-t border-border space-y-3">
                    <h4 class="text-xs font-semibold text-foreground">
                        {{ $addressId ? 'Edit Address' : 'Add New Address' }}
                    </h4>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <div>
                            <x-ui.label for="address_type">Address Type</x-ui.label>
                            <x-ui.select id="address_type" wire:model="address_type">
                                <option value="SHIPPING">Shipping</option>
                                <option value="BILLING">Billing</option>
                                <option value="BOTH">Both</option>
                            </x-ui.select>
                        </div>
                        <div>
                            <x-ui.label for="address_label">Address Label</x-ui.label>
                            <x-ui.input type="text" id="address_label" wire:model="address_label" placeholder="e.g. Headquarters, Main Warehouse" />
                        </div>
                        <div class="md:col-span-2">
                            <x-ui.label for="address_line1">Address Line *</x-ui.label>
                            <textarea id="address_line1" wire:model="address_line1" rows="2" placeholder="Street address, building number, suite/unit" class="w-full text-xs rounded-xl border border-border bg-card p-2 text-foreground"></textarea>
                            @error('address_line1') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <x-ui.label for="city">City / District</x-ui.label>
                            <x-ui.input type="text" id="city" wire:model="city" placeholder="e.g. Surabaya" />
                        </div>
                        <div>
                            <x-ui.label for="province">State / Province</x-ui.label>
                            <x-ui.input type="text" id="province" wire:model="province" placeholder="e.g. East Java" />
                        </div>
                    </div>

                    <div class="flex items-center gap-4 pt-2">
                        <label class="inline-flex items-center gap-1.5 text-xs text-muted-foreground">
                            <input type="checkbox" wire:model="is_default_shipping" class="rounded border-border text-primary">
                            Default Shipping
                        </label>
                        <label class="inline-flex items-center gap-1.5 text-xs text-muted-foreground">
                            <input type="checkbox" wire:model="is_default_billing" class="rounded border-border text-primary">
                            Default Billing
                        </label>
                    </div>

                    <div class="flex justify-end gap-2 pt-3">
                        @if($addressId)
                            <x-ui.button type="button" variant="secondary" size="xs" wire:click="addAddress">Cancel Edit</x-ui.button>
                        @endif
                        <x-ui.button type="button" variant="primary" size="xs" wire:click="saveAddress">
                            {{ $addressId ? 'Update Address' : 'Save Address' }}
                        </x-ui.button>
                    </div>
                </div>
            </div>
            @endif
        </x-slot:content>

        <x-slot:footer>
            <div class="flex justify-end">
                <x-ui.button variant="secondary" wire:click="$set('showAddressModal', false)">
                    Close
                </x-ui.button>
            </div>
        </x-slot:footer>
    </x-ui.modal>
    @endif

    <!-- Modal 3: Manage B2B Contact Persons -->
    @if($showContactModal)
    <x-ui.modal wire:model="showContactModal" maxWidth="xl">
        <x-slot:title>
            B2B Contact Persons
        </x-slot:title>

        <x-slot:content>
            @if($activeCustomer)
            <div class="space-y-6">
                <div class="text-xs text-muted-foreground -mt-2">
                    Customer: <strong class="text-foreground">{{ $activeCustomer->name }}</strong> ({{ $activeCustomer->company_name }})
                </div>

                @if (session()->has('contact_message'))
                    <x-ui.alert type="success" size="sm" class="rounded-xl">
                        {{ session('contact_message') }}
                    </x-ui.alert>
                @endif

                <!-- Contact List -->
                <div class="space-y-3">
                    <h4 class="text-xs font-semibold text-muted-foreground uppercase">Contact Persons List</h4>
                    <div class="space-y-2 max-h-48 overflow-y-auto pr-1">
                        @forelse($activeContacts as $contact)
                        <div wire:key="contact-item-{{ $contact->id }}" class="p-3 rounded-xl border border-border bg-muted/30 flex items-center justify-between gap-3">
                            <div>
                                <div class="flex items-center gap-2">
                                    <span class="text-xs font-bold text-foreground">{{ $contact->name }}</span>
                                    @if($contact->role_title)
                                        <span class="text-xs text-muted-foreground font-medium">({{ $contact->role_title }})</span>
                                    @endif
                                    @if($contact->is_primary)
                                        <span class="text-xs text-muted-foreground font-medium">(Primary)</span>
                                    @endif
                                </div>
                                <div class="text-[11px] text-muted-foreground flex items-center gap-3 mt-1 font-sans">
                                    @if($contact->phone) <span>{{ $contact->phone }}</span> @endif
                                    @if($contact->email) <span>{{ $contact->email }}</span> @endif
                                </div>
                            </div>
                            <div class="flex items-center gap-1">
                                <button wire:click="editContact({{ $contact->id }})" class="p-1 text-muted-foreground hover:text-accent">
                                    <span class="material-symbols-rounded text-sm">edit</span>
                                </button>
                                <button wire:click="deleteContact({{ $contact->id }})" wire:confirm="Delete this contact person?" class="p-1 text-muted-foreground hover:text-destructive">
                                    <span class="material-symbols-rounded text-sm">delete</span>
                                </button>
                            </div>
                        </div>
                        @empty
                        <p class="text-xs text-muted-foreground italic">No contact persons saved yet.</p>
                        @endforelse
                    </div>
                </div>

                <!-- Contact Form -->
                <div class="pt-4 border-t border-border space-y-3">
                    <h4 class="text-xs font-semibold text-foreground">
                        {{ $contactId ? 'Edit Contact' : 'Add New Contact' }}
                    </h4>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <div>
                            <x-ui.label for="contact_name">Contact Person Name *</x-ui.label>
                            <x-ui.input type="text" id="contact_name" wire:model="contact_name" placeholder="e.g. Jane Smith" />
                            @error('contact_name') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <x-ui.label for="contact_role_title">Job Title / Role</x-ui.label>
                            <x-ui.input type="text" id="contact_role_title" wire:model="contact_role_title" placeholder="e.g. Purchasing, Finance, Logistics" />
                        </div>
                        <div>
                            <x-ui.label for="contact_phone">Phone Number</x-ui.label>
                            <x-ui.input type="text" id="contact_phone" wire:model="contact_phone" placeholder="e.g. +628129876543" />
                        </div>
                        <div>
                            <x-ui.label for="contact_email">Email</x-ui.label>
                            <x-ui.input type="email" id="contact_email" wire:model="contact_email" placeholder="e.g. finance@company.com" />
                        </div>
                    </div>

                    <div class="pt-2">
                        <label class="inline-flex items-center gap-1.5 text-xs text-muted-foreground">
                            <input type="checkbox" wire:model="contact_is_primary" class="rounded border-border text-primary">
                            Set as Primary Contact Person (Primary PIC)
                        </label>
                    </div>

                    <div class="flex justify-end gap-2 pt-3">
                        @if($contactId)
                            <x-ui.button type="button" variant="secondary" size="xs" wire:click="addContact">Cancel Edit</x-ui.button>
                        @endif
                        <x-ui.button type="button" variant="primary" size="xs" wire:click="saveContact">
                            {{ $contactId ? 'Update Contact' : 'Save Contact' }}
                        </x-ui.button>
                    </div>
                </div>
            </div>
            @endif
        </x-slot:content>

        <x-slot:footer>
            <div class="flex justify-end">
                <x-ui.button variant="secondary" wire:click="$set('showContactModal', false)">
                    Close
                </x-ui.button>
            </div>
        </x-slot:footer>
    </x-ui.modal>
    @endif

    <!-- Modal 4: Customer Merge -->
    @if($showMergeModal)
    <x-ui.modal wire:model="showMergeModal" maxWidth="lg">
        <x-slot:title>
            Merge Customer
        </x-slot:title>

        <x-slot:content>
            <div class="space-y-4">
                @if (session()->has('merge_error'))
                    <x-ui.alert type="danger" size="sm" class="rounded-xl">
                        {{ session('merge_error') }}
                    </x-ui.alert>
                @endif

                <div class="p-3 rounded-xl bg-warning-muted border border-warning text-warning text-xs leading-relaxed">
                    <strong>Important Warning:</strong> The source customer will be permanently deactivated (soft-deleted). All transaction history (Orders, Addresses, Contacts, and Loyalty Points) will be atomically transferred to the selected target customer.
                </div>

                <div>
                    <x-ui.label for="mergeTargetId">Target Customer (Merge Destination) *</x-ui.label>
                    <x-ui.select id="mergeTargetId" wire:model="mergeTargetId">
                        <option value="">-- Select Target Customer --</option>
                        @foreach($mergeTargetCandidates as $tgt)
                            <option value="{{ $tgt->id }}">{{ $tgt->name }} ({{ $tgt->customer_code }}) - {{ $tgt->phone ?: $tgt->email }}</option>
                        @endforeach
                    </x-ui.select>
                    @error('mergeTargetId') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                </div>

                <div>
                    <x-ui.label for="mergeReason">Merge Reason *</x-ui.label>
                    <textarea id="mergeReason" wire:model="mergeReason" rows="3" placeholder="e.g. Duplicate account registered with old and new phone number belonging to the same individual." class="w-full text-sm rounded-xl border border-border bg-card p-2.5 text-foreground"></textarea>
                    @error('mergeReason') <span class="text-xs text-destructive mt-1 block">{{ $message }}</span> @enderror
                </div>
            </div>
        </x-slot:content>

        <x-slot:footer>
            <div class="flex items-center justify-end gap-3">
                <x-ui.button variant="secondary" wire:click="$set('showMergeModal', false)">
                    Cancel
                </x-ui.button>
                <x-ui.button variant="danger" wire:click="executeMerge" wire:loading.attr="disabled">
                    Confirm & Merge
                </x-ui.button>
            </div>
        </x-slot:footer>
    </x-ui.modal>
    @endif

    <!-- Modal 5: Statement & History Modal -->
    @if($showStatementModal && $activeCustomer && auth()->user()?->can('viewConsolidatedStatement', $activeCustomer))
    <x-ui.modal wire:model="showStatementModal" maxWidth="4xl">
        <x-slot:title>
            Customer Statement of Account
        </x-slot:title>

        <x-slot:content>
            <div class="space-y-5">
                <div class="text-xs text-muted-foreground -mt-2">
                    Receivable transactions history, invoices, payments, and running balance.
                </div>

                <!-- Date Filter Bar & Export -->
                <div class="flex flex-wrap items-center justify-between gap-3 p-4 rounded-xl bg-secondary /60 border border-border">
                    <div class="flex flex-wrap items-center gap-3">
                        <div>
                            <x-ui.label for="statementStartDate">From Date</x-ui.label>
                            <x-ui.input type="date" id="statementStartDate" wire:model="statementStartDate" class="text-xs" />
                        </div>
                        <div>
                            <x-ui.label for="statementEndDate">To Date</x-ui.label>
                            <x-ui.input type="date" id="statementEndDate" wire:model="statementEndDate" class="text-xs" />
                        </div>
                        <div class="self-end">
                            <x-ui.button variant="secondary" size="sm" wire:click="loadStatementPreview" type="button" class="gap-1.5">
                                <span class="material-symbols-rounded text-sm">refresh</span>
                                Refresh
                            </x-ui.button>
                        </div>
                    </div>
                    @if($this->canExportStatement)
                        <div class="self-end flex flex-wrap items-center gap-3">
                            @php($statementTask = $this->statementExportTask)
                            @if(in_array($statementTask?->status?->value, ['pending', 'processing'], true))
                                <span wire:poll.3s role="status" class="text-xs text-muted-foreground">Rekening koran sedang diproses.</span>
                            @else
                                @if($statementTask?->status?->value === 'completed')
                                    <a href="{{ route('exports.download', $statementTask) }}" class="text-sm font-medium text-primary underline focus-visible:ring-2 focus-visible:ring-ring">
                                        Unduh rekening koran (.xlsx)
                                    </a>
                                @elseif($statementTask?->status?->value === 'failed')
                                    <span role="alert" class="text-xs text-destructive">Ekspor gagal. Coba lagi.</span>
                                @endif
                                <x-ui.button variant="primary" size="sm" wire:click="exportStatement" wire:loading.attr="disabled" wire:target="exportStatement" type="button" class="gap-1.5 shadow-xs">
                                    <span class="material-symbols-rounded text-sm" aria-hidden="true">download</span>
                                    Export Excel (.xlsx)
                                </x-ui.button>
                            @endif
                        </div>
                    @endif
                </div>

                <!-- Balance Summary Cards -->
                @if($statementPreview)
                <div class="grid grid-cols-2 gap-4">
                    <div class="p-4 rounded-xl bg-secondary/70 /40 border border-border">
                        <div class="text-xs font-medium text-muted-foreground uppercase tracking-wider">Opening Balance (Period)</div>
                        <div class="text-xl font-bold font-sans text-foreground mt-1">
                            Rp {{ number_format((float) $statementPreview['opening_balance'], 2, ',', '.') }}
                        </div>
                    </div>
                    <div class="p-4 rounded-xl bg-positive-muted/70 border border-positive">
                        <div class="text-xs font-semibold text-positive uppercase tracking-wider">Closing Balance (Balance Due)</div>
                        <div class="text-xl font-bold font-sans text-positive mt-1">
                            Rp {{ number_format((float) $statementPreview['closing_balance'], 2, ',', '.') }}
                        </div>
                    </div>
                </div>

                <!-- Transactions Table -->
                <div class="rounded-xl border border-border overflow-x-auto max-h-80 overflow-y-auto">
                    <table class="table-standard w-full min-w-full text-left text-xs text-muted-foreground">
                        <thead class="bg-secondary /80 text-[11px] font-semibold uppercase text-muted-foreground sticky top-0 border-b border-border">
                            <tr>
                                <th scope="col" class="px-3 py-2.5">Date</th>
                                <th scope="col" class="px-3 py-2.5">Entry Type</th>
                                <th scope="col" class="px-3 py-2.5">Reference No.</th>
                                <th scope="col" class="px-3 py-2.5">Description</th>
                                <th scope="col" class="px-3 py-2.5 text-right">Debit</th>
                                <th scope="col" class="px-3 py-2.5 text-right">Credit</th>
                                <th scope="col" class="px-3 py-2.5 text-right">Running Balance</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border">
                            @forelse($statementPreview['transactions'] as $tx)
                            <tr wire:key="tx-row-{{ $loop->index }}" class="hover:bg-muted/40 transition-colors">
                                <td class="px-3 py-2 whitespace-nowrap">{{ \Carbon\Carbon::parse($tx['entry_date'])->format('d/m/Y H:i') }}</td>
                                <td class="px-3 py-2">
                                    <span class="text-xs text-muted-foreground font-medium">{{ $tx['entry_type_label'] }}</span>
                                </td>
                                <td class="px-3 py-2 font-sans text-[11px]">{{ $tx['reference_number'] ?: '-' }}</td>
                                <td class="px-3 py-2 max-w-xs truncate" title="{{ $tx['notes'] }}">{{ $tx['notes'] ?: '-' }}</td>
                                <td class="px-3 py-2 text-right font-sans tabular-nums {{ (float) $tx['debit_amount'] > 0 ? 'text-destructive font-semibold' : 'text-muted-foreground' }}">
                                    {{ (float) $tx['debit_amount'] > 0 ? 'Rp '.number_format((float) $tx['debit_amount'], 2, ',', '.') : '-' }}
                                </td>
                                <td class="px-3 py-2 text-right font-sans tabular-nums {{ (float) $tx['credit_amount'] > 0 ? 'text-positive font-semibold' : 'text-muted-foreground' }}">
                                    {{ (float) $tx['credit_amount'] > 0 ? 'Rp '.number_format((float) $tx['credit_amount'], 2, ',', '.') : '-' }}
                                </td>
                                <td class="px-3 py-2 text-right font-sans tabular-nums font-bold text-foreground">
                                    Rp {{ number_format((float) $tx['running_balance'], 2, ',', '.') }}
                                </td>
                            </tr>
                            @empty
                            <tr>
                                <td colspan="7" class="px-4 py-8 text-center text-muted-foreground italic">
                                    No receivable transactions in this date range.
                                </td>
                            </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @endif
            </div>
        </x-slot:content>

        <x-slot:footer>
            <div class="flex justify-end">
                <x-ui.button variant="secondary" wire:click="closeStatement">
                    Close
                </x-ui.button>
            </div>
        </x-slot:footer>
    </x-ui.modal>
    @endif
</div>
