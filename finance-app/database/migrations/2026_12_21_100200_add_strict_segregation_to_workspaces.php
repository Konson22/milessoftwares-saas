<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Strict segregation of duties (RFQ 5.14.05, 5.14.18). Off for organisations that already existed, on for new ones (SetUpWorkspace): the cases
 * the unconditional rules leave open (a request below the approval limit paid
 * by whoever prepared it, a payroll paid by whoever prepared or approved it)
 * are refused too. It never relaxes the rules that always apply.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->boolean('strict_segregation')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->dropColumn('strict_segregation');
        });
    }
};
