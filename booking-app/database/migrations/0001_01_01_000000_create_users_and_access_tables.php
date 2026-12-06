<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Local mirror of platform users. The id is the platform subject;
        // name and email are refreshed at every sign-in (and from the
        // workspace's member list). No passwords: people sign in on the
        // platform, and the platform decides their roles.
        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->nullable();
            $table->rememberToken();
            $table->timestampsTz();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignUuid('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });

        // Each workspace's own departments and units (bookings and reports
        // are grouped by them).
        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->uuid('organization_id')->index();
            $table->string('name');
            $table->string('code', 20);
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
            $table->unique(['organization_id', 'code']);
        });

        // What Booking keeps about a person in one workspace: their
        // department (the default on their bookings), phone and job title.
        Schema::create('members', function (Blueprint $table) {
            $table->id();
            $table->uuid('organization_id');
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
            $table->string('phone', 40)->nullable();
            $table->string('job_title')->nullable();
            $table->timestampsTz();
            $table->unique(['organization_id', 'user_id']);
        });

        // Each workspace's settings, as key/value rows (defaults in
        // App\Support\Settings).
        Schema::create('settings', function (Blueprint $table) {
            $table->uuid('organization_id');
            $table->string('key', 80);
            $table->jsonb('value')->nullable();
            $table->timestampsTz();
            $table->primary(['organization_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settings');
        Schema::dropIfExists('members');
        Schema::dropIfExists('departments');
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('users');
    }
};
