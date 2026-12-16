<?php

use App\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0044 Phase 4: suppliers submit online.
 *
 * - quotations.sealed_payload: a sealed event's prices, encrypted with the
 *   procurement sealing key until the bids are opened (the price columns
 *   hold 0 meanwhile). revision counts the offer's versions; submitted_via
 *   says whether staff recorded it or the supplier sent it.
 * - quotation_revisions: every replaced version, kept (sealed ones stay
 *   encrypted).
 * - sourcing_events.round: 1, then 2… for each round of revised offers;
 *   visibility: invited (only invited suppliers) or open (published to every
 *   supplier that may compete); questions_due_at: the last moment for
 *   questions.
 * - sourcing_invitations.revision_round: the round a supplier was asked to
 *   revise its offer in.
 * - sourcing_clarifications / sourcing_addenda: questions and answers, and
 *   formal changes to the solicitation, all in writing on the platform.
 * - purchase_orders.acknowledged_*: the supplier's acknowledgement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotations', function (Blueprint $table) {
            $table->text('sealed_payload')->nullable();
            $table->unsignedSmallInteger('revision')->default(1);
            $table->string('submitted_via', 8)->default('staff');
        });

        Schema::create('quotation_revisions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('quotation_id');
            $table->unsignedSmallInteger('revision');
            $table->unsignedSmallInteger('round')->default(1);
            // JSON of the version, or its encryption when the event was sealed.
            $table->text('payload');
            $table->boolean('sealed')->default(false);
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestampTz('created_at');
            TenantSchema::foreign($table, 'quotation_id', 'quotations');
            $table->unique(['quotation_id', 'revision']);
        });

        Schema::table('sourcing_events', function (Blueprint $table) {
            $table->unsignedSmallInteger('round')->default(1);
            $table->string('visibility', 8)->default('invited');
            $table->timestampTz('questions_due_at')->nullable();
        });

        Schema::table('sourcing_invitations', function (Blueprint $table) {
            $table->unsignedSmallInteger('revision_round')->nullable();
        });

        Schema::create('sourcing_clarifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('sourcing_event_id');
            // The supplier who asked; null when the organization clarifies of its own accord.
            $table->uuid('supplier_id')->nullable();
            $table->foreignUuid('asked_by')->constrained('users');
            $table->text('question');
            $table->text('answer')->nullable();
            $table->foreignUuid('answered_by')->nullable()->constrained('users');
            $table->timestampTz('answered_at')->nullable();
            // Shared with every invited supplier (without who asked), or only with the one who asked.
            $table->boolean('shared')->default(true);
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'sourcing_event_id', 'sourcing_events');
            TenantSchema::foreign($table, 'supplier_id', 'suppliers');
            $table->index(['organization_id', 'sourcing_event_id']);
        });

        Schema::create('sourcing_addenda', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('sourcing_event_id');
            $table->unsignedSmallInteger('number');
            $table->string('title');
            $table->text('body');
            $table->timestampTz('previous_due_at')->nullable();
            $table->timestampTz('new_due_at')->nullable();
            $table->foreignUuid('published_by')->constrained('users');
            $table->timestamps();
            TenantSchema::key($table);
            TenantSchema::foreign($table, 'sourcing_event_id', 'sourcing_events');
            $table->unique(['sourcing_event_id', 'number']);
        });

        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->timestampTz('acknowledged_at')->nullable();
            $table->foreignUuid('acknowledged_by')->nullable()->constrained('users');
            $table->text('acknowledgement_note')->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE sourcing_events ADD CONSTRAINT sourcing_events_visibility_check CHECK (visibility IN ('invited', 'open'));
                ALTER TABLE quotations ADD CONSTRAINT quotations_submitted_via_check CHECK (submitted_via IN ('staff', 'portal'));
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('ALTER TABLE sourcing_events DROP CONSTRAINT IF EXISTS sourcing_events_visibility_check; ALTER TABLE quotations DROP CONSTRAINT IF EXISTS quotations_submitted_via_check;');
        }
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('acknowledged_by');
            $table->dropColumn(['acknowledged_at', 'acknowledgement_note']);
        });
        Schema::dropIfExists('sourcing_addenda');
        Schema::dropIfExists('sourcing_clarifications');
        Schema::table('sourcing_invitations', fn (Blueprint $table) => $table->dropColumn('revision_round'));
        Schema::table('sourcing_events', fn (Blueprint $table) => $table->dropColumn(['round', 'visibility', 'questions_due_at']));
        Schema::dropIfExists('quotation_revisions');
        Schema::table('quotations', fn (Blueprint $table) => $table->dropColumn(['sealed_payload', 'revision', 'submitted_via']));
    }
};
