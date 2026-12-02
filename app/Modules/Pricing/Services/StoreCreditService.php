<?php

declare(strict_types=1);

namespace App\Modules\Pricing\Services;

use App\Core\Context\TenantContext;
use App\Core\Contracts\TenantActorInterface;
use App\Modules\Customers\Models\Customer;
use App\Modules\Pricing\Enums\StoreCreditLedgerTypeEnum;
use App\Modules\Pricing\Enums\StoreCreditStatusEnum;
use App\Modules\Pricing\Models\StoreCreditAccount;
use App\Modules\Pricing\Models\StoreCreditLedger;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StoreCreditService
{
    public function __construct(
        protected TenantContext $tenantContext
    ) {}

    /**
     * Tambahkan saldo Store Credit (Deposit / Credit Note / Overpayment).
     */
    public function issueStoreCredit(
        Customer $customer,
        string $amount,
        string|StoreCreditLedgerTypeEnum $entryType = StoreCreditLedgerTypeEnum::CREDIT_NOTE_ISSUE,
        ?int $storeId = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?TenantActorInterface $actor = null,
        ?string $idempotencyKey = null
    ): StoreCreditLedger {
        $tenantId = (int) ($customer->tenant_id ?? $this->tenantContext->requireTenantId());

        if ($this->tenantContext->hasTenant() && (int) $customer->tenant_id !== $this->tenantContext->getTenantId()) {
            throw new DomainException('Cannot issue store credit for a customer of another tenant.');
        }

        $issueAmount = bcadd(bc_num($amount), '0', 2);

        if (bccomp($issueAmount, '0.00', 2) <= 0) {
            throw new DomainException('Store Credit issuance amount must be greater than 0.');
        }

        $typeEnum = $entryType instanceof StoreCreditLedgerTypeEnum
            ? $entryType
            : StoreCreditLedgerTypeEnum::from($entryType);

        return $this->tenantContext->runAs($tenantId, $storeId ?? $this->tenantContext->getStoreId(), fn () => DB::transaction(function () use (
            $tenantId,
            $customer,
            $issueAmount,
            $typeEnum,
            $storeId,
            $referenceType,
            $referenceId,
            $actor,
            $idempotencyKey
        ) {
            // Lock or create account
            $account = StoreCreditAccount::where('tenant_id', $tenantId)
                ->where('customer_id', $customer->id)
                ->lockForUpdate()
                ->first();

            if (! $account) {
                $account = StoreCreditAccount::create([
                    'tenant_id' => $tenantId,
                    'customer_id' => $customer->id,
                    'current_balance' => '0.00',
                    'status' => StoreCreditStatusEnum::ACTIVE,
                ]);

                $account = StoreCreditAccount::where('tenant_id', $tenantId)
                    ->where('id', $account->id)
                    ->lockForUpdate()
                    ->firstOrFail();
            }

            $newBalance = bcadd((string) $account->current_balance, $issueAmount, 2);
            $account->current_balance = $newBalance;
            $account->save();

            return StoreCreditLedger::create([
                'tenant_id' => $tenantId,
                'store_credit_account_id' => $account->id,
                'customer_id' => $customer->id,
                'store_id' => $storeId,
                'entry_type' => $typeEnum,
                'amount' => $issueAmount,
                'balance_after' => $newBalance,
                'reference_type' => $referenceType ?: 'MANUAL_DEPOSIT',
                'reference_id' => $referenceId,
                'idempotency_key' => $idempotencyKey ?: 'sc_issue:'.$account->id.':'.(string) Str::uuid(),
                'actor_user_id' => $actor?->getId(),
                'created_at' => Carbon::now(),
            ]);
        }));
    }

    /**
     * Potong saldo Store Credit untuk pembayaran (Pesanan / Invoice AR).
     */
    public function redeemStoreCredit(
        Customer $customer,
        string $amount,
        string|StoreCreditLedgerTypeEnum $entryType = StoreCreditLedgerTypeEnum::REDEEM_ORDER,
        ?int $storeId = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?TenantActorInterface $actor = null,
        ?string $idempotencyKey = null
    ): StoreCreditLedger {
        $tenantId = (int) ($customer->tenant_id ?? $this->tenantContext->requireTenantId());

        if ($this->tenantContext->hasTenant() && (int) $customer->tenant_id !== $this->tenantContext->getTenantId()) {
            throw new DomainException('Cannot redeem store credit for a customer of another tenant.');
        }

        $redeemAmount = bcadd(bc_num($amount), '0', 2);

        if (bccomp($redeemAmount, '0.00', 2) <= 0) {
            throw new DomainException('Store Credit redemption amount must be greater than 0.');
        }

        $typeEnum = $entryType instanceof StoreCreditLedgerTypeEnum
            ? $entryType
            : StoreCreditLedgerTypeEnum::from($entryType);

        return $this->tenantContext->runAs($tenantId, $storeId ?? $this->tenantContext->getStoreId(), fn () => DB::transaction(function () use (
            $tenantId,
            $customer,
            $redeemAmount,
            $typeEnum,
            $storeId,
            $referenceType,
            $referenceId,
            $actor,
            $idempotencyKey
        ) {
            /** @var StoreCreditAccount|null $account */
            $account = StoreCreditAccount::where('tenant_id', $tenantId)
                ->where('customer_id', $customer->id)
                ->lockForUpdate()
                ->first();

            if (! $account || ! $account->isActive()) {
                throw new DomainException('Customer Store Credit account is inactive or not registered.');
            }

            if (bccomp((string) $account->current_balance, $redeemAmount, 2) < 0) {
                throw new DomainException("Insufficient Store Credit balance. Current balance: {$account->current_balance}, required: {$redeemAmount}.");
            }

            $newBalance = bcsub((string) $account->current_balance, $redeemAmount, 2);
            $account->current_balance = $newBalance;
            $account->save();

            return StoreCreditLedger::create([
                'tenant_id' => $tenantId,
                'store_credit_account_id' => $account->id,
                'customer_id' => $customer->id,
                'store_id' => $storeId,
                'entry_type' => $typeEnum,
                'amount' => '-'.$redeemAmount,
                'balance_after' => $newBalance,
                'reference_type' => $referenceType ?: 'ORDER_PAYMENT',
                'reference_id' => $referenceId,
                'idempotency_key' => $idempotencyKey ?: 'sc_redeem:'.$account->id.':'.(string) Str::uuid(),
                'actor_user_id' => $actor?->getId(),
                'created_at' => Carbon::now(),
            ]);
        }));
    }

    /**
     * Dapatkan saldo Store Credit pelanggan saat ini.
     */
    public function getBalance(Customer $customer): string
    {
        $tenantId = (int) ($customer->tenant_id ?? $this->tenantContext->requireTenantId());

        $account = $this->tenantContext->runAs(
            $tenantId,
            $this->tenantContext->getStoreId(),
            fn (): ?StoreCreditAccount => StoreCreditAccount::where('tenant_id', $tenantId)
                ->where('customer_id', $customer->id)
                ->first()
        );

        return $account ? (string) $account->current_balance : '0.00';
    }
}
