<?php

declare(strict_types=1);

namespace App\Modules\Organization\Services;

use App\Core\Contracts\StoreFiscalProfileReader;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class StoreFiscalProfileService implements StoreFiscalProfileReader
{
    public function read(int $tenantId, ?int $storeId, ?int $fallbackCompanyId = null): array
    {
        $store = $storeId === null ? null : Store::query()->where('tenant_id', $tenantId)->find($storeId);
        $companyId = $store->company_id ?? $fallbackCompanyId;
        $isPkp = $companyId === null ? null : $this->resolvePkpStatus($tenantId, $companyId);

        return ['company_id' => $companyId, 'fnb' => $store?->supportsFnb() === true, 'pkp' => $isPkp];
    }

    /**
     * Read the recorded PKP status only when the column exists.
     *
     * A rolling deployment can serve this code before the additive tax
     * registration migration has run. In that window the legacy tax-rate
     * setting remains the safe fallback, and /transaction must not fail with
     * SQLSTATE[42S22].
     */
    private function resolvePkpStatus(int $tenantId, int $companyId): ?bool
    {
        if (! $this->hasPkpColumn()) {
            return null;
        }

        $value = Company::query()->where('tenant_id', $tenantId)->whereKey($companyId)->value('is_pkp');

        return $value === null ? null : (bool) $value;
    }

    private function hasPkpColumn(): bool
    {
        $connection = (new Company)->getConnectionName() ?? (string) config('database.default');
        $database = (string) DB::connection($connection)->getDatabaseName();
        $key = "schema:companies:is_pkp:{$connection}:{$database}";

        return (bool) Cache::remember(
            $key,
            now()->addMinute(),
            static fn (): bool => Schema::hasColumn('companies', 'is_pkp'),
        );
    }
}
