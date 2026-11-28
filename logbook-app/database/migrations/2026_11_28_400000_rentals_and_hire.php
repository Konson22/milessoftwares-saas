<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0035 rentals and hire, operational only: no amount, charge, deposit,
 * payment or balance column exists on any of these tables, by design.
 *
 * - Parties: customers (we hire out to) and providers (we hire in from).
 * - Agreements: inbound or outbound, for a period, with terms and who
 *   maintains the asset; draft → reserved → active → returned → closed.
 * - Items: the assets on an agreement, with the handover and return
 *   readings and condition (recorded from R2 on).
 * - Extensions: append-only, each moving the agreed return.
 * - Links: documents (work files) belong to an agreement; issues and
 *   maintenance records can point at the agreement they happened under.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_rental_parties', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            // customer, provider, both.
            $table->string('kind', 12);
            $table->string('name', 160);
            $table->string('contact_person', 160)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('email', 160)->nullable();
            $table->string('address', 300)->nullable();
            $table->string('reference', 80)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestamps();
            TenantSchema::key($table);
            $table->index(['organization_id', 'active', 'name']);
        });

        Schema::create('log_rental_agreements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->string('reference', 32);
            // inbound: we hire it in; outbound: we hire it out.
            $table->string('direction', 10);
            $table->uuid('party_id');
            $table->string('status', 12)->default('draft');
            $table->timestampTz('starts_at');
            // The agreed return; extensions move it.
            $table->timestampTz('ends_at');
            $table->text('terms')->nullable();
            // Who maintains the asset during the hire: owner, hirer, shared.
            $table->string('maintenance_by', 8)->default('owner');
            $table->text('maintenance_note')->nullable();
            $table->uuid('pickup_location_id')->nullable();
            $table->uuid('return_location_id')->nullable();
            $table->uuid('department_id')->nullable();
            $table->foreignUuid('responsible_id')->nullable()->constrained('users');
            $table->foreignUuid('created_by')->constrained('users');
            $table->foreignUuid('reserved_by')->nullable()->constrained('users');
            $table->timestampTz('reserved_at')->nullable();
            $table->foreignUuid('closed_by')->nullable()->constrained('users');
            $table->timestampTz('closed_at')->nullable();
            $table->text('closing_note')->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users');
            $table->timestampTz('cancelled_at')->nullable();
            $table->text('cancelled_reason')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'party_id', 'log_rental_parties');
            TenantSchema::foreign($table, 'pickup_location_id', 'log_locations');
            TenantSchema::foreign($table, 'return_location_id', 'log_locations');
            $table->unique(['organization_id', 'reference']);
            $table->index(['organization_id', 'status', 'ends_at']);
            $table->index(['organization_id', 'party_id']);
        });

        Schema::create('log_rental_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('agreement_id');
            $table->uuid('log_resource_id');
            $table->string('reading_measure', 12)->nullable();
            $table->timestampTz('handed_over_at')->nullable();
            $table->foreignUuid('handed_over_by')->nullable()->constrained('users');
            $table->decimal('opening_reading', 14, 2)->nullable();
            $table->string('handover_condition', 16)->nullable();
            $table->text('handover_note')->nullable();
            $table->uuid('handover_entry_id')->nullable();
            $table->timestampTz('returned_at')->nullable();
            $table->foreignUuid('returned_by')->nullable()->constrained('users');
            $table->decimal('closing_reading', 14, 2)->nullable();
            $table->string('return_condition', 16)->nullable();
            $table->text('return_note')->nullable();
            $table->uuid('return_entry_id')->nullable();
            $table->timestampTz('verified_at')->nullable();
            $table->foreignUuid('verified_by')->nullable()->constrained('users');
            $table->text('verification_note')->nullable();
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'agreement_id', 'log_rental_agreements');
            TenantSchema::foreign($table, 'log_resource_id', 'log_resources');
            $table->unique(['organization_id', 'agreement_id', 'log_resource_id']);
            $table->index(['organization_id', 'log_resource_id']);
        });

        Schema::create('log_rental_extensions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('agreement_id');
            $table->timestampTz('previous_ends_at');
            $table->timestampTz('new_ends_at');
            $table->text('reason');
            $table->foreignUuid('extended_by')->constrained('users');
            $table->timestampTz('created_at')->nullable();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'agreement_id', 'log_rental_agreements');
            $table->index(['organization_id', 'agreement_id']);
        });

        foreach (['log_work_files', 'log_exceptions', 'log_maintenance'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->uuid('rental_agreement_id')->nullable();
                $table->index(['organization_id', 'rental_agreement_id']);
            });
            Schema::table($name, fn (Blueprint $table) => TenantSchema::foreign($table, 'rental_agreement_id', 'log_rental_agreements'));
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE log_rental_parties ADD CONSTRAINT log_rental_parties_kind_check CHECK (kind IN ('customer', 'provider', 'both'));
                ALTER TABLE log_rental_agreements ADD CONSTRAINT log_rental_agreements_direction_check CHECK (direction IN ('inbound', 'outbound'));
                ALTER TABLE log_rental_agreements ADD CONSTRAINT log_rental_agreements_status_check
                    CHECK (status IN ('draft', 'reserved', 'active', 'returned', 'closed', 'cancelled'));
                ALTER TABLE log_rental_agreements ADD CONSTRAINT log_rental_agreements_maintenance_check CHECK (maintenance_by IN ('owner', 'hirer', 'shared'));
                ALTER TABLE log_rental_agreements ADD CONSTRAINT log_rental_agreements_period_check CHECK (ends_at > starts_at);
                ALTER TABLE log_rental_extensions ADD CONSTRAINT log_rental_extensions_period_check CHECK (new_ends_at <> previous_ends_at);
                ALTER TABLE log_work_files DROP CONSTRAINT log_work_files_owner_check;
                ALTER TABLE log_work_files ADD CONSTRAINT log_work_files_owner_check
                    CHECK (num_nonnulls(task_id, exception_id, resource_id, maintenance_id, rental_agreement_id) = 1);
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            // Rental documents have no other owner: they go with the rentals.
            DB::unprepared(<<<'SQL'
                DELETE FROM log_work_files WHERE rental_agreement_id IS NOT NULL;
                ALTER TABLE log_work_files DROP CONSTRAINT log_work_files_owner_check;
                ALTER TABLE log_work_files ADD CONSTRAINT log_work_files_owner_check
                    CHECK (num_nonnulls(task_id, exception_id, resource_id, maintenance_id) = 1);
                SQL);
        }
        foreach (['log_maintenance', 'log_exceptions', 'log_work_files'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropForeign($table->getTable().'_rental_agreement_id_tenant_fk');
                $table->dropIndex(['organization_id', 'rental_agreement_id']);
                $table->dropColumn('rental_agreement_id');
            });
        }
        Schema::dropIfExists('log_rental_extensions');
        Schema::dropIfExists('log_rental_items');
        Schema::dropIfExists('log_rental_agreements');
        Schema::dropIfExists('log_rental_parties');
    }
};
