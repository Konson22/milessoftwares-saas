<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0044 Phase 3: the supplier portal and supplier qualification.
 *
 * - supplier_contacts: people who act for a supplier in the portal. A
 *   contact is invited by email (token, stored hashed) or made by a
 *   self-registration; once accepted it is tied to the person's Central
 *   account (user_id = the Central subject). Never deleted: revoked.
 * - suppliers.qualification…: whether the organization has qualified the
 *   supplier, until when, by whom; how it registered; its declarations.
 *   Existing suppliers start "unqualified": qualification only binds when
 *   the organization turns require_qualification on.
 * - workspaces: the portal switches (all off by default: nothing changes
 *   for an organization until it opens its portal).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_contacts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('supplier_id');
            $table->foreignUuid('user_id')->nullable()->constrained('users');
            $table->string('email');
            $table->string('name')->nullable();
            // admin (manages the company's contacts and documents) or bidder.
            $table->string('role', 16);
            // invited, active or revoked.
            $table->string('status', 16);
            $table->char('token_hash', 64)->nullable()->unique();
            $table->timestampTz('token_expires_at')->nullable();
            $table->foreignUuid('invited_by')->nullable()->constrained('users');
            $table->timestampTz('accepted_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'supplier_id', 'suppliers');
            $table->unique(['organization_id', 'supplier_id', 'email']);
            $table->index(['organization_id', 'user_id']);
        });

        Schema::table('suppliers', function (Blueprint $table) {
            // unqualified, pending, qualified, rejected or expired.
            $table->string('qualification', 16)->default('unqualified');
            $table->date('qualified_until')->nullable();
            $table->foreignUuid('qualification_decided_by')->nullable()->constrained('users');
            $table->timestampTz('qualification_decided_at')->nullable();
            $table->text('qualification_note')->nullable();
            // staff (the register) or portal (a self-registration).
            $table->string('registered_via', 8)->default('staff');
            // What the supplier declared in the portal, with when and by whom.
            $table->json('declarations')->nullable();
        });

        Schema::table('workspaces', function (Blueprint $table) {
            $table->boolean('supplier_portal')->default(false);
            $table->boolean('supplier_self_registration')->default(false);
            $table->boolean('require_qualification')->default(false);
            $table->unsignedSmallInteger('qualification_months')->default(12);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE supplier_contacts ADD CONSTRAINT supplier_contacts_role_check CHECK (role IN ('admin', 'bidder'));
                ALTER TABLE supplier_contacts ADD CONSTRAINT supplier_contacts_status_check CHECK (status IN ('invited', 'active', 'revoked'));
                ALTER TABLE suppliers ADD CONSTRAINT suppliers_qualification_check CHECK (qualification IN ('unqualified', 'pending', 'qualified', 'rejected', 'expired'));
                ALTER TABLE workspaces ADD CONSTRAINT workspaces_qualification_months_check CHECK (qualification_months BETWEEN 1 AND 60);
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('ALTER TABLE suppliers DROP CONSTRAINT IF EXISTS suppliers_qualification_check; ALTER TABLE workspaces DROP CONSTRAINT IF EXISTS workspaces_qualification_months_check;');
        }
        Schema::table('workspaces', function (Blueprint $table) {
            $table->dropColumn(['supplier_portal', 'supplier_self_registration', 'require_qualification', 'qualification_months']);
        });
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('qualification_decided_by');
            $table->dropColumn(['qualification', 'qualified_until', 'qualification_decided_at', 'qualification_note', 'registered_via', 'declarations']);
        });
        Schema::dropIfExists('supplier_contacts');
    }
};
