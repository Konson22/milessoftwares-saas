<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Department, location and output as dimensions (RFQ 5.2.03, 5.2.07, 5.3.06, 5.11.12, 5.16.05-06),
 * switched on per organization like activity, fund and grant. Additive only: existing lines keep
 * what they have and carry none of the new ones.
 */
return new class extends Migration
{
    private const KINDS = ['department', 'location', 'output'];

    public function up(): void
    {
        Schema::table('journal_lines', function (Blueprint $table) {
            foreach (self::KINDS as $kind) {
                $table->foreignUuid("{$kind}_id")->nullable()->constrained('dimension_values');
                $table->index(['organization_id', "{$kind}_id"]);
            }
        });

        Schema::table('accounts', function (Blueprint $table) {
            foreach (self::KINDS as $kind) {
                $table->boolean("requires_{$kind}")->default(false);
            }
        });
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn(array_map(fn (string $kind) => "requires_{$kind}", self::KINDS));
        });
        Schema::table('journal_lines', function (Blueprint $table) {
            foreach (self::KINDS as $kind) {
                $table->dropIndex(['organization_id', "{$kind}_id"]);
                $table->dropConstrainedForeignId("{$kind}_id");
            }
        });
    }
};
