<?php

declare(strict_types=1);

namespace App\Modules\Sales\Application\Services;

use Illuminate\Support\Facades\DB;

/**
 * Membaca pemakaian kuota diskon dari koneksi autocommit terpisah.
 *
 * Transaksi checkout (termasuk transaksi luar di Livewire) memakai snapshot
 * REPEATABLE READ. COUNT pada koneksi utama dapat melihat snapshot basi ketika
 * checkout paralel baru saja commit redemption. Lock baris diskon menyerialkan
 * checkout voucher yang sama, sehingga probe autocommit ini selalu membaca
 * state yang sudah commit tanpa memicu error "record has changed" MariaDB.
 */
class DiscountQuotaProbe
{
    public const CONNECTION = 'discount_quota_probe';

    public function appliedCount(int $discountId, string $status): int
    {
        $this->ensureConnection();

        $redemption = new \App\Modules\Pricing\Models\DiscountRedemption;
        $redemption->setConnection(self::CONNECTION);

        return $redemption->newQuery()
            ->useWritePdo()
            ->where('discount_id', $discountId)
            ->where('status', $status)
            ->count();
    }

    private function ensureConnection(): void
    {
        if (config('database.connections.'.self::CONNECTION) !== null) {
            return;
        }

        config([
            'database.connections.'.self::CONNECTION => DB::connection()->getConfig(),
        ]);
    }
}
