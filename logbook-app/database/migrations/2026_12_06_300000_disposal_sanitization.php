<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0039 phase C4, additive (brief §22): data sanitization evidence for
 * storage-bearing equipment. A disposal says whether the asset holds data
 * (IT equipment by default); if it does, it is completed only with how the
 * data was removed, the certificate or report reference, when and by whom.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('log_asset_disposals', function (Blueprint $table) {
            $table->boolean('stores_data')->default(false);
            // wiped, degaussed, destroyed, removed, not_possible.
            $table->string('sanitization_method', 16)->nullable();
            $table->string('sanitization_reference', 120)->nullable();
            $table->date('sanitized_on')->nullable();
            $table->string('sanitized_by', 160)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('log_asset_disposals', function (Blueprint $table) {
            $table->dropColumn(['stores_data', 'sanitization_method', 'sanitization_reference', 'sanitized_on', 'sanitized_by']);
        });
    }
};
