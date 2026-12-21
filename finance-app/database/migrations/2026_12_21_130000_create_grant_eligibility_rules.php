<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Donor eligibility rules per grant (RFQ 5.3.12): accounts the donor does not fund,
 * a ceiling on a single line, a document needed above an amount. Reviewed against
 * the spending charged to the grant. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grant_eligibility_rules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->uuid('grant_id')->index();
            $table->string('kind', 24);
            $table->uuid('account_id')->nullable();
            $table->bigInteger('amount_minor')->nullable();
            $table->string('note')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grant_eligibility_rules');
    }
};
