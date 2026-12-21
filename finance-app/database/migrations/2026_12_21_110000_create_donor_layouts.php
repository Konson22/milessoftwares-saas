<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Donor-specific report layouts (RFQ 5.3.09): for a grant, the donor's own budget
 * categories as rows, each mapped to accounts and carrying the approved budget
 * (in the grant's currency). Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('donor_layouts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->uuid('grant_id')->index();
            $table->string('name');
            $table->string('template', 32)->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('donor_layout_rows', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->uuid('donor_layout_id')->index();
            $table->unsignedSmallInteger('position');
            $table->string('category');
            $table->json('account_ids');
            $table->bigInteger('budget_minor')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('donor_layout_rows');
        Schema::dropIfExists('donor_layouts');
    }
};
