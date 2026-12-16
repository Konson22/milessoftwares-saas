<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Grants, continued (App\Finance\Grants): the donor's payment schedule,
 * money received in another currency, refunds (negative receipts) and
 * closure. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grant_instalments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreignUuid('grant_id')->constrained('grants');
            $table->date('due_on');
            $table->bigInteger('amount_minor');
            $table->string('note', 200)->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'grant_id']);
        });

        Schema::table('grants', function (Blueprint $table) {
            $table->timestamp('closed_at')->nullable();
            $table->foreignUuid('closed_by')->nullable()->constrained('users');
            $table->string('close_note', 500)->nullable();
        });

        Schema::table('grant_receipts', function (Blueprint $table) {
            // Into (or refunded from) an account in another currency: the amount in it, and the rate used.
            $table->string('currency', 3)->nullable();
            $table->bigInteger('currency_amount_minor')->nullable();
            $table->decimal('exchange_rate', 20, 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('grant_receipts', function (Blueprint $table) {
            $table->dropColumn(['currency', 'currency_amount_minor', 'exchange_rate']);
        });
        Schema::table('grants', function (Blueprint $table) {
            $table->dropConstrainedForeignId('closed_by');
            $table->dropColumn(['closed_at', 'close_note']);
        });
        Schema::dropIfExists('grant_instalments');
    }
};
