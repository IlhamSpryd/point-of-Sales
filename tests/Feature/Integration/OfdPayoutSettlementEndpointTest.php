<?php

declare(strict_types=1);

namespace Tests\Feature\Integration;

use App\Core\Context\TenantContext;
use App\Enums\OrderStatus;
use App\Modules\Finance\Models\AccountingPeriod;
use App\Modules\Finance\Models\BankStatement;
use App\Modules\Finance\Models\BankStatementLine;
use App\Modules\Finance\Models\CashBankAccount;
use App\Modules\Finance\Models\ChartOfAccount;
use App\Modules\Finance\Models\FinancialEventOutbox;
use App\Modules\Finance\Models\JournalEntry;
use App\Modules\Finance\Services\FinancialOutboxDispatcherService;
use App\Modules\Finance\Services\PostingEngineService;
use App\Modules\Integration\Models\OfdChannelConfig;
use App\Modules\Organization\Models\Role;
use App\Modules\Organization\Models\User;
use App\Modules\Sales\Models\Order;
use App\Modules\Sales\Models\Payment;
use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\DefaultPostingRulesSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class OfdPayoutSettlementEndpointTest extends TestCase
{
    use DatabaseTransactions;

    private const URL = '/api/v1/ofd/grabfood/payouts/settled';

    public function test_settlement_requires_a_sanctum_identity(): void
    {
        $this->postJson(self::URL, [])->assertUnauthorized();
    }

    public function test_signed_settlement_posts_once_and_exactly_clears_the_attributed_receivable(): void
    {
        [$token, $signingSecret, $recognition] = $this->settlementFixture();
        $payload = [
            'merchant_id' => 'synthetic-merchant', 'currency' => 'IDR',
            'payout_reference' => 'SYNTHETIC-PAYOUT-1', 'bank_reference' => 'SYNTHETIC-BANK-1',
            'amount' => '48000.00',
            'legs' => [[
                'order_reference' => 'SYNTHETIC-ORDER-1', 'capture' => '66000.00',
                'fee' => '12000.00', 'promotion' => '6000.00', 'refund' => '0.00',
                'chargeback' => '0.00', 'payout' => '48000.00',
            ]],
        ];

        $this->signedPost($payload, $token, Str::random(40))->assertUnauthorized();
        $variance = $payload;
        $variance['amount'] = '48001.00';
        $this->signedPost($variance, $token, $signingSecret)->assertUnprocessable();
        $this->assertDatabaseMissing('financial_event_outboxes', ['event_type' => 'ofd.payout.settled', 'tenant_id' => $this->defaultTenant->id]);

        $this->signedPost($payload, $token, $signingSecret)->assertCreated()->assertJsonPath('status', 'settled');
        $this->signedPost($payload, $token, $signingSecret)->assertOk()->assertJsonPath('status', 'already_settled');

        app(TenantContext::class)->runAs($this->defaultTenant->id, $this->defaultStore->id, function () use ($recognition): void {
            $payout = FinancialEventOutbox::query()->where('event_type', 'ofd.payout.settled')->sole();
            self::assertNotNull($payout->journal_entry_id);
            $clearing = ChartOfAccount::query()->where('account_code', '1125')->sole();
            $balance = DB::table('journal_lines')->where('tenant_id', $this->defaultTenant->id)
                ->whereIn('journal_entry_id', [$recognition->id, $payout->journal_entry_id])
                ->where('account_id', $clearing->id)
                ->selectRaw('SUM(debit_amount - credit_amount) AS balance')->value('balance');
            self::assertSame('0.00', (string) $balance);
        });

        $this->signedPost(array_replace($payload, ['payout_reference' => 'SYNTHETIC-PAYOUT-2']), $token, $signingSecret)
            ->assertConflict();
    }

    /** @return array{string, string, JournalEntry} */
    private function settlementFixture(): array
    {
        $tenantId = $this->defaultTenant->id;
        $storeId = $this->defaultStore->id;
        $companyId = app(TenantContext::class)->requireCompanyId();
        $this->defaultStore->forceFill(['company_id' => $companyId])->save();
        $role = Role::query()->firstOrCreate(['tenant_id' => $tenantId, 'name' => 'Owner'], ['is_admin' => true]);
        $actor = User::factory()->create(['tenant_id' => $tenantId, 'role_id' => $role->id, 'is_active' => true]);
        $token = $actor->createToken('synthetic payout', ['ofd:payouts:settle'])->plainTextToken;
        $signingSecret = Str::random(48);
        OfdChannelConfig::create([
            'tenant_id' => $tenantId, 'store_id' => $storeId, 'provider' => 'grabfood',
            'merchant_id' => 'synthetic-merchant', 'signing_secret' => $signingSecret, 'is_active' => true,
        ]);

        app(ChartOfAccountsSeeder::class)->seedForTenant($tenantId);
        app(DefaultPostingRulesSeeder::class)->seedForTenant($tenantId);
        AccountingPeriod::create([
            'tenant_id' => $tenantId, 'period_code' => now()->format('Y-m'),
            'start_date' => now()->startOfMonth()->toDateString(), 'end_date' => now()->endOfMonth()->toDateString(),
            'fiscal_year' => now()->year, 'period_number' => now()->month,
            'status' => 'OPEN', 'is_reconciled' => false,
        ]);
        $order = Order::forceCreate([
            'tenant_id' => $tenantId, 'store_id' => $storeId, 'company_id' => $companyId,
            'user_id' => $actor->id, 'order_code' => 'SYNTHETIC-ORDER', 'order_date' => now()->toDateString(),
            'idempotency_key' => (string) Str::uuid(), 'order_type' => 'takeaway', 'order_channel' => 'grabfood',
            'external_order_id' => 'SYNTHETIC-ORDER-1', 'order_status' => OrderStatus::Paid, 'payment_method' => 'ewallet',
            'subtotal_amount' => 60000, 'tax_amount' => 6000, 'order_amount' => 66000,
            'platform_commission_amount' => '12000.00', 'merchant_promo_subsidy' => '6000.00', 'net_payout_amount' => '48000.00',
        ]);
        Payment::forceCreate([
            'tenant_id' => $tenantId, 'store_id' => $storeId, 'order_id' => $order->id,
            'payment_method' => 'ewallet', 'amount' => 66000, 'amount_tendered' => 66000,
            'change_amount' => 0, 'status' => 'captured', 'captured_at' => now(), 'idempotency_key' => (string) Str::uuid(),
        ]);
        $event = app(FinancialOutboxDispatcherService::class)->dispatchOfdOrderCompleted($order, '12000.00', '6000.00');
        $recognition = app(PostingEngineService::class)->processOutboxEvent($event);

        $bank = CashBankAccount::create([
            'tenant_id' => $tenantId, 'store_id' => $storeId, 'account_code' => 'SYNTHETIC-BANK',
            'account_name' => 'Synthetic bank', 'account_type' => 'BANK_ACCOUNT',
            'gl_account_id' => ChartOfAccount::query()->where('account_code', '1110')->sole()->id,
            'currency_code' => 'IDR', 'is_active' => true,
        ]);
        $statement = BankStatement::create([
            'tenant_id' => $tenantId, 'cash_bank_account_id' => $bank->id, 'statement_number' => 'SYNTHETIC-STMT',
            'statement_date' => now()->toDateString(), 'opening_balance' => '0.00', 'closing_balance' => '48000.00',
        ]);
        BankStatementLine::create([
            'tenant_id' => $tenantId, 'cash_bank_account_id' => $bank->id, 'bank_statement_id' => $statement->id,
            'line_number' => 1, 'value_date' => now()->toDateString(), 'external_reference' => 'SYNTHETIC-BANK-1',
            'credit_amount' => '48000.00', 'debit_amount' => '0.00', 'running_balance' => '48000.00',
            'line_fingerprint_hash' => hash('sha256', $statement->id.':line:1'), 'match_status' => 'UNMATCHED',
        ]);

        return [$token, $signingSecret, $recognition];
    }

    /** @param array<string, mixed> $payload */
    private function signedPost(array $payload, string $token, string $signingSecret): TestResponse
    {
        $content = json_encode($payload, JSON_THROW_ON_ERROR);
        $timestamp = (string) time();

        return $this->call('POST', self::URL, server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$token, 'HTTP_X_TIMESTAMP' => $timestamp,
            'HTTP_X_SIGNATURE' => hash_hmac('sha256', "ofd-payout:grabfood:{$timestamp}:{$content}", $signingSecret),
        ], content: $content);
    }
}
