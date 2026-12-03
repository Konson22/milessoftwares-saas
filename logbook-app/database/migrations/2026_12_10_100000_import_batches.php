<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0039 phase E1 (RFP brief §26): staged imports. A batch is uploaded,
 * its columns mapped, every row validated by a dry run of the real
 * services (rolled back), previewed, confirmed and executed; each row keeps
 * its outcome. The file's checksum stops the same file being imported
 * twice for the same kind.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_import_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('reference', 24);
            // assets, staff, places or custody.
            $table->string('kind', 12);
            $table->string('status', 12)->default('uploaded');
            $table->string('file_name', 200);
            $table->string('file_path', 300);
            $table->char('sha256', 64);
            $table->json('headers');
            $table->json('mapping')->nullable();
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('valid_rows')->default(0);
            $table->unsignedInteger('error_rows')->default(0);
            $table->unsignedInteger('warning_rows')->default(0);
            $table->unsignedInteger('imported_rows')->default(0);
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestampTz('validated_at')->nullable();
            $table->foreignUuid('executed_by')->nullable()->constrained('users');
            $table->timestampTz('executed_at')->nullable();
            $table->timestampsTz();
            TenantSchema::key($table);
            $table->unique(['organization_id', 'reference']);
            $table->index(['organization_id', 'kind', 'sha256']);
        });

        Schema::create('log_import_rows', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('batch_id');
            $table->unsignedInteger('line');
            $table->json('values');
            // pending, valid, error, imported, failed.
            $table->string('status', 10)->default('pending');
            $table->json('errors')->nullable();
            $table->json('warnings')->nullable();
            $table->string('result_label', 200)->nullable();
            $table->uuid('result_id')->nullable();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'batch_id', 'log_import_batches');
            $table->index(['organization_id', 'batch_id', 'line']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE log_import_batches ADD CONSTRAINT log_import_batches_kind_check CHECK (kind IN ('assets', 'staff', 'places', 'custody'));
                ALTER TABLE log_import_batches ADD CONSTRAINT log_import_batches_status_check CHECK (status IN ('uploaded', 'validated', 'executed', 'cancelled'));
                ALTER TABLE log_import_rows ADD CONSTRAINT log_import_rows_status_check CHECK (status IN ('pending', 'valid', 'error', 'imported', 'failed'));
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('log_import_rows');
        Schema::dropIfExists('log_import_batches');
    }
};
