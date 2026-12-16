<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * More dimensions on journal lines (activity, fund, grant), switched on per
 * organization, with values grouped under a parent and valid between two
 * dates. Additive only: existing lines keep their cost centre and project and
 * have none of the new ones (nothing is guessed for history).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dimension_values', function (Blueprint $table) {
            // A value of the same kind it rolls up into in reports.
            $table->foreignUuid('parent_id')->nullable()->constrained('dimension_values');
            // Entries made by hand must be dated within these (null: open-ended).
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
        });

        Schema::table('journal_lines', function (Blueprint $table) {
            $table->foreignUuid('activity_id')->nullable()->constrained('dimension_values');
            $table->foreignUuid('fund_id')->nullable()->constrained('dimension_values');
            $table->foreignUuid('grant_id')->nullable()->constrained('dimension_values');
            $table->index(['organization_id', 'grant_id']);
            $table->index(['organization_id', 'fund_id']);
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->boolean('requires_activity')->default(false);
            $table->boolean('requires_fund')->default(false);
            $table->boolean('requires_grant')->default(false);
        });

        Schema::table('workspaces', function (Blueprint $table) {
            // The optional dimensions switched on (activity, fund, grant); null: none.
            $table->json('dimensions')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->dropColumn('dimensions');
        });
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn(['requires_activity', 'requires_fund', 'requires_grant']);
        });
        Schema::table('journal_lines', function (Blueprint $table) {
            $table->dropIndex(['organization_id', 'grant_id']);
            $table->dropIndex(['organization_id', 'fund_id']);
            $table->dropConstrainedForeignId('grant_id');
            $table->dropConstrainedForeignId('fund_id');
            $table->dropConstrainedForeignId('activity_id');
        });
        Schema::table('dimension_values', function (Blueprint $table) {
            $table->dropColumn(['starts_on', 'ends_on']);
            $table->dropConstrainedForeignId('parent_id');
        });
    }
};
