<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Donors and grants in Finance (App\Finance\Grants). A grant is also a grant
 * dimension value, so its spending is the lines tagged with it. Receipts and
 * income recognition are posted journals; these tables record what was done
 * for each grant. Starts empty: nothing is brought in from Projects or
 * attached to past entries. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('donors', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('name', 160);
            $table->string('email')->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'name']);
        });

        Schema::create('grants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreignUuid('dimension_value_id')->unique()->constrained('dimension_values');
            $table->foreignUuid('donor_id')->constrained('donors');
            // Agreed total, in the books' currency.
            $table->bigInteger('agreement_minor');
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            // on_spending: received into deferred income, earned as eligible spending happens; on_receipt: income when received.
            $table->string('recognition', 16);
            $table->foreignUuid('created_by')->nullable()->constrained('users');
            $table->timestamps();
        });

        Schema::create('grant_receipts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreignUuid('grant_id')->constrained('grants');
            $table->date('received_on');
            $table->bigInteger('amount_minor');
            $table->string('reference', 64)->nullable();
            $table->foreignUuid('journal_id')->constrained('journals');
            $table->foreignUuid('created_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->index(['organization_id', 'grant_id']);
        });

        Schema::create('grant_recognitions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreignUuid('grant_id')->constrained('grants');
            $table->date('as_of');
            // Income recognised by this run (negative when spending fell back).
            $table->bigInteger('amount_minor');
            $table->foreignUuid('journal_id')->constrained('journals');
            $table->foreignUuid('created_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->index(['organization_id', 'grant_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grant_recognitions');
        Schema::dropIfExists('grant_receipts');
        Schema::dropIfExists('grants');
        Schema::dropIfExists('donors');
    }
};
