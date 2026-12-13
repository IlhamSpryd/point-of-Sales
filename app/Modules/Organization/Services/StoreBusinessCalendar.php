<?php

declare(strict_types=1);

namespace App\Modules\Organization\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class StoreBusinessCalendar
{
    /** @return array{date: string, timezone: string, cutoff: string} */
    public function snapshot(int $tenantId, int $storeId, CarbonInterface $occurredAt): array
    {
        $store = DB::table('stores')->where('tenant_id', $tenantId)->where('id', $storeId)
            ->sharedLock()->first(['timezone', 'business_date_cutoff']);
        $timezone = $store->timezone ?? '';
        $cutoff = $store->business_date_cutoff ?? '';
        if (! in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)
            || ! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $cutoff)) {
            throw ValidationException::withMessages(['store' => 'Zona waktu atau cutoff tanggal bisnis cabang belum valid.']);
        }

        $local = CarbonImmutable::instance($occurredAt)->setTimezone($timezone);
        $businessDay = $local->format('H:i') < $cutoff ? $local->subDay() : $local;

        return ['date' => $businessDay->toDateString(), 'timezone' => $timezone, 'cutoff' => $cutoff];
    }
}
