<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A grant may refuse hand-made spending that breaks its eligibility rules (RFQ 5.3.12). Off for every existing grant. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grants', function (Blueprint $table) {
            $table->boolean('block_ineligible')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('grants', function (Blueprint $table) {
            $table->dropColumn('block_ineligible');
        });
    }
};
