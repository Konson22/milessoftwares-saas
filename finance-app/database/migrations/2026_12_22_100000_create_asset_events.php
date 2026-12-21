<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Maintenance and physical verification records on a fixed asset (RFQ 5.10.14, 5.10.15).
 * A log: rows are added, never changed. Posts nothing to the ledger. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asset_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreignUuid('fixed_asset_id')->constrained('fixed_assets');
            $table->string('kind', 16);
            $table->date('event_on');
            $table->text('summary');
            $table->string('by_whom')->nullable();
            $table->bigInteger('cost_minor')->nullable();
            $table->date('next_due_on')->nullable();
            $table->string('outcome', 16)->nullable();
            $table->string('found_location')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'fixed_asset_id', 'event_on']);
            $table->index(['organization_id', 'kind', 'next_due_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_events');
    }
};
