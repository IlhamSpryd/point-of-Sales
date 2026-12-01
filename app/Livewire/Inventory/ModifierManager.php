<?php

namespace App\Livewire\Inventory;

use App\Core\Context\TenantContext;
use App\Livewire\Concerns\RequiresTenantContext;
use App\Modules\Catalog\Services\MenuCacheService;
use App\Modules\Inventory\Models\Ingredient;
use App\Modules\Inventory\Models\Modifier;
use App\Modules\Inventory\Models\ModifierGroup;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

class ModifierManager extends Component
{
    use RequiresTenantContext;

    // Form State untuk Group
    public $showGroupForm = false;

    #[Locked]
    public $editingGroupId = null;

    public $groupForm = [
        'name' => '',
        'selection_type' => 'single',
        'is_required' => false,
    ];

    // Form State untuk Modifier
    public $showModifierForm = false;

    #[Locked]
    public $editingModifierId = null;

    #[Locked]
    public $selectedGroupId = null;

    public $modifierForm = [
        'name' => '',
        'extra_price' => 0,
        'is_default' => false,
        'ingredients' => [],
    ];

    public function boot(): void
    {
        $this->bootRequiresTenantContext();

        $user = auth()->user();
        if (! $user || ! $user->role || ! in_array($user->role->name, ['Owner', 'Manager', 'Inventory'])) {
            abort(403, 'Anda tidak memiliki hak akses untuk halaman ini.');
        }
    }

    public function mount(): void
    {
        $this->loadData();
    }

    public function loadData(): void
    {
        unset($this->groups, $this->ingredients);
    }

    /**
     * @return Collection<int, Ingredient>
     */
    #[Computed]
    public function ingredients(): Collection
    {
        return Ingredient::where('is_active', true)->orderBy('name')->limit(100)->get();
    }

    /**
     * @return Collection<int, ModifierGroup>
     */
    #[Computed]
    public function groups(): Collection
    {
        return ModifierGroup::with(['modifiers.ingredients'])->orderBy('id')->limit(100)->get();
    }

    public function render()
    {
        return view('livewire.inventory.modifier-manager', [
            'groups' => $this->groups(),
        ])->layout('layouts.app');
    }

    // --- GROUP ACTIONS ---

    public function createGroup()
    {
        Gate::authorize('manageRecipe', Ingredient::class);
        $this->resetGroupForm();
        $this->showGroupForm = true;
    }

    public function editGroup($id)
    {
        Gate::authorize('manageRecipe', Ingredient::class);
        $group = ModifierGroup::findOrFail($id);
        $this->editingGroupId = $group->id;
        $this->groupForm = [
            'name' => $group->name,
            'selection_type' => $group->selection_type,
            'is_required' => (bool) $group->is_required,
        ];
        $this->showGroupForm = true;
    }

    public function saveGroup()
    {
        $this->authorize('create', Modifier::class);
        $this->validate([
            'groupForm.name' => 'required|string|max:255',
            'groupForm.selection_type' => ['required', Rule::in(['single', 'multiple'])],
            'groupForm.is_required' => 'boolean',
        ]);

        if ($this->editingGroupId) {
            ModifierGroup::findOrFail($this->editingGroupId)->update($this->groupForm);
        } else {
            ModifierGroup::create($this->groupForm);
        }

        app(MenuCacheService::class)->flush();

        $this->resetGroupForm();
        $this->loadData();
    }

    public function deleteGroup($id)
    {
        $this->authorize('create', Modifier::class);
        ModifierGroup::findOrFail($id)->delete();
        app(MenuCacheService::class)->flush();
        $this->loadData();
    }

    public function resetGroupForm()
    {
        $this->showGroupForm = false;
        $this->editingGroupId = null;
        $this->groupForm = [
            'name' => '',
            'selection_type' => 'single',
            'is_required' => false,
        ];
    }

    // --- MODIFIER ACTIONS ---

    public function createModifier($groupId)
    {
        $this->authorize('create', Modifier::class);
        $this->resetModifierForm();
        $group = ModifierGroup::findOrFail($groupId);
        $this->selectedGroupId = $group->id;
        $this->showModifierForm = true;
    }

    public function editModifier($id)
    {
        $modifier = Modifier::with('ingredients')->findOrFail($id);
        $this->authorize('update', $modifier);
        $this->editingModifierId = $modifier->id;
        $this->selectedGroupId = $modifier->modifier_group_id;

        $bom = [];
        foreach ($modifier->ingredients as $ing) {
            $bom[] = [
                'id' => $ing->id,
                'quantity' => (float) $ing->pivot->quantity_required,
            ];
        }

        $this->modifierForm = [
            'name' => $modifier->name,
            'extra_price' => $modifier->extra_price,
            'is_default' => (bool) $modifier->is_default,
            'ingredients' => $bom,
        ];
        $this->showModifierForm = true;
    }

    public function saveModifier()
    {
        Gate::authorize('manageRecipe', Ingredient::class);
        $tenantId = app(TenantContext::class)->requireTenantId();
        $group = ModifierGroup::findOrFail($this->selectedGroupId);

        $this->validate([
            'modifierForm.name' => 'required|string|max:255',
            'modifierForm.extra_price' => 'numeric|min:0',
            'modifierForm.is_default' => 'boolean',
            'modifierForm.ingredients' => 'array',
            'modifierForm.ingredients.*.id' => [
                'required',
                Rule::exists('ingredients', 'id')->where('tenant_id', $tenantId),
            ],
            'modifierForm.ingredients.*.quantity' => 'required|numeric|min:0.01',
        ]);

        $data = [
            'modifier_group_id' => $group->id,
            'name' => $this->modifierForm['name'],
            'extra_price' => $this->modifierForm['extra_price'],
            'is_default' => $this->modifierForm['is_default'],
            'tenant_id' => $tenantId,
        ];

        if ($this->editingModifierId) {
            $modifier = Modifier::findOrFail($this->editingModifierId);
            $this->authorize('update', $modifier);
            $modifier->update($data);
        } else {
            $this->authorize('create', Modifier::class);
            $modifier = Modifier::create($data);
        }

        // Sync BOM
        $syncData = [];
        if (! empty($this->modifierForm['ingredients'])) {
            foreach ($this->modifierForm['ingredients'] as $ing) {
                if (isset($ing['id']) && isset($ing['quantity'])) {
                    $syncData[$ing['id']] = [
                        'quantity_required' => $ing['quantity'],
                        'tenant_id' => $tenantId,
                    ];
                }
            }
        }
        $modifier->ingredients()->sync($syncData);

        app(MenuCacheService::class)->flush();

        $this->resetModifierForm();
        $this->loadData();
    }

    public function deleteModifier($id)
    {
        $modifier = Modifier::findOrFail($id);
        $this->authorize('delete', $modifier);
        $modifier->delete();
        app(MenuCacheService::class)->flush();
        $this->loadData();
    }

    public function resetModifierForm()
    {
        $this->showModifierForm = false;
        $this->editingModifierId = null;
        $this->selectedGroupId = null;
        $this->modifierForm = [
            'name' => '',
            'extra_price' => 0,
            'is_default' => false,
            'ingredients' => [],
        ];
    }
}
