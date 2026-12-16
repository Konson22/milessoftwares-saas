<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Budget control (App\Finance\BudgetControl): when on, spending that would
 * take an expense account over its budget for the year is refused unless
 * someone allowed to set budgets overrides it with a reason. Off by default,
 * so nothing changes for organizations until they switch it on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->boolean('budget_control')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->dropColumn('budget_control');
        });
    }
};
