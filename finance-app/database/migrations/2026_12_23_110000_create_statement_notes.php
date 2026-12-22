<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Narrative notes to the financial statements, one list per financial year (RFQ 5.1.14). Additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('statement_notes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreignUuid('fiscal_year_id')->constrained('fiscal_years');
            $table->unsignedSmallInteger('position');
            $table->string('title', 150);
            $table->text('body');
            $table->foreignUuid('updated_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->index(['organization_id', 'fiscal_year_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('statement_notes');
    }
};
