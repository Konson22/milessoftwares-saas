<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Supporting documents (invoices, receipts, contracts, approvals) on
 * journals, bills, invoices and payment requests (App\Finance\Attachments).
 * Kept as evidence: rows are never updated or deleted by the application.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attachments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            // journal, bill, invoice or payment_request.
            $table->string('subject_type', 32);
            $table->uuid('subject_id');
            $table->string('name');
            $table->string('path');
            $table->string('mime', 100);
            $table->unsignedBigInteger('size');
            $table->foreignUuid('uploaded_by')->constrained('users');
            $table->timestamp('created_at');

            $table->index(['organization_id', 'subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attachments');
    }
};
