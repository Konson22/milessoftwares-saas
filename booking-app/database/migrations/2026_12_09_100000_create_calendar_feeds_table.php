<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0043: secret links a calendar app (Google, Outlook, Apple) subscribes
 * to. A feed belongs to one person; it shows their own bookings, or one
 * resource's confirmed bookings and blocks as that person may see them.
 * The token is looked up by its SHA-256 hash and kept encrypted so its
 * owner can copy the link again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_feeds', function (Blueprint $table) {
            $table->id();
            $table->uuid('organization_id')->index();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            // Null: the person's own bookings.
            $table->foreignId('resource_id')->nullable()->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->text('token');
            $table->timestampTz('last_used_at')->nullable();
            $table->timestampsTz();
            $table->index(['organization_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_feeds');
    }
};
