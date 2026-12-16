<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Where an asset is, who holds it, and what its depreciation is charged to.
        Schema::table('fixed_assets', function (Blueprint $table) {
            $table->string('tag', 64)->nullable();
            $table->string('location')->nullable();
            $table->string('custodian')->nullable();
            $table->foreignUuid('cost_centre_id')->nullable()->constrained('dimension_values');
            $table->foreignUuid('project_id')->nullable()->constrained('dimension_values');
            $table->foreignUuid('grant_id')->nullable()->constrained('dimension_values');
        });

        // Impairments, revaluations and transfers, oldest first.
        Schema::create('asset_adjustments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreignUuid('fixed_asset_id')->constrained('fixed_assets');
            // impairment, revaluation or transfer.
            $table->string('kind', 16);
            $table->date('adjusted_on');
            // Valuations: the change in the asset's value, how much of it went
            // through the revaluation surplus, and through profit or loss (a
            // loss is positive). change = surplus - profit or loss.
            $table->bigInteger('change_minor')->default(0);
            $table->bigInteger('surplus_minor')->default(0);
            $table->bigInteger('loss_minor')->default(0);
            // Depreciation to date and the value right after: the new basis
            // for the months that follow.
            $table->bigInteger('depreciation_before_minor')->nullable();
            $table->bigInteger('value_after_minor')->nullable();
            // Transfers: the assignment before and after.
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->text('reason');
            $table->foreignUuid('journal_id')->nullable()->constrained('journals');
            $table->foreignUuid('created_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->index(['organization_id', 'fixed_asset_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_adjustments');
        Schema::table('fixed_assets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cost_centre_id');
            $table->dropConstrainedForeignId('project_id');
            $table->dropConstrainedForeignId('grant_id');
            $table->dropColumn(['tag', 'location', 'custodian']);
        });
    }
};
