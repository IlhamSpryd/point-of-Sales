<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Livewire\Finance\AccountingPeriodManager;
use App\Livewire\Finance\FixedAssetManager;
use App\Modules\Organization\Models\Role;
use App\Modules\Organization\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LivewireFinanceMutationAuthorizationTest extends TestCase
{
    use DatabaseTransactions;

    #[DataProvider('restrictedActions')]
    public function test_finance_viewer_cannot_mutate_from_livewire(string $component, string $action, array $arguments): void
    {
        $role = Role::create([
            'tenant_id' => $this->defaultTenant->id,
            'name' => 'Finance',
            'permissions' => ['finance.fixed_assets.view', 'finance.period.view'],
        ]);
        $viewer = User::factory()->create(['tenant_id' => $this->defaultTenant->id, 'role_id' => $role->id]);

        Livewire::actingAs($viewer)->test($component)->assertOk()->call($action, ...$arguments)->assertForbidden();
    }

    public static function restrictedActions(): array
    {
        return [
            'create asset' => [FixedAssetManager::class, 'saveAsset', []],
            'activate asset' => [FixedAssetManager::class, 'activateAsset', [0]],
            'generate periods' => [AccountingPeriodManager::class, 'generateFiscalYearPeriods', []],
            'soft close' => [AccountingPeriodManager::class, 'softClose', [0]],
            'hard close' => [AccountingPeriodManager::class, 'hardClose', [0]],
            'lock' => [AccountingPeriodManager::class, 'lock', [0]],
        ];
    }
}
