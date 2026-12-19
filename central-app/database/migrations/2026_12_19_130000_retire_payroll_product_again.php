<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Payroll is part of Finance again (ADR-0045, superseding ADR-0010): the
 * standalone Payroll product is retired once more (kept: plans may point at
 * it) and no bundle offers it. No organization holds the payroll application.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('erp_products')->where('code', 'payroll')->update(['status' => 'retired', 'updated_at' => now()]);
        DB::table('erp_product_applications')
            ->whereIn('application_id', DB::table('applications')->where('code', 'payroll')->select('id'))
            ->delete();
    }

    public function down(): void
    {
        DB::table('erp_products')->where('code', 'payroll')->update(['status' => 'planned', 'updated_at' => now()]);
    }
};
