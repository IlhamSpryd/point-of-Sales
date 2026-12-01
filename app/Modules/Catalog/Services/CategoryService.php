<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Services;

use App\Core\Context\TenantContext;
use App\Exports\CategoriesExport;
use App\Modules\Catalog\Models\Category;
use App\Platform\Exports\StreamingExportDriver;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CategoryService mengisolasi interaksi database kategori produk.
 */
class CategoryService
{
    public const MAX_SYNC_EXPORT_ROWS = StreamingExportDriver::MAX_SYNC_EXPORT_ROWS;

    public function __construct(protected MenuCacheService $menuCache) {}

    /**
     * @return Builder<Category>
     */
    public function getFilteredQuery(Request $request): Builder
    {
        $query = Category::query()->with('parent')->latest('id');
        if ($request->has('search') && $request->search) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('category_name', 'like', "%{$search}%")
                    ->orWhere('category_code', 'like', "%{$search}%");
            });
        }

        return $query;
    }

    public function exportCsv(Request $request): StreamedResponse|JsonResponse|RedirectResponse
    {
        $exporter = new CategoriesExport($this->getFilteredQuery($request));
        $fileName = 'categories_export_'.now()->format('Y-m-d_H-i-s').'.xlsx';

        return app(StreamingExportDriver::class)->exportOrQueueMasterList(
            $request,
            $exporter->query(),
            $exporter,
            $fileName,
            'categories_export',
            'xlsx',
            self::MAX_SYNC_EXPORT_ROWS
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function store(array $data): Category
    {
        return DB::transaction(function () use ($data) {
            $category = Category::create($data);
            $tenantId = app(TenantContext::class)->requireTenantId();
            $storeId = app(TenantContext::class)->getStoreId();
            $this->menuCache->flush($tenantId, $storeId);

            return $category;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Category $category, array $data): Category
    {
        return DB::transaction(function () use ($category, $data) {
            if (isset($data['parent_id'])) {
                $parentId = (int) $data['parent_id'];
                if ($parentId === (int) $category->id) {
                    throw ValidationException::withMessages([
                        'parent_id' => 'Kategori tidak dapat menjadi induk bagi dirinya sendiri.',
                    ]);
                }

                // DAG check: cegah siklus hierarki (A -> B -> A)
                $current = Category::find($parentId);
                while ($current && $current->parent_id !== null) {
                    if ((int) $current->parent_id === (int) $category->id) {
                        throw ValidationException::withMessages([
                            'parent_id' => 'Kategori induk tidak boleh membentuk siklus hierarki.',
                        ]);
                    }
                    $current = Category::find($current->parent_id);
                }
            }

            $category->update($data);
            $storeId = app(TenantContext::class)->getStoreId();
            $this->menuCache->flush((int) $category->tenant_id, $storeId);

            return $category;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createCategory(array $data): Category
    {
        return $this->store($data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateCategory(Category $category, array $data): Category
    {
        return $this->update($category, $data);
    }

    public function delete(Category $category): bool
    {
        return DB::transaction(function () use ($category) {
            if ($category->children()->exists()) {
                throw new Exception('Tidak dapat menghapus kategori "'.$category->category_name.'" karena masih memiliki subkategori.');
            }
            if ($category->products()->exists()) {
                throw new Exception('Tidak dapat menghapus kategori "'.$category->category_name.'" karena masih memiliki '.$category->products()->count().' produk.');
            }
            $result = (bool) $category->delete();
            $storeId = app(TenantContext::class)->getStoreId();
            $this->menuCache->flush((int) $category->tenant_id, $storeId);

            return $result;
        });
    }
}
