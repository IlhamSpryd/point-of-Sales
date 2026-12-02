<?php

declare(strict_types=1);

namespace App\Modules\Sales\Models;

use App\Core\Traits\AssignsStore;
use App\Core\Traits\AssignsTenant;
use App\Core\Traits\HasUserRelation;
use App\Core\Traits\ScopedToStore;
use App\Core\Traits\ScopedToTenant;
use App\Modules\Organization\Models\Device;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int $store_id
 * @property int $shift_id
 * @property int $device_id
 * @property int $from_user_id
 * @property int $to_user_id
 * @property int|null $approved_by_user_id
 * @property int $expected_cash_at_handover
 * @property int $counted_cash_at_handover
 * @property int $discrepancy_amount
 */
class ShiftHandover extends Model
{
    use AssignsStore, AssignsTenant;

    /** @use HasFactory<Factory<static>> */
    use HasFactory;

    use HasUserRelation;
    use ScopedToStore, ScopedToTenant;

    protected $fillable = [
        'tenant_id',
        'store_id',
        'shift_id',
        'device_id',
        'from_user_id',
        'to_user_id',
        'approved_by_user_id',
        'expected_cash_at_handover',
        'counted_cash_at_handover',
        'discrepancy_amount',
        'status',
        'notes',
        'initiated_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'expected_cash_at_handover' => 'integer',
            'counted_cash_at_handover' => 'integer',
            'discrepancy_amount' => 'integer',
            'initiated_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Shift, $this>
     */
    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    /**
     * @return BelongsTo<Device, $this>
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function fromUser(): BelongsTo
    {
        return $this->belongsToUser('from_user_id');
    }

    public function toUser(): BelongsTo
    {
        return $this->belongsToUser('to_user_id');
    }

    public function approvedByUser(): BelongsTo
    {
        return $this->belongsToUser('approved_by_user_id');
    }
}
