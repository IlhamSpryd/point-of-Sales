<?php

declare(strict_types=1);

namespace App\Modules\Sales\Domain\Services;

use App\Core\Context\TenantContext;
use App\Core\Contracts\StoreFiscalProfileReader;
use App\Modules\Catalog\Models\Product;
use App\Modules\Inventory\Models\Modifier;
use App\Modules\Organization\Models\Setting;
use App\Modules\Pricing\Services\CatalogPriceResolverService;
use App\Platform\Configuration\TypedConfigService;
use Illuminate\Validation\ValidationException;

/**
 * Pure calculation domain service for order subtotals, tax, discounts, and item line pricing (ADR-106 / ADR-108).
 */
class OrderTotalsCalculatorService
{
    /**
     * Calculate order tax, service charge, and rounded total using BCMath / Money value semantics.
     *
     * @return array{tax_amount: int, total_amount: int, dpp_amount: int, service_charge_amount: int, rounding_adjustment: int, tax_treatment: ?string}
     */
    public function calculateOrderTotals(
        string|int|float $subtotalAmount,
        string|int|float $discountAmount = 0,
        string|int|float $serviceChargeAmount = 0,
        ?bool $taxInclusive = null,
        ?int $storeId = null,
        bool $tableService = false,
    ): array {
        $subtotalStr = bcadd((string) $subtotalAmount, '0', 4);
        $discountStr = bcadd((string) $discountAmount, '0', 4);

        $dppStr = bccomp($subtotalStr, $discountStr, 4) > 0
            ? bcsub($subtotalStr, $discountStr, 4)
            : '0.0000';

        $tenantId = app(TenantContext::class)->getTenantId();

        // 1. Service Charge Calculation
        $scRateStr = $tenantId !== null
            ? (string) Setting::get('service_charge_rate', '0.0')
            : '0.0';

        $scInputStr = bcadd((string) $serviceChargeAmount, '0', 4);
        if (bccomp($scInputStr, '0.0000', 4) > 0) {
            $scAmountStr = $scInputStr;
        } elseif (bccomp($scRateStr, '0.0', 4) > 0) {
            $scAmountStr = bcmul($dppStr, $scRateStr, 4);
        } else {
            $scAmountStr = '0.0000';
        }
        $scAmountInt = (int) self::roundHalfUp($scAmountStr, 0);

        // 2. Tax Calculation
        [$taxTreatment, $taxRateStr] = $this->resolveTax($tenantId, $storeId, $tableService);

        $isTaxInclusive = $taxInclusive ?? ($tenantId !== null ? (bool) Setting::get('tax_inclusive', false) : false);
        $amountBeforeTax = bcadd($dppStr, (string) $scAmountInt, 4);
        $taxBase = $taxTreatment === 'pbjt' ? $amountBeforeTax : $dppStr;

        if ($isTaxInclusive) {
            $divisor = bcadd('1', $taxRateStr, 6);
            $dppExTax = bccomp($divisor, '0', 6) > 0 ? bcdiv($taxBase, $divisor, 4) : $taxBase;
            $taxAmountRaw = bcsub($taxBase, $dppExTax, 4);
            $taxAmountInt = (int) self::roundHalfUp($taxAmountRaw, 0);
            $unroundedTotal = (int) self::roundHalfUp($amountBeforeTax, 0);
            $reportedBase = $taxTreatment === null ? $dppStr : $dppExTax;
        } else {
            $taxAmountRaw = bcmul($taxBase, $taxRateStr, 4);
            $taxAmountInt = (int) self::roundHalfUp($taxAmountRaw, 0);
            $unroundedTotal = (int) self::roundHalfUp(bcadd($amountBeforeTax, (string) $taxAmountInt, 4), 0);
            $reportedBase = $taxBase;
        }

        // 3. Cash Rounding
        $roundingValue = $tenantId !== null
            ? (int) Setting::get('rounding_value', config('pos.rounding_value', 100))
            : (int) config('pos.rounding_value', 100);

        $roundingBehavior = $tenantId !== null
            ? (string) Setting::get('rounding_behavior', config('pos.rounding_behavior', 'ROUND_NEAREST'))
            : (string) config('pos.rounding_behavior', 'ROUND_NEAREST');

        if ($roundingValue <= 0 || $roundingBehavior === 'NONE') {
            return [
                'tax_amount' => $taxAmountInt,
                'total_amount' => $unroundedTotal,
                'dpp_amount' => (int) self::roundHalfUp($reportedBase, 0),
                'tax_treatment' => $taxTreatment,
                'service_charge_amount' => $scAmountInt,
                'rounding_adjustment' => 0,
            ];
        }

        $roundedTotal = (int) match ($roundingBehavior) {
            'ROUND_NEAREST' => self::roundToNearestMultiple($unroundedTotal, $roundingValue),
            'ROUND_UP' => (int) (ceil($unroundedTotal / $roundingValue) * $roundingValue),
            'ROUND_DOWN' => (int) (floor($unroundedTotal / $roundingValue) * $roundingValue),
            default => $unroundedTotal,
        };

        $roundingAdjustment = $roundedTotal - $unroundedTotal;

        return [
            'tax_amount' => $taxAmountInt,
            'total_amount' => $roundedTotal,
            'dpp_amount' => (int) self::roundHalfUp($reportedBase, 0),
            'tax_treatment' => $taxTreatment,
            'service_charge_amount' => $scAmountInt,
            'rounding_adjustment' => $roundingAdjustment,
        ];
    }

