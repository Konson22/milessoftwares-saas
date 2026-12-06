<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('equipment', function (Blueprint $table) {
            $table->id();
            $table->uuid('organization_id')->index();
            $table->string('name');
            $table->string('code', 40);
            $table->text('description')->nullable();
            // Whether a booking asks for a number of them (microphones) or
            // just whether it is wanted (projector).
            $table->boolean('countable')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
            $table->unique(['organization_id', 'code']);
        });

        Schema::create('halls', function (Blueprint $table) {
            $table->id();
            $table->uuid('organization_id')->index();
            $table->string('name');
            $table->string('code', 20);
            $table->text('description')->nullable();
            $table->string('location')->nullable();
            $table->unsignedInteger('capacity');
            $table->string('contact_name')->nullable();
            $table->string('contact_phone', 40)->nullable();
            $table->string('contact_email')->nullable();
            // Administrative status only; occupancy is derived from bookings.
            $table->string('status', 20)->default('active')->index();
            // manual | automatic | authorized
            $table->string('approval_policy', 20)->default('manual');
            // For "authorized": a booking longer than this still waits for
            // a manager (null: no limit).
            $table->unsignedInteger('auto_approve_max_minutes')->nullable();
            $table->timestampsTz();
            $table->unique(['organization_id', 'code']);
        });

        Schema::create('hall_managers', function (Blueprint $table) {
            $table->foreignId('hall_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['hall_id', 'user_id']);
        });

        // People whose requests a hall approves automatically when
        // its policy is "authorized" (besides the bookings.auto_approve
        // permission).
        Schema::create('hall_auto_approvers', function (Blueprint $table) {
            $table->foreignId('hall_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['hall_id', 'user_id']);
        });

        Schema::create('hall_equipment', function (Blueprint $table) {
            $table->foreignId('hall_id')->constrained()->cascadeOnDelete();
            $table->foreignId('equipment_id')->constrained('equipment')->restrictOnDelete();
            $table->unsignedInteger('quantity')->default(1);
            $table->primary(['hall_id', 'equipment_id']);
        });

        // Opening hours in the organization's time zone; a missing weekday
        // means the hall is closed that day. weekday: ISO 1 (Mon) .. 7 (Sun).
        Schema::create('hall_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hall_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('weekday');
            $table->time('opens_at');
            $table->time('closes_at');
            $table->unique(['hall_id', 'weekday']);
        });

        Schema::create('hall_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hall_id')->constrained()->cascadeOnDelete();
            $table->string('path');
            $table->string('caption')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestampsTz();
        });

        // Maintenance, cleaning, internal use, closures. Never deleted:
        // lifted blocks keep cancelled_at.
        Schema::create('hall_blocks', function (Blueprint $table) {
            $table->id();
            $table->uuid('organization_id')->index();
            $table->foreignId('hall_id')->constrained()->restrictOnDelete();
            $table->string('reason', 30);
            $table->string('title');
            $table->text('notes')->nullable();
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->index(['hall_id', 'starts_at', 'ends_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hall_blocks');
        Schema::dropIfExists('hall_photos');
        Schema::dropIfExists('hall_schedules');
        Schema::dropIfExists('hall_equipment');
        Schema::dropIfExists('hall_auto_approvers');
        Schema::dropIfExists('hall_managers');
        Schema::dropIfExists('halls');
        Schema::dropIfExists('equipment');
    }
};
