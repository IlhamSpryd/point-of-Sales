<?php

namespace App\Livewire\Inventory;

use App\Livewire\Concerns\RequiresTenantContext;
use App\Modules\Catalog\Models\Product;
use App\Modules\Inventory\Models\Ingredient;
use App\Modules\Inventory\Models\IngredientStockMovement;
use App\Modules\Inventory\Models\StockMovement;
use App\Platform\Authorization\AbilityEvaluator;
use App\Platform\Authorization\Scope;
use App\Platform\Navigation\NavigationVisibilityResolver;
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

    #[Url(history: true)]
    public string $ledgerMode = '';

    public function boot(): void
    {
        $this->bootRequiresTenantContext();
        $this->authorize('viewAny', IngredientStockMovement::class);
    }

    #[Url(history: true)]
    public string $ingredient_id = '';

    #[Url(history: true)]
    public string $product_id = '';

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

        if (! in_array($this->ledgerMode, ['ingredients', 'products'], true)) {
            $vertical = app(NavigationVisibilityResolver::class)->activeVertical();
            $this->ledgerMode = $vertical === 'retail' ? 'products' : 'ingredients';
        }
    }

    public function setLedgerMode(string $mode): void
    {
        $this->ledgerMode = in_array($mode, ['ingredients', 'products'], true) ? $mode : 'ingredients';
        $this->ingredient_id = '';
        $this->product_id = '';
        $this->type = '';
        $this->resetPage();
    }

    public function updatingIngredientId(): void
    {
        $this->resetPage();
    }

    public function updatingProductId(): void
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

        if (! in_array($this->ledgerMode, ['ingredients', 'products'], true)) {
            $this->ledgerMode = app(NavigationVisibilityResolver::class)->activeVertical() === 'retail'
                ? 'products'
                : 'ingredients';
        }

        if ($this->ledgerMode === 'products') {
            $query = $isTenantWideScope
                ? StockMovement::allStores()
                : StockMovement::query();

            $movements = $query->with('product')
                ->when($this->product_id !== '', function ($q): void {
                    $q->where('product_id', $this->product_id);
                })
                ->when($this->type !== '', function ($q): void {
                    $q->where('type', $this->type);
                })
                ->when($this->startDate !== '', function ($q): void {
                    $q->where('created_at', '>=', Carbon::parse($this->startDate)->startOfDay());
                })
                ->when($this->endDate !== '', function ($q): void {
                    $q->where('created_at', '<=', Carbon::parse($this->endDate)->endOfDay());
                })
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->simplePaginate(15);

            return view('livewire.inventory.ingredient-ledger', [
                'movements' => $movements,
                'ingredients' => collect(),
                'products' => $this->products(),
            ]);
        }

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
            'products' => collect(),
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

    /**
     * @return Collection<int, Product>
     */
    #[Computed]
    public function products(): Collection
    {
        return Product::query()
            ->where('is_active', true)
            ->orderBy('product_name')
            ->limit(100)
            ->get(['id', 'product_name', 'product_code']);
    }
}
