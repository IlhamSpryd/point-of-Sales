<?php

declare(strict_types=1);

namespace App\Modules\Integration\Services;

use App\Core\Context\TenantContext;
use App\Core\Contracts\OfdSettlementPosting;
use App\Core\Contracts\StoreFiscalProfileReader;
use App\Core\Contracts\TenantActorInterface;
use App\Modules\Integration\Models\OfdChannelConfig;
use App\Platform\Authorization\AbilityEvaluator;
use App\Platform\Tenancy\TenantContextResolver;
use DomainException;
use Illuminate\Support\Facades\DB;

final class OfdPayoutSettlementService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly TenantContextResolver $resolver,
        private readonly AbilityEvaluator $abilities,
        private readonly StoreFiscalProfileReader $profiles,
        private readonly OfdSettlementPosting $posting,
    ) {}

    /** @param array{merchant_id: string, payout_reference: string, bank_reference: string, currency: string, amount: string, legs: list<array{order_reference: string, capture: string, fee: string, promotion: string, refund: string, chargeback: string, payout: string}>} $data */
    public function settle(TenantActorInterface $actor, string $provider, array $data, string $raw, string $timestamp, string $signature): bool
    {
        $tenantId = $this->resolver->tenantId(actor: $actor);
        abort_unless($actor->getTenantId() === $tenantId, 403);

        return DB::transaction(function () use ($actor, $provider, $data, $raw, $timestamp, $signature, $tenantId): bool {
            $channels = OfdChannelConfig::allStores()->where('tenant_id', $tenantId)
                ->where('provider', $provider)->where('merchant_id', $data['merchant_id'])
                ->where('is_active', true)->orderBy('id')->limit(2)->lockForUpdate()->get();
            $channel = $channels->first();
            abort_unless($channels->count() === 1 && $channel !== null && filled($channel->signing_secret), 401);
            $expected = hash_hmac('sha256', "ofd-payout:{$provider}:{$timestamp}:{$raw}", (string) $channel->signing_secret);
            abort_unless(hash_equals($expected, $signature), 401);

            try {
                $storeId = $this->resolver->storeId(['store_id' => $channel->store_id], $actor);
            } catch (DomainException) {
                abort(403);
            }
            abort_if($storeId === null, 403);
            $companyId = $this->profiles->read($tenantId, $storeId)['company_id'];
            abort_unless($companyId !== null && $this->abilities->can($actor, 'finance.reconcile', [
                'tenant_id' => $tenantId, 'company_id' => $companyId, 'store_id' => $storeId,
            ]), 403);

            return $this->context->runAs(
                $tenantId,
                $storeId,
                fn (): bool => $this->posting->settleVerified($tenantId, $storeId, $companyId, $provider, $data),
                $companyId,
            );
        }, attempts: 3);
    }
}
