<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Models;

use App\Core\Traits\AssignsStore;
use App\Core\Traits\AssignsTenant;
use App\Core\Traits\HasUserRelation;
use App\Core\Traits\ScopedToStore;
use App\Core\Traits\ScopedToTenant;
use App\Enums\ExportTaskStatus;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Gate;

/**
 * @property int $id
 * @property int|null $tenant_id
 * @property int|null $store_id
 * @property int $requested_by
 * @property string $type
 * @property array<string, mixed>|null $parameters
 * @property ExportTaskStatus $status
 * @property string|null $file_path
 * @property int|null $file_size_bytes
 * @property string|null $error_message
 * @property CarbonInterface|null $completed_at
 */
class ExportTask extends Model
{
    public const ANALYTICS_TYPES = ['sales_analytics', 'sales_trend_series', 'inventory_analytics', 'financial_bi', 'customer_analytics'];

    public const MASTER_LIST_TYPES = ['products_export', 'categories_export', 'users_export', 'roles_export'];

    use AssignsStore;
    use AssignsTenant;
    use HasUserRelation;
    use ScopedToStore;
    use ScopedToTenant;

    protected $fillable = [
        'tenant_id', 'store_id', 'requested_by', 'type', 'parameters', 'status',
        'file_path', 'file_size_bytes', 'error_message', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'parameters' => 'array',
            'status' => ExportTaskStatus::class,
            'completed_at' => 'datetime',
        ];
    }

    public function analyticsStoreId(): ?int
    {
        return ($this->parameters['scope_kind'] ?? null) === 'consolidated' ? null : $this->store_id;
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsToUser('requested_by')->withTrashed();
    }

    public function canBeProcessed(int $tenantId, ?int $storeId): bool
    {
        if ($this->tenant_id !== $tenantId || $this->store_id !== $storeId) {
            return false;
        }

        $actor = $this->belongsToUser('requested_by')->first();

        return $actor instanceof Authenticatable && Gate::forUser($actor)->allows('view', $this);
    }
}
