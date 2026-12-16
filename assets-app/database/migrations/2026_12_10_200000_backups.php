<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0039 phase E2 (RFP brief §30): an organization's backups. Each is
 * one encrypted archive of its records, documents and the users they name,
 * with a manifest of checksums; a verification restores it into an
 * isolated database and records what matched and how long it took.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_backups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('reference', 24);
            // scheduled or manual.
            $table->string('trigger', 10);
            // running, succeeded, failed, pruned.
            $table->string('status', 10)->default('running');
            $table->string('disk', 40);
            $table->string('path', 300)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->char('sha256', 64)->nullable();
            $table->json('counts')->nullable();
            $table->unsignedInteger('files')->default(0);
            $table->text('error')->nullable();
            $table->timestampTz('started_at');
            $table->timestampTz('finished_at')->nullable();
            // passed or failed, with what was compared.
            $table->string('verification', 10)->nullable();
            $table->json('verification_details')->nullable();
            $table->timestampTz('verified_at')->nullable();
            $table->unsignedInteger('restore_seconds')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users');
            $table->timestampsTz();
            TenantSchema::key($table);
            $table->unique(['organization_id', 'reference']);
            $table->index(['organization_id', 'status', 'started_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE log_backups ADD CONSTRAINT log_backups_status_check CHECK (status IN ('running', 'succeeded', 'failed', 'pruned'));
                ALTER TABLE log_backups ADD CONSTRAINT log_backups_verification_check CHECK (verification IS NULL OR verification IN ('passed', 'failed'));
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('log_backups');
    }
};
