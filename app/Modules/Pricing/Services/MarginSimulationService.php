<?php

declare(strict_types=1);

namespace App\Modules\Pricing\Services;

use App\Modules\Catalog\Models\Product;
use App\Modules\Organization\Models\User;
use App\Modules\Pricing\DataTransferObjects\MarginSimulationResultDto;
use App\Modules\Pricing\Models\PromotionCampaign;
use App\Modules\Pricing\Models\PromotionReward;
use App\Modules\Pricing\Models\PromotionRule;

class MarginSimulationService
{
    /**
     * Menjalankan simulasi dampak marjin kotor terhadap kampanye promosi secara murni read-only.
     *
     * @param  array<int, array{product: Product, quantity: float|int}>  $productsWithQty
     */
    public function simulate(PromotionCampaign $campaign, array $productsWithQty = []): MarginSimulationResultDto
    {
        if (empty($productsWithQty)) {
            $productsWithQty = $this->resolveCandidateProducts($campaign);
        }

        $itemSimulations = [];
        $totalBaselineRev = 0.0;
        $totalBaselineCogs = 0.0;
        $totalProposedRev = 0.0;
        $hasNegativeMargin = false;

        foreach ($productsWithQty as $entry) {
            $product = $entry['product'];
            $qty = max(1.0, (float) $entry['quantity']);

            $unitPrice = (float) ($product->product_price ?? $product->price ?? 0.0);
            $standardCost = (float) ($product->standard_cost ?? $product->cost_price ?? $product->hpp ?? 0.0);

            // Jika standard_cost 0 dan produk punya resep BOM, hitung dari bahan baku
            if ($standardCost <= 0.0 && $product->relationLoaded('ingredients') && $product->ingredients->isNotEmpty()) {
                foreach ($product->ingredients as $ing) {
                    $ingQty = (float) ($ing->pivot?->quantity_required ?? 1.0);
                    $ingCost = (float) ($ing->cost_per_unit ?? 0.0);
                    $standardCost += $ingQty * $ingCost;
                }
            }

            $discountAmount = $this->calculateProductDiscountFromCampaign($campaign, $product, $unitPrice);
            $discountedPrice = max(0.0, (float) bcsub((string) $unitPrice, $discountAmount, 2));

            $lineBaselineRev = round($unitPrice * $qty, 2);
            $lineProposedRev = round($discountedPrice * $qty, 2);
            $lineCogs = round($standardCost * $qty, 2);
            $lineProposedProfit = round($lineProposedRev - $lineCogs, 2);

            $lineProposedMarginPct = $lineProposedRev > 0.0
                ? round(($lineProposedProfit / $lineProposedRev) * 100, 2)
                : ($lineProposedProfit < 0 ? -100.0 : 0.0);

            $isNegative = $discountedPrice < $standardCost || $lineProposedProfit < 0;
            if ($isNegative) {
                $hasNegativeMargin = true;
            }

            $totalBaselineRev += $lineBaselineRev;
            $totalBaselineCogs += $lineCogs;
            $totalProposedRev += $lineProposedRev;

            $itemSimulations[] = [
                'product_id' => (int) $product->id,
                'product_name' => (string) ($product->product_name ?? $product->name ?? 'Produk'),
                'unit_price' => $unitPrice,
                'standard_cost' => $standardCost,
                'discount_amount' => (float) $discountAmount,
                'discounted_price' => $discountedPrice,
                'estimated_qty' => $qty,
                'baseline_revenue' => $lineBaselineRev,
                'proposed_revenue' => $lineProposedRev,
                'cogs' => $lineCogs,
                'proposed_gross_profit' => $lineProposedProfit,
                'proposed_margin_percent' => $lineProposedMarginPct,
                'is_negative_margin' => $isNegative,
            ];
        }

        $baselineGrossProfit = round($totalBaselineRev - $totalBaselineCogs, 2);
        $baselineMarginPercent = $totalBaselineRev > 0.0
            ? round(($baselineGrossProfit / $totalBaselineRev) * 100, 2)
            : 0.0;

        $proposedGrossProfit = round($totalProposedRev - $totalBaselineCogs, 2);
        $proposedMarginPercent = $totalProposedRev > 0.0
            ? round(($proposedGrossProfit / $totalProposedRev) * 100, 2)
            : ($proposedGrossProfit < 0 ? -100.0 : 0.0);

        $discountExposure = round($totalBaselineRev - $totalProposedRev, 2);
        $profitVariance = round($proposedGrossProfit - $baselineGrossProfit, 2);
        $isOverallNegative = $proposedGrossProfit < 0;
        $requiresOwnerOverride = $isOverallNegative || $hasNegativeMargin;

        return new MarginSimulationResultDto(
            baselineRevenue: $totalBaselineRev,
            baselineCogs: $totalBaselineCogs,
            baselineGrossProfit: $baselineGrossProfit,
            baselineMarginPercent: $baselineMarginPercent,
            proposedRevenue: $totalProposedRev,
            proposedCogs: $totalBaselineCogs,
            proposedGrossProfit: $proposedGrossProfit,
            proposedMarginPercent: $proposedMarginPercent,
            discountExposure: $discountExposure,
            profitVariance: $profitVariance,
            hasNegativeMarginItems: $hasNegativeMargin,
            isOverallNegativeMargin: $isOverallNegative,
            requiresOwnerOverride: $requiresOwnerOverride,
            itemSimulations: $itemSimulations
        );
    }

