<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Approval levels (App\Finance\ApprovalLevels): how many different people
 * approve a journal or a payment, from an amount up, and the history of every
 * approval decision. A document keeps the number it needed when it was
 * submitted. Additive only: documents already waiting need one approval, as
 * before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_levels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            // journal or payment.
            $table->string('subject', 16);
            // In the books' currency: from this amount up.
            $table->bigInteger('min_amount_minor');
            $table->unsignedSmallInteger('approvals_required');
            $table->timestamps();
            $table->unique(['organization_id', 'subject', 'min_amount_minor']);
        });

        // Never updated or deleted by the application: the record of who decided what.
        Schema::create('approval_steps', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            // journal_draft or payment_request.
            $table->string('subject_type', 32);
            $table->uuid('subject_id');
            $table->foreignUuid('decided_by')->constrained('users');
            // approved or rejected.
            $table->string('decision', 16);
            $table->string('comment', 500)->nullable();
            // Who an approval was given for, under a delegation: they count as having approved.
            $table->foreignUuid('on_behalf_of')->nullable()->constrained('users');
            $table->timestamp('created_at');
            $table->index(['organization_id', 'subject_type', 'subject_id']);
        });

        foreach (['journal_drafts', 'payment_requests'] as $documents) {
            Schema::table($documents, function (Blueprint $table) use ($documents) {
                $table->unsignedSmallInteger('approvals_required')->default(1);
                // The returned document this one corrects (returned for correction, raised again).
                $table->foreignUuid('corrects_id')->nullable()->constrained($documents);
            });
        }

        // What a delegation hands over: payment approval (all delegations so far) or journal approval.
        Schema::table('approval_delegations', function (Blueprint $table) {
            $table->string('scope', 16)->default('payment');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('approval_delegations', 'scope')) {
            Schema::table('approval_delegations', function (Blueprint $table) {
                $table->dropColumn('scope');
            });
        }
        foreach (['journal_drafts', 'payment_requests'] as $documents) {
            Schema::table($documents, function (Blueprint $table) use ($documents) {
                if (Schema::hasColumn($documents, 'corrects_id')) {
                    $table->dropConstrainedForeignId('corrects_id');
                }
                $table->dropColumn('approvals_required');
            });
        }
        Schema::dropIfExists('approval_steps');
        Schema::dropIfExists('approval_levels');
    }
};
