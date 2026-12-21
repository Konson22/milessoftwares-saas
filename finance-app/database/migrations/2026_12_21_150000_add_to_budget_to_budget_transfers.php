<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Budget transfers between cost centres (RFQ 5.4.12): a transfer may move budget from one
 * budget (cost centre, project...) to another budget of the same year. Null keeps the
 * existing meaning: within the one budget. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('budget_transfers', function (Blueprint $table) {
            $table->uuid('to_budget_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('budget_transfers', function (Blueprint $table) {
            $table->dropIndex(['to_budget_id']);
            $table->dropColumn('to_budget_id');
        });
    }
};