    /**
     * Memvalidasi apakah kampanye dapat dipublikasikan (Negative Margin Guard).
     *
     * @param  array<int, array{product: Product, quantity: float|int}>  $productsWithQty
     */
    public function canPublish(PromotionCampaign $campaign, User $actor, array $productsWithQty = []): bool
    {
        $simulation = $this->simulate($campaign, $productsWithQty);

        if (! $simulation->requiresOwnerOverride) {
            return true;
        }

        // Jika marjin negatif: hanya aktor dengan peran 'Owner' yang boleh melakukan override publikasi
        return strcasecmp((string) $actor->role?->name, 'Owner') === 0;
    }

    /**
     * Hitung estimasi diskon per unit produk berdasarkan aturan kampanye.
     */
    protected function calculateProductDiscountFromCampaign(PromotionCampaign $campaign, Product $product, string|int|float $unitPrice): string
    {
        $maxDiscount = '0.00';

        foreach ($campaign->rules as $rule) {
            /** @var PromotionRule $rule */
            // Periksa apakah produk cocok dengan aturan
            $triggerProductIds = is_array($rule->trigger_product_ids) ? $rule->trigger_product_ids : [];
            $triggerCategoryIds = is_array($rule->trigger_category_ids) ? $rule->trigger_category_ids : [];

            $isProductMatch = empty($triggerProductIds) || in_array($product->id, $triggerProductIds);
            $isCategoryMatch = empty($triggerCategoryIds) || in_array($product->category_id, $triggerCategoryIds);

            if (! $isProductMatch && ! $isCategoryMatch) {
                continue;
            }

            foreach ($rule->rewards as $reward) {
                /** @var PromotionReward $reward */
                $unit = bcadd((string) $unitPrice, '0', 2);
                $discount = '0.00';
                switch ($reward->reward_type) {
                    case 'PERCENTAGE_DISCOUNT':
                        $pct = bcadd((string) $reward->discount_percentage, '0', 4);
                        $discount = bcadd(bcdiv(bcmul($unit, $pct, 6), '100', 6), '0', 2);
                        if (bccomp((string) $reward->max_discount_amount, '0', 2) > 0
                            && bccomp($discount, (string) $reward->max_discount_amount, 2) > 0) {
                            $discount = bcadd((string) $reward->max_discount_amount, '0', 2);
                        }
                        break;
                    case 'FIXED_AMOUNT_DISCOUNT':
                        $fixed = bcadd((string) $reward->discount_fixed_amount, '0', 2);
                        $discount = bccomp($unit, $fixed, 2) < 0 ? $unit : $fixed;
                        break;
                    case 'FREE_PRODUCT':
                        $discount = $unit;
                        break;
                    case 'SPECIAL_PRICE_PRODUCT':
                        if ($reward->reward_product_id == $product->id && bccomp((string) $reward->reward_product_discount_percent, '0', 4) > 0) {
                            $discount = bcadd(bcdiv(bcmul($unit, bcadd((string) $reward->reward_product_discount_percent, '0', 4), 6), '100', 6), '0', 2);
                        }
                        break;
                }
                if (bccomp($discount, $maxDiscount, 2) > 0) {
                    $maxDiscount = $discount;
                }
            }
        }
        $unit = bcadd((string) $unitPrice, '0', 2);

        return bccomp($maxDiscount, $unit, 2) > 0 ? $unit : $maxDiscount;
    }

    /**
     * Resolusi produk-produk target dari kampanye jika tidak dioper manual.
     *
     * @return array<int, array{product: Product, quantity: float}>
     */
    protected function resolveCandidateProducts(PromotionCampaign $campaign): array
    {
        $productIds = [];
        foreach ($campaign->rules as $rule) {
            if (! empty($rule->trigger_product_ids)) {
                $productIds = array_merge($productIds, $rule->trigger_product_ids);
            }
        }

        $query = Product::where('tenant_id', $campaign->tenant_id)->where('is_active', true);
        if ($productIds !== []) {
            $query->whereIn('id', array_unique($productIds));
        } else {
            $query->limit(10);
        }

        $products = $query->get();
        $result = [];
        foreach ($products as $p) {
            $result[] = [
                'product' => $p,
                'quantity' => 10.0,
            ];
        }

        return $result;
    }
}
