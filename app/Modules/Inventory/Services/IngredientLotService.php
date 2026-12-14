<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Services;

use App\Modules\Inventory\Exceptions\InsufficientStockException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class IngredientLotService
{
    /**
     * Called after the branch balance and movement have been locked/written by the ledger.
     * Legacy stock outside the tracked lot total remains usable; expired lot quantities do not.
     */
    public function consume(
        int $tenantId,
        int $storeId,
        int $ingredientId,
        int $movementId,
        string $required,
        string $previousBalance,
    ): ?string {
        $lots = $this->query($tenantId, $storeId, $ingredientId)
            ->where('remaining_quantity', '>', 0)
            ->orderByRaw('expires_at IS NULL')
            ->orderBy('expires_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $now = now()->toDateTimeString();
        $expired = '0.000000';
        $available = $previousBalance;
        foreach ($lots as $lot) {
            if ($lot->expires_at !== null && $lot->expires_at <= $now) {
                $expired = bcadd($expired, (string) $lot->remaining_quantity, 6);
            }
        }

        if (bccomp($expired, '0', 6) > 0) {
            $available = bcsub($available, $expired, 6);
            if (bccomp($available, $required, 6) < 0) {
                throw new InsufficientStockException(
                    'Insufficient unexpired ingredient stock for this movement.',
                    'ingredient',
                    $ingredientId,
                    bccomp($available, '0', 6) < 0 ? '0' : $available,
                    $required,
                );
            }
        }

        $earliestExpiry = null;
        $unallocated = $required;
        foreach ($lots as $lot) {
            if ($lot->expires_at !== null && $lot->expires_at <= $now) {
                continue;
            }
            if (bccomp($unallocated, '0', 6) <= 0) {
                break;
            }

            $remaining = (string) $lot->remaining_quantity;
            $allocated = bccomp($remaining, $unallocated, 6) <= 0 ? $remaining : $unallocated;
            $this->query($tenantId, $storeId, $ingredientId)->where('id', $lot->id)->update([
                'remaining_quantity' => bcsub($remaining, $allocated, 6),
                'updated_at' => now(),
            ]);
            $this->recordAllocation($tenantId, (int) $lot->id, $movementId, bcsub('0', $allocated, 6));
            $unallocated = bcsub($unallocated, $allocated, 6);
            $earliestExpiry ??= $lot->expires_at === null ? null : (string) $lot->expires_at;
        }

        return $earliestExpiry;
    }

    public function createPrepOutput(
        int $tenantId,
        int $storeId,
        int $ingredientId,
        int $orderId,
        string $lotNumber,
        string $quantity,
        string $unitCost,
        ?string $expiry,
    ): void {
        DB::table('ingredient_lots')->insert([
            'tenant_id' => $tenantId,
            'store_id' => $storeId,
            'ingredient_id' => $ingredientId,
            'manufacturing_order_id' => $orderId,
            'lot_number' => $lotNumber,
            'quantity' => $quantity,
            'remaining_quantity' => $quantity,
            'unit_cost' => $unitCost,
            'expires_at' => $expiry,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function restore(int $tenantId, int $storeId, int $ingredientId, int $originalMovementId, int $movementId): void
    {
        $allocations = DB::table('ingredient_lot_allocations')
            ->where('tenant_id', $tenantId)
            ->where('ingredient_stock_movement_id', $originalMovementId)
            ->where('quantity_delta', '<', 0)
            ->orderBy('ingredient_lot_id')
            ->get();

        foreach ($allocations as $allocation) {
            $lot = $this->query($tenantId, $storeId, $ingredientId)
                ->where('id', $allocation->ingredient_lot_id)
                ->lockForUpdate()
                ->sole();
            $quantity = bcsub('0', (string) $allocation->quantity_delta, 6);
            $restored = bcadd((string) $lot->remaining_quantity, $quantity, 6);
            if (bccomp($restored, (string) $lot->quantity, 6) > 0) {
                throw new \DomainException('Restoring the movement would overfill its original ingredient lot.');
            }

            $this->query($tenantId, $storeId, $ingredientId)->where('id', $lot->id)->update([
                'remaining_quantity' => $restored,
                'updated_at' => now(),
            ]);
            $this->recordAllocation($tenantId, (int) $lot->id, $movementId, $quantity);
        }
    }

    private function query(int $tenantId, int $storeId, int $ingredientId): Builder
    {
        return DB::table('ingredient_lots')->where('tenant_id', $tenantId)
            ->where('store_id', $storeId)->where('ingredient_id', $ingredientId);
    }

    private function recordAllocation(int $tenantId, int $lotId, int $movementId, string $delta): void
    {
        DB::table('ingredient_lot_allocations')->insert([
            'tenant_id' => $tenantId,
            'ingredient_lot_id' => $lotId,
            'ingredient_stock_movement_id' => $movementId,
            'quantity_delta' => $delta,
            'created_at' => now(),
        ]);
    }
}
