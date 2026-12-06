<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0041 D8 (Phase 2): supplier compliance documents.
 *
 * - supplier_document_types: what each organization asks suppliers for
 *   (registration certificate, tax clearance, licence…), required or not,
 *   with or without an expiry date, optionally only for one category.
 * - supplier_documents: one version of one supplier's document of a type:
 *   the file (procurement_documents), reference, issue and expiry dates,
 *   verification. A new upload supersedes the previous version, which stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_document_types', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('name', 120);
            $table->string('name_key', 120);
            $table->text('description')->nullable();
            $table->boolean('required')->default(false);
            $table->boolean('expires')->default(false);
            $table->uuid('category_id')->nullable();
            $table->boolean('active')->default(true);
            $table->unsignedInteger('sort')->default(0);
            $table->timestampsTz();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'category_id', 'procurement_categories');
            $table->unique(['organization_id', 'name_key']);
        });

        Schema::create('supplier_documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('supplier_id');
            $table->uuid('type_id');
            $table->uuid('document_id');
            $table->string('reference', 120)->nullable();
            $table->date('issued_on')->nullable();
            $table->date('expires_on')->nullable();
            // pending, verified, rejected, superseded.
            $table->string('status', 12)->default('pending');
            $table->text('note')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->foreignUuid('uploaded_by')->constrained('users');
            $table->foreignUuid('verified_by')->nullable()->constrained('users');
            $table->timestampTz('verified_at')->nullable();
            $table->text('verification_note')->nullable();
            $table->timestampsTz();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'supplier_id', 'suppliers');
            TenantSchema::foreign($table, 'type_id', 'supplier_document_types');
            $table->index(['organization_id', 'supplier_id', 'type_id', 'status']);
            $table->index(['organization_id', 'expires_on']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE supplier_documents ADD CONSTRAINT supplier_documents_status_check CHECK (status IN ('pending', 'verified', 'rejected', 'superseded'));
                ALTER TABLE supplier_documents ADD CONSTRAINT supplier_documents_dates_check CHECK (expires_on IS NULL OR issued_on IS NULL OR expires_on >= issued_on);
                CREATE UNIQUE INDEX supplier_documents_one_current ON supplier_documents (organization_id, supplier_id, type_id) WHERE status <> 'superseded';
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_documents');
        Schema::dropIfExists('supplier_document_types');
    }
};
