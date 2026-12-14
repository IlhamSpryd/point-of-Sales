<?php

declare(strict_types=1);

namespace Tests\Feature\Configuration;

use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Services\StoreFiscalProfileService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class StoreFiscalProfileFallbackTest extends TestCase
{
    use DatabaseTransactions;

    public function test_missing_pkp_column_degrades_to_unknown_without_querying_the_column(): void
    {
        Cache::flush();

        $tenantId = (int) $this->defaultTenant->id;
        $companyId = (int) Company::query()->where('tenant_id', $tenantId)->value('id');

        Schema::shouldReceive('hasColumn')
            ->once()
            ->with('companies', 'is_pkp')
            ->andReturnFalse();

        $profile = app(StoreFiscalProfileService::class)->read($tenantId, null, $companyId);

        self::assertSame($companyId, $profile['company_id']);
        self::assertFalse($profile['fnb']);
        self::assertNull($profile['pkp']);
    }
}
