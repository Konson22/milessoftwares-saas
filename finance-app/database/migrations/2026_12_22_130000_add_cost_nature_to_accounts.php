<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether an expense account is a direct (programme) or indirect (overhead) cost, for the direct
 * and indirect expenditure report (RFQ 5.2.11). Blank means not classified. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->string('cost_nature', 8)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn('cost_nature');
        });
    }
};
