<?php

namespace App\Livewire;

use App\Core\Context\TenantContext;
use App\Livewire\Concerns\RequiresTenantContext;
use App\Modules\Pricing\Models\Discount;
use App\Modules\Pricing\Models\DiscountRedemption;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class DiscountManager extends Component
{
    use RequiresTenantContext;
    use WithPagination;

    public function boot(): void
    {
        $this->bootRequiresTenantContext();

        $role = Auth::user()?->role;
        $roleName = $role?->name;
        if (! $role?->is_admin && ! in_array($roleName, ['Owner', 'Manager', 'Admin'], true)) {
            abort(403, 'You do not have permission to manage discounts.');
        }
    }

    #[Url(history: true)]
    public $search = '';

    public $isModalOpen = false;

    #[Locked]
    public $discountId;

    public $code = '';

    public $name = '';

    public $type = 'percentage';

    public $value = 0;

    public $max_discount_amount = null;

    public $min_purchase_amount = 0;

    public $is_active = true;

    public ?int $usage_limit = null;

    public bool $is_stackable = false;

    public $valid_from = null;

    public $valid_until = null;

    protected $rules = [
        'name' => 'required|string|max:255',
        // 'code' divalidasi eksplisit di store() agar bisa tenant-scoped + ignore().
        'type' => 'required|in:percentage,fixed',
        'value' => 'required|integer|min:0',
        'max_discount_amount' => 'nullable|integer|min:0',
        'min_purchase_amount' => 'required|integer|min:0',
        'usage_limit' => 'nullable|integer|min:1',
        'is_stackable' => 'boolean',
        'is_active' => 'boolean',
        'valid_from' => 'nullable|date',
        'valid_until' => 'nullable|date|after_or_equal:valid_from',
    ];

    public function updatedSearch()
    {
        $this->resetPage();
    }

    public function create()
    {
        $this->resetInputFields();
        $this->openModal();
    }

    public function openModal(): void
    {
        $this->isModalOpen = true;
        $this->dispatch('open-modal', 'discount-form');
    }

    public function closeModal(): void
    {
        $this->isModalOpen = false;
        $this->dispatch('close-modal', 'discount-form');
        $this->resetInputFields();
    }

    private function resetInputFields()
    {
        $this->discountId = null;
        $this->code = '';
        $this->name = '';
        $this->type = 'percentage';
        $this->value = 0;
        $this->max_discount_amount = null;
        $this->min_purchase_amount = 0;
        $this->usage_limit = null;
        $this->is_stackable = false;
        $this->is_active = true;
        $this->valid_from = null;
        $this->valid_until = null;
        $this->resetValidation();
    }

    public function store()
    {
        // Kode diskon unik PER TENANT (bukan global) — dua tenant boleh sama-sama
        // memakai kode "PROMO10". Selaras dengan unique index
        // discounts_tenant_id_code_unique.
        $codeRule = Rule::unique('discounts', 'code')
            ->where('tenant_id', app(TenantContext::class)->requireTenantId());
        if ($this->discountId) {
            $codeRule->ignore($this->discountId);
        }

        $this->validate([
            'code' => ['nullable', 'string', 'max:50', $codeRule],
            'name' => 'required|string|max:255',
            'type' => 'required|in:percentage,fixed',
            'value' => 'required|integer|min:0',
            'max_discount_amount' => 'nullable|integer|min:0',
            'min_purchase_amount' => 'required|integer|min:0',
            'usage_limit' => 'nullable|integer|min:1',
            'is_stackable' => 'boolean',
            'is_active' => 'boolean',
            'valid_from' => 'nullable|date',
            'valid_until' => 'nullable|date|after_or_equal:valid_from',
        ]);

        // If percentage, maximum value is 100
        if ($this->type === 'percentage' && $this->value > 100) {
            $this->addError('value', 'Discount percentage cannot exceed 100%.');

            return;
        }

        $data = [
            'code' => $this->code ?: null,
            'name' => $this->name,
            'type' => $this->type,
            'value' => $this->value,
            'max_discount_amount' => $this->type === 'percentage' ? $this->max_discount_amount : null,
            'min_purchase_amount' => $this->min_purchase_amount,
            'usage_limit' => $this->usage_limit ?: null,
            'is_stackable' => (bool) $this->is_stackable,
            'is_active' => $this->is_active,
            'valid_from' => $this->valid_from ?: null,
            'valid_until' => $this->valid_until ?: null,
        ];

        // [D2-BE-004] Policy authorization: only Owner/Manager can CRUD discounts.
        if ($this->discountId) {
            $discount = Discount::findOrFail($this->discountId);
            Gate::authorize('update', $discount);
            $discount->update($data);
        } else {
            Gate::authorize('create', Discount::class);
            Discount::create($data);
        }

        session()->flash('message', $this->discountId ? 'Discount successfully updated.' : 'Discount successfully created.');
        $this->closeModal();
        $this->dispatch('close-modal', 'discount-form');
    }

    public function edit($id)
    {
        $discount = Discount::findOrFail($id);
        $this->discountId = $id;
        $this->code = $discount->code;
        $this->name = $discount->name;
        $this->type = $discount->type;
        $this->value = $discount->value;
        $this->max_discount_amount = $discount->max_discount_amount;
        $this->min_purchase_amount = $discount->min_purchase_amount;
        $this->usage_limit = $discount->usage_limit;
        $this->is_stackable = (bool) $discount->is_stackable;
        $this->is_active = $discount->is_active;
        $this->valid_from = $discount->valid_from ? $discount->valid_from->format('Y-m-d\TH:i') : null;
        $this->valid_until = $discount->valid_until ? $discount->valid_until->format('Y-m-d\TH:i') : null;

        $this->openModal();
    }

    public function delete($id)
    {
        Gate::authorize('delete', Discount::findOrFail($id));
        Discount::findOrFail($id)->delete();
        session()->flash('message', 'Discount successfully deleted.');
    }

    public function render()
    {
        $tenantId = app(TenantContext::class)->requireTenantId();

        $discounts = Discount::query()
            ->where(function ($q) {
                $q->where('name', 'like', '%'.$this->search.'%')
                    ->orWhere('code', 'like', '%'.$this->search.'%');
            })
            ->orderBy('id', 'desc')
            ->paginate(10);

        $discountIds = $discounts->getCollection()->pluck('id')->all();
        $redemptionCounts = $discountIds !== []
            ? DiscountRedemption::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('discount_id', $discountIds)
                ->where('status', DiscountRedemption::STATUS_APPLIED)
                ->selectRaw('discount_id, COUNT(*) as redemptions_count')
                ->groupBy('discount_id')
                ->pluck('redemptions_count', 'discount_id')
            : collect();

        foreach ($discounts->getCollection() as $discount) {
            $discount->setAttribute('redemptions_count', (int) ($redemptionCounts->get($discount->id) ?? 0));
        }

        return view('livewire.discount-manager', compact('discounts'));
    }
}