    /** @return array{?string, string} */
    private function resolveTax(?int $tenantId, ?int $storeId, bool $tableService): array
    {
        $context = app(TenantContext::class);
        $storeId ??= $context->getStoreId();
        $profile = $tenantId === null ? ['company_id' => null, 'fnb' => false, 'pkp' => null]
            : app(StoreFiscalProfileReader::class)->read($tenantId, $storeId, $context->getCompanyId());
        if ($tableService && $profile['fnb']) {
            return ['pbjt', '0.10'];
        }

        if ($profile['pkp'] === false) {
            return ['non_pkp', '0.00'];
        }

        $ppnRate = (string) app(TypedConfigService::class)->get('tax.default_ppn_rate', $profile['company_id']);
        $rate = bcdiv($ppnRate, '100', 6);
        if ($profile['pkp'] === true) {
            return ['ppn', $rate];
        }

        return [null, $tenantId === null ? $rate : (string) Setting::get('tax_rate', $rate)];
    }

    /**
     * Half-up rounding of a decimal string using integer string arithmetic only (no float cast).
     */
    private static function roundHalfUp(string $value, int $scale): string
    {
        $value = bcadd($value, '0', $scale + 1);
        $negative = str_starts_with($value, '-');
        $abs = $negative ? substr($value, 1) : $value;

        $factor = (int) (10 ** $scale);
        $scaled = bcmul($abs, (string) $factor, 1);
        [$integer, $fraction] = array_pad(explode('.', $scaled, 2), 2, '0');

        $result = (int) $fraction >= 5 ? bcadd($integer, '1', 0) : $integer;

        return ($negative && bccomp($abs, '0', $scale + 1) > 0 ? '-' : '').$result;
    }

    /**
     * Round an integer amount to the nearest multiple of $multiple, half-up.
     */
    private static function roundToNearestMultiple(int $amount, int $multiple): int
    {
        if ($multiple <= 0) {
            return $amount;
        }

        $quotient = intdiv($amount, $multiple);
        $remainder = $amount - ($quotient * $multiple);

        if ($remainder * 2 >= $multiple) {
            $quotient++;
        }

        return $quotient * $multiple;
    }

    /**
     * Resolve order item line details, price, modifiers, and subtotal.
     *
     * @param  array<int, int|string>  $modifierIds
     * @return array<string, mixed>
     */
    public function resolveOrderItemLine(
        Product $product,
        array $modifierIds,
        int $qty,
        ?string $notes,
        ?int $variantId = null,
        ?int $customerId = null,
        ?string $channel = 'pos_cashier',
        ?float $customPrice = null,
        ?int $uomId = null
    ): array {
        $productGroups = $product->modifierGroups;
        $requiredGroupIds = $productGroups->where('is_required', true)->pluck('id');

        $selectedModifiers = Modifier::whereIn('id', $modifierIds)->get();
        $selectedGroupIds = $selectedModifiers->pluck('modifier_group_id')->unique();

        foreach ($requiredGroupIds as $groupId) {
            if (! $selectedGroupIds->contains($groupId)) {
                throw ValidationException::withMessages([
                    'items' => "Required options for {$product->product_name} are incomplete.",
                ]);
            }
        }

        $productGroupIds = $productGroups->pluck('id');
        $foreignModifiers = $selectedModifiers->reject(
            fn ($m) => $productGroupIds->contains($m->modifier_group_id)
        );
        if ($foreignModifiers->isNotEmpty()) {
            throw ValidationException::withMessages([
                'items' => "One or more selected variants are not available for {$product->product_name}.",
            ]);
        }

        foreach ($productGroups as $group) {
            $selectedForGroup = $selectedModifiers->where('modifier_group_id', $group->id)->count();
            if ($group->selection_type === 'single' && $selectedForGroup > 1) {
                throw ValidationException::withMessages(['items' => "Only one option may be selected for {$group->name} on {$product->product_name}."]);
            }
        }

        $storeId = app(TenantContext::class)->getStoreId();
        $baseProductPrice = app(CatalogPriceResolverService::class)->resolvePrice(
            product: $product,
            storeId: $storeId,
            variantId: $variantId,
            quantity: $qty,
            customerId: $customerId,
            loyaltyTierId: null,
            channel: $channel,
            uomId: $uomId,
            customPrice: $customPrice
        );
        $extraPrice = $selectedModifiers->sum('extra_price');
        $unitPrice = bcadd((string) $baseProductPrice, bcadd((string) $extraPrice, '0', 2), 2);
        $lineSubtotal = bcmul($unitPrice, (string) $qty, 2);

        return [
            'product_id' => $product->id,
            'product_variant_id' => $variantId,
            'uom_id' => $uomId,
            'product_name' => $product->product_name,
            'qty' => $qty,
            'order_price' => $unitPrice,
            'order_subtotal' => $lineSubtotal,
            'notes' => $notes,
            'preparation_status' => 'pending',
            'options' => $selectedModifiers->map(fn ($m) => [
                'modifier_id' => $m->id, 'name' => $m->name, 'extra_price' => $m->extra_price,
            ])->values()->toArray(),
        ];
    }

    /**
     * Scaled comparison helper.
     */
    public function compareScaled(string|float $a, string|float $b, int $scale = 4): int
    {
        return bccomp(bcadd((string) $a, '0', $scale), bcadd((string) $b, '0', $scale), $scale);
    }
}
