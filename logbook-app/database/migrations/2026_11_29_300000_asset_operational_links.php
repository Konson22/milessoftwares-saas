<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * ADR-0036 phase 4, additive: links between bookings and the operational
 * records around them.
 *
 * - log_asset_reservations.flagged_at / flag_reason: a booking that a
 *   later safety restriction or maintenance falls on. Flagged, never
 *   cancelled; the flag clears itself when nothing blocks it any more.
 * - log_dispatches.asset_allocation_id: the trip planned from a vehicle
 *   booking.
 * - log_asset_checkouts: outbound rental handovers are recorded here too
 *   (rental_item_id, party_name; no member receives them, so holder_id
 *   becomes nullable). Items already handed over are backfilled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('log_asset_reservations', function (Blueprint $table) {
            $table->timestampTz('flagged_at')->nullable();
            $table->string('flag_reason', 500)->nullable();
        });
        Schema::table('log_dispatches', function (Blueprint $table) {
            $table->uuid('asset_allocation_id')->nullable();
            $table->index(['organization_id', 'asset_allocation_id']);
        });
        Schema::table('log_asset_checkouts', function (Blueprint $table) {
            $table->uuid('rental_item_id')->nullable();
            $table->string('party_name', 200)->nullable();
            $table->unique(['organization_id', 'rental_item_id']);
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE log_asset_checkouts ALTER COLUMN holder_id DROP NOT NULL');
            DB::statement('ALTER TABLE log_asset_checkouts ADD CONSTRAINT log_asset_checkouts_holder_check CHECK (holder_id IS NOT NULL OR rental_item_id IS NOT NULL)');
        } else {
            Schema::table('log_asset_checkouts', fn (Blueprint $table) => $table->uuid('holder_id')->nullable()->change());
        }
        // SQLite rebuilds the table on change(): the one-open partial index is recreated with its condition.
        DB::statement('DROP INDEX IF EXISTS log_asset_checkouts_one_open');
        DB::statement("CREATE UNIQUE INDEX log_asset_checkouts_one_open ON log_asset_checkouts (organization_id, log_resource_id) WHERE status IN ('pending', 'out')");

        $this->backfillRentals();
    }

    public function down(): void
    {
        DB::table('log_asset_checkouts')->whereNotNull('rental_item_id')->delete();
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE log_asset_checkouts DROP CONSTRAINT IF EXISTS log_asset_checkouts_holder_check');
            DB::statement('ALTER TABLE log_asset_checkouts ALTER COLUMN holder_id SET NOT NULL');
        }
        Schema::table('log_asset_checkouts', function (Blueprint $table) {
            $table->dropUnique(['organization_id', 'rental_item_id']);
            $table->dropColumn(['rental_item_id', 'party_name']);
        });
        Schema::table('log_dispatches', function (Blueprint $table) {
            $table->dropIndex(['organization_id', 'asset_allocation_id']);
            $table->dropColumn('asset_allocation_id');
        });
        Schema::table('log_asset_reservations', function (Blueprint $table) {
            $table->dropColumn(['flagged_at', 'flag_reason']);
        });
    }

    /**
     * One check-out per outbound rental item already handed over, so the
     * register of what is out and the reading history include them. Can
     * run more than once; the reference is the agreement's plus the item.
     */
    private function backfillRentals(): void
    {
        $items = DB::table('log_rental_items as i')
            ->join('log_rental_agreements as a', 'a.id', '=', 'i.agreement_id')
            ->leftJoin('log_rental_parties as p', 'p.id', '=', 'a.party_id')
            ->join('log_asset_reservations as h', fn ($j) => $j->on('h.source_id', '=', 'i.id')->where('h.source', 'rental'))
            ->leftJoin('log_asset_checkouts as c', 'c.rental_item_id', '=', 'i.id')
            ->where('a.direction', 'outbound')->whereNotNull('i.handed_over_at')->whereNull('c.id')
            ->orderBy('i.handed_over_at')
            ->get(['i.*', 'a.reference as agreement_reference', 'a.ends_at as due_at', 'a.status as agreement_status', 'a.created_by as agreement_creator', 'p.name as party_name', 'h.id as hold_id']);
        $open = [];
        foreach ($items as $i => $item) {
            $returned = $item->returned_at !== null;
            $key = $item->organization_id.'|'.$item->log_resource_id;
            // The one-open rule: an older unreturned item of the same asset is left out.
            if (! $returned && isset($open[$key])) {
                continue;
            }
            if (! $returned) {
                $open[$key] = true;
            }
            DB::table('log_asset_checkouts')->insert([
                'id' => (string) Str::uuid7(),
                'organization_id' => $item->organization_id,
                'reference' => mb_substr($item->agreement_reference.'/'.substr((string) $item->id, -6), 0, 32),
                'log_resource_id' => $item->log_resource_id,
                'reservation_id' => $item->hold_id,
                'rental_item_id' => $item->id,
                'party_name' => $item->party_name,
                'status' => $returned ? 'returned' : 'out',
                'released_by' => $item->handed_over_by ?? $item->agreement_creator,
                'released_at' => $item->handed_over_at,
                'confirmed_at' => $item->handed_over_at,
                'due_at' => $item->due_at,
                'reading_measure' => $item->reading_measure,
                'opening_reading' => $item->opening_reading,
                'closing_reading' => $item->closing_reading,
                'opening_condition' => $item->handover_condition ?? 'good',
                'return_condition' => $item->return_condition,
                'checkout_entry_id' => $item->handover_entry_id,
                'return_entry_id' => $item->return_entry_id,
                'release_note' => $item->handover_note,
                'returned_at' => $item->returned_at,
                'received_by' => $item->returned_by,
                'outcome' => $returned ? 'good' : null,
                'return_note' => $item->return_note,
                'revision' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
};
