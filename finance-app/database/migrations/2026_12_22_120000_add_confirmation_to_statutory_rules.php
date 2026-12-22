<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who confirmed a set of payroll tax and social security rates against the law, when, and from
 * which source (RFQ 5.5.11, 5.9.06, 5.9.07). Existing rules stay "not confirmed". Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_statutory_rules', function (Blueprint $table) {
            $table->uuid('confirmed_by')->nullable();
            $table->date('confirmed_on')->nullable();
            $table->string('source_note', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payroll_statutory_rules', function (Blueprint $table) {
            $table->dropColumn(['confirmed_by', 'confirmed_on', 'source_note']);
        });
    }
};
