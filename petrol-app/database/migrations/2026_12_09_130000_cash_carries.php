<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cash carried from one shift's drawer to the next (audit 2026-12-07, G5).
 * The counted drawer at closing is owed to the next opening; the float the
 * next opener counts in is checked against it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_carries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->uuid('branch_id');
            $table->foreignUuid('from_shift_id')->constrained('shifts')->cascadeOnDelete();
            $table->foreignUuid('to_shift_id')->nullable()->constrained('shifts')->nullOnDelete();
            $table->string('currency', 3);
            $table->bigInteger('carried_minor');
            $table->bigInteger('received_minor')->nullable();
            $table->string('status', 20)->default('pending');
            $table->uuid('received_by')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamps();
            $table->unique(['from_shift_id', 'currency']);
            $table->index(['branch_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_carries');
    }
};
