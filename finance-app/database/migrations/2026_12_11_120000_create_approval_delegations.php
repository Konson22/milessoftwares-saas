<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An approver hands payment approval to another member for a period, up to
 * an optional amount (App\Finance\Delegations). Rows are never deleted: a
 * delegation ends on its date or when revoked.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_delegations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreignUuid('delegator_id')->constrained('users');
            $table->foreignUuid('delegate_id')->constrained('users');
            $table->date('starts_on');
            $table->date('ends_on');
            // In the books' currency; null: any amount the delegator may approve.
            $table->bigInteger('max_minor')->nullable();
            $table->string('reason', 255);
            $table->foreignUuid('revoked_by')->nullable()->constrained('users');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'delegate_id', 'ends_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_delegations');
    }
};
