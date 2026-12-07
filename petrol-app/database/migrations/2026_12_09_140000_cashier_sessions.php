<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-person cashier sessions inside a station shift (audit 2026-12-07, G6,
 * G15). The shift stays the fuel and meter period; a session is one
 * cashier's time holding the drawer, opened and closed by a count.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cashier_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->uuid('branch_id');
            $table->foreignUuid('shift_id')->constrained('shifts')->cascadeOnDelete();
            $table->uuid('cashier_user_id');
            $table->json('opening')->nullable();
            $table->json('expected')->nullable();
            $table->json('counted')->nullable();
            $table->string('status', 20)->default('open');
            $table->string('closed_how', 20)->nullable();
            $table->uuid('closed_by')->nullable();
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index(['shift_id', 'status']);
            $table->index(['branch_id', 'cashier_user_id', 'opened_at']);
        });

        Schema::table('cash_movements', function (Blueprint $table) {
            $table->uuid('cashier_session_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('cash_movements', function (Blueprint $table) {
            $table->dropIndex(['cashier_session_id']);
            $table->dropColumn('cashier_session_id');
        });
        Schema::dropIfExists('cashier_sessions');
    }
};
