<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0041 Phase 2: notifications.
 *
 * - procurement_notifications: what a member is told (in the app, and by
 *   email for the important ones): a title, a short text and a link, never
 *   prices or bid contents. One per recipient and dedupe key.
 * - procurement_notification_settings: a member's email choice per category.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('procurement_notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreignUuid('user_id')->constrained('users');
            // approvals, sourcing, suppliers.
            $table->string('category', 12);
            $table->string('event', 48);
            $table->string('title', 160);
            $table->string('body', 300)->nullable();
            // Path inside Procurement: requisitions/…, sourcing/…
            $table->string('link', 255);
            $table->string('dedupe_key', 160);
            $table->timestampTz('read_at')->nullable();
            $table->timestampTz('emailed_at')->nullable();
            $table->timestampTz('created_at');
            TenantSchema::key($table);
            $table->unique(['organization_id', 'user_id', 'dedupe_key']);
            $table->index(['organization_id', 'user_id', 'read_at', 'created_at']);
        });

        Schema::create('procurement_notification_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreignUuid('user_id')->constrained('users');
            $table->json('email')->nullable();
            $table->timestampsTz();
            TenantSchema::key($table);
            $table->unique(['organization_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('procurement_notification_settings');
        Schema::dropIfExists('procurement_notifications');
    }
};
