<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Purchase orders issued in Procurement, kept in Finance as commitments
 * (App\Finance\PostEvent: finance.purchase_order.committed / released).
 * What is still to be billed counts against budgets until the bills come;
 * a bill from Procurement names its order.
 *
 * Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_order_commitments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('source_app', 32);
            $table->string('source_order_id', 64);
            $table->string('number', 64);
            $table->unsignedInteger('revision')->default(1);
            $table->string('supplier_name', 255)->nullable();
            $table->foreignUuid('account_id')->nullable()->constrained();
            $table->date('issued_on');
            $table->bigInteger('total_minor')->default(0);
            $table->bigInteger('billed_minor')->default(0);
            $table->string('status', 16);
            $table->string('released_reason', 32)->nullable();
            $table->date('released_on')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'source_app', 'source_order_id']);
            $table->index(['organization_id', 'status']);
        });

        Schema::table('bills', function (Blueprint $table) {
            $table->foreignUuid('purchase_order_commitment_id')->nullable()->constrained();
        });
    }

    public function down(): void
    {
        Schema::table('bills', function (Blueprint $table) {
            $table->dropConstrainedForeignId('purchase_order_commitment_id');
        });
        Schema::dropIfExists('purchase_order_commitments');
    }
};
