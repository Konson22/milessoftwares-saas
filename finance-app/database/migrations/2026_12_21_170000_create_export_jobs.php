<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Exports that take longer than a web request (RFQ 5.12.22, 6.4.06-08): large PDF reports and the
 * complete export of the books. Built after the response, kept for a week, then removed. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('export_jobs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->index();
            $table->string('kind', 16);
            $table->string('name');
            $table->string('status', 12)->default('queued');
            $table->json('params')->nullable();
            $table->string('source_path')->nullable();
            $table->unsignedBigInteger('rows_total')->nullable();
            $table->string('result_path')->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->string('sha256', 64)->nullable();
            $table->text('error')->nullable();
            $table->uuid('requested_by');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('export_jobs');
    }
};
