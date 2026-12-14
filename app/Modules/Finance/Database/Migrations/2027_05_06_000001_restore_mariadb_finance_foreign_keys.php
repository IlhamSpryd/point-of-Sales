<?php

declare(strict_types=1);

use App\Modules\Finance\Database\FinanceForeignKeys;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            FinanceForeignKeys::restoreMissing();
        }
    }

    public function down(): void
    {
        // These constraints are part of the earlier schema contract; rolling back must not remove them.
    }
};
