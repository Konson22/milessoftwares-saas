<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0042: everything that can be booked is a resource (a space, an asset,
 * later a provider), grouped by workspace-defined resource types.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Categories each workspace defines ("Meeting room", "Vehicle",
        // "Camera kit"), with the defaults their resources start from.
        Schema::create('resource_types', function (Blueprint $table) {
            $table->id();
            $table->uuid('organization_id')->index();
            $table->string('name', 80);
            $table->string('code', 30);
            // space | asset | provider
            $table->string('kind', 20);
            $table->text('description')->nullable();
            // exclusive | pooled: the default for new resources of the type.
            $table->string('capacity_mode', 20)->default('exclusive');
            // within_hours | pickup_return | always
            $table->string('hours_mode', 20)->default('within_hours');
            // Booking rule defaults (durations, notice, advance, buffer);
            // a missing key falls back to the workspace settings.
            $table->jsonb('rules')->nullable();
            // Extra details its resources record: [{key, label, type}].
            $table->jsonb('fields')->nullable();
            $table->string('approval_policy', 20)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestampsTz();
            $table->unique(['organization_id', 'code']);
        });

        Schema::create('resources', function (Blueprint $table) {
            $table->id();
            $table->uuid('organization_id')->index();
            $table->foreignId('resource_type_id')->constrained()->restrictOnDelete();
            $table->string('name', 120);
            $table->string('code', 30);
            $table->text('description')->nullable();
            $table->string('location', 200)->nullable();
            // exclusive: one booking at a time. pooled: `quantity` identical
            // units, booked until they run out. Fixed once created.
            $table->string('capacity_mode', 20);
            $table->unsignedInteger('quantity')->default(1);
            // People it seats (spaces); null when it does not apply.
            $table->unsignedInteger('seats')->nullable();
            $table->string('hours_mode', 20);
            // Values of the type's fields (plate number, model, floor…).
            $table->jsonb('details')->nullable();
            // Overrides of the type's rules (same keys).
            $table->jsonb('rules')->nullable();
            $table->string('contact_name', 120)->nullable();
            $table->string('contact_phone', 40)->nullable();
            $table->string('contact_email', 200)->nullable();
            // Administrative status only; whether it is free is derived.
            $table->string('status', 20)->default('active')->index();
            // manual | automatic | authorized
            $table->string('approval_policy', 20)->default('manual');
            $table->unsignedInteger('auto_approve_max_minutes')->nullable();
            $table->timestampsTz();
            $table->unique(['organization_id', 'code']);
            $table->index(['resource_type_id', 'status']);
        });

        Schema::create('resource_managers', function (Blueprint $table) {
            $table->foreignId('resource_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['resource_id', 'user_id']);
        });

        // People whose requests are approved at once when the policy is
        // "authorized" (besides the bookings.auto_approve permission).
        Schema::create('resource_auto_approvers', function (Blueprint $table) {
            $table->foreignId('resource_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['resource_id', 'user_id']);
        });

        // Opening hours in the workspace time zone; a missing weekday means
        // closed that day (ignored when hours_mode is "always").
        Schema::create('resource_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('resource_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('weekday');
            $table->time('opens_at');
            $table->time('closes_at');
            $table->unique(['resource_id', 'weekday']);
        });

        Schema::create('resource_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('resource_id')->constrained()->cascadeOnDelete();
            $table->string('path');
            $table->string('caption')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestampsTz();
        });

        // Maintenance, cleaning, internal use, closures, repairs. Never
        // deleted: lifted blocks keep cancelled_at. On a pooled resource a
        // block takes `quantity` units out (null: all of them).
        Schema::create('resource_blocks', function (Blueprint $table) {
            $table->id();
            $table->uuid('organization_id')->index();
            $table->foreignId('resource_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity')->nullable();
            $table->string('reason', 30);
            $table->string('title');
            $table->text('notes')->nullable();
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->index(['resource_id', 'starts_at', 'ends_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('resource_blocks');
        Schema::dropIfExists('resource_photos');
        Schema::dropIfExists('resource_schedules');
        Schema::dropIfExists('resource_auto_approvers');
        Schema::dropIfExists('resource_managers');
        Schema::dropIfExists('resources');
        Schema::dropIfExists('resource_types');
    }
};
