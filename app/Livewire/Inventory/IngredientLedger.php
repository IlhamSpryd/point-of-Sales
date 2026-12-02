<?php

namespace App\Livewire\Inventory;

use App\Livewire\Concerns\RequiresTenantContext;
use App\Modules\Inventory\Models\Ingredient;
use App\Modules\Inventory\Models\IngredientStockMovement;
use App\Platform\Authorization\AbilityEvaluator;
use App\Platform\Authorization\Scope;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class IngredientLedger extends Component
{
    use RequiresTenantContext;
    use WithPagination;

    public string $ingredientSearch = '';

    public function boot(): void
    {
        $this->bootRequiresTenantContext();
        $this->authorize('viewAny', IngredientStockMovement::class);
    }

    #[Url(history: true)]
    public string $ingredient_id = '';

    #[Url(history: true)]
    public string $type = '';

    #[Url(history: true)]
    public string $startDate = '';

    #[Url(history: true)]
    public string $endDate = '';

    public function mount(): void
    {
        if ($this->startDate === '' && $this->endDate === '') {
            $this->startDate = now()->subDays(29)->toDateString();
            $this->endDate = now()->toDateString();
        }
    }

    public function updatingIngredientId(): void
    {
        $this->resetPage();
    }

    public function updatingType(): void
    {
        $this->resetPage();
    }

    public function updatingStartDate(): void
    {
        $this->resetPage();
    }

    public function updatingEndDate(): void
    {
        $this->resetPage();
    }

    public function clearDates(): void
    {
        $this->startDate = '';
        $this->endDate = '';
        $this->resetPage();
    }

    public function render()
    {
        $authUser = auth()->user();
        $isTenantWideScope = $authUser instanceof \App\Modules\Organization\Models\User
            && app(AbilityEvaluator::class)->resolveUserScope($authUser) === Scope::TENANT
            && session('active_store_id') === 'all';
        $query = $isTenantWideScope
            ? IngredientStockMovement::allStores()
            : IngredientStockMovement::query();

        $movements = $query->with('ingredient')
            ->when($this->ingredient_id !== '', function ($query) {
                $query->where('ingredient_id', $this->ingredient_id);
            })
            ->when($this->type !== '', function ($query) {
                $query->where('type', $this->type);
            })
            ->when($this->startDate !== '', function ($query) {
                $query->where('created_at', '>=', Carbon::parse($this->startDate)->startOfDay());
            })
            ->when($this->endDate !== '', function ($query) {
                $query->where('created_at', '<=', Carbon::parse($this->endDate)->endOfDay());
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->simplePaginate(15);

        return view('livewire.inventory.ingredient-ledger', [
            'movements' => $movements,
            'ingredients' => $this->ingredients(),
        ]);
    }

    /**
     * @return Collection<int, Ingredient>
     */
    #[Computed]
    public function ingredients(): Collection
    {
        return Ingredient::query()
            ->when($this->ingredientSearch !== '', function ($q): void {
                $term = '%'.trim($this->ingredientSearch).'%';
                $q->where(fn ($sub) => $sub->where('name', 'like', $term)->orWhere('ingredient_code', 'like', $term));
            })
            ->orderBy('name')
            ->limit(100)
            ->get(['id', 'name', 'ingredient_code', 'unit']);
    }
}
