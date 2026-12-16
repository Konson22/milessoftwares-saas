<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Budget versions and scopes (App\Finance\Budgets): original, revised (a
 * copy of an approved budget that replaces it once approved) or forecast
 * (reports only); and budgets for a project, activity, fund or grant, as
 * well as a cost centre. Existing budgets are originals of the organization
 * or a cost centre, as before. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('budgets', function (Blueprint $table) {
            $table->string('version', 16)->default('original');
            $table->foreignUuid('dimension_value_id')->nullable()->constrained('dimension_values');
            $table->uuid('revises_id')->nullable();
        });
        // Self-reference in its own step (PostgreSQL).
        Schema::table('budgets', function (Blueprint $table) {
            $table->foreign('revises_id')->references('id')->on('budgets');
        });
    }

    public function down(): void
    {
        Schema::table('budgets', function (Blueprint $table) {
            $table->dropForeign(['revises_id']);
            $table->dropConstrainedForeignId('dimension_value_id');
            $table->dropColumn(['version', 'revises_id']);
        });
    }
};
