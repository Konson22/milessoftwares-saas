<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0041 D5 (Phase 2): evaluation methods.
 *
 * - sourcing_events.evaluation_method: lowest_compliant (today's rule, the
 *   default), weighted (technical points + financial points, highest wins)
 *   or technical_then_financial (offers at or above the minimum technical
 *   score compete on price).
 * - sourcing_events.financial_weight: the price's share in a weighted
 *   evaluation (percent); min_technical_score: the technical threshold in
 *   percent of the technical maximum.
 * - evaluation_criteria.weight: a scored criterion's share (percent).
 *
 * Set with the criteria while the event is a draft, so fixed at issue.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sourcing_events', function (Blueprint $table) {
            $table->string('evaluation_method', 24)->default('lowest_compliant');
            $table->unsignedSmallInteger('financial_weight')->nullable();
            $table->decimal('min_technical_score', 5, 2)->nullable();
        });
        Schema::table('evaluation_criteria', function (Blueprint $table) {
            $table->decimal('weight', 5, 2)->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE sourcing_events ADD CONSTRAINT sourcing_events_evaluation_method_check
                    CHECK (evaluation_method IN ('lowest_compliant', 'weighted', 'technical_then_financial'));
                ALTER TABLE sourcing_events ADD CONSTRAINT sourcing_events_financial_weight_check
                    CHECK (financial_weight IS NULL OR financial_weight BETWEEN 0 AND 100);
                ALTER TABLE sourcing_events ADD CONSTRAINT sourcing_events_min_technical_check
                    CHECK (min_technical_score IS NULL OR (min_technical_score >= 0 AND min_technical_score <= 100));
                ALTER TABLE evaluation_criteria ADD CONSTRAINT evaluation_criteria_weight_check
                    CHECK (weight IS NULL OR (weight > 0 AND weight <= 100));
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE sourcing_events DROP CONSTRAINT IF EXISTS sourcing_events_evaluation_method_check;
                ALTER TABLE sourcing_events DROP CONSTRAINT IF EXISTS sourcing_events_financial_weight_check;
                ALTER TABLE sourcing_events DROP CONSTRAINT IF EXISTS sourcing_events_min_technical_check;
                ALTER TABLE evaluation_criteria DROP CONSTRAINT IF EXISTS evaluation_criteria_weight_check;
                SQL);
        }
        Schema::table('evaluation_criteria', function (Blueprint $table) {
            $table->dropColumn('weight');
        });
        Schema::table('sourcing_events', function (Blueprint $table) {
            $table->dropColumn(['evaluation_method', 'financial_weight', 'min_technical_score']);
        });
    }
};
