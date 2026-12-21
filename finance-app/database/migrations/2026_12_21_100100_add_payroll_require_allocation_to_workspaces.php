<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Everyone is allocated" (RFQ 5.9.10): when on, a payroll run is refused while
 * anyone paid has no allocation lines. Off by default, so organisations that
 * leave some pay untagged keep working as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->boolean('payroll_require_allocation')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->dropColumn('payroll_require_allocation');
        });
    }
};
