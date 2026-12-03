<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-0040 O4 (brief §16): every movement says, on both sides, the
 * accountable branch, the assignment type (staff, office, store, location,
 * department, unallocated, or outside: provider/repairer), the office, and
 * the custodian (an office's accountable custodian; the staff member
 * themself) — beside the holder and physical location it already kept —
 * with the asset's condition, who received it, and its path (store_to_office…)
 * to search by. Physical relocation and custody change stay distinct kinds.
 *
 * Existing rows are filled once from what they recorded (the append-only
 * trigger is paused for that one backfill, on pgsql).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('log_asset_movements', function (Blueprint $table) {
            $table->uuid('from_branch_id')->nullable();
            $table->uuid('to_branch_id')->nullable();
            $table->string('from_assignment', 16)->nullable();
            $table->string('to_assignment', 16)->nullable();
            $table->uuid('from_office_id')->nullable();
            $table->uuid('to_office_id')->nullable();
            $table->string('from_custodian', 200)->nullable();
            $table->string('to_custodian', 200)->nullable();
            $table->string('condition', 16)->nullable();
            $table->uuid('received_by')->nullable();
            $table->string('path', 40)->nullable();
            $table->index(['organization_id', 'path', 'occurred_at']);
            $table->index(['organization_id', 'to_branch_id', 'occurred_at']);
            $table->index(['organization_id', 'from_branch_id', 'occurred_at']);
        });

        $pg = DB::getDriverName() === 'pgsql';
        if ($pg) {
            DB::unprepared('ALTER TABLE log_asset_movements DISABLE TRIGGER log_asset_movements_append_only');
        }
        $kinds = DB::table('log_locations')->pluck('kind', 'id');
        $branches = DB::table('log_resources')->pluck('branch_id', 'id');
        $type = function (?string $holderType, ?string $holderId) use ($kinds): string {
            return match ($holderType) {
                'user', 'person' => 'staff',
                'department' => 'department',
                'location' => match ($kinds[$holderId] ?? null) {
                    'store' => 'store', 'office', 'room' => 'office', default => 'location',
                },
                null => 'unallocated',
                default => 'outside',
            };
        };
        DB::table('log_asset_movements')->orderBy('id')->chunk(500, function ($rows) use ($type, $branches) {
            foreach ($rows as $m) {
                $from = $type($m->from_holder_type, $m->from_holder_id);
                $to = $type($m->to_holder_type, $m->to_holder_id);
                $office = fn (?string $holderId, string $t) => $t === 'office' ? $holderId : null;
                DB::table('log_asset_movements')->where('id', $m->id)->update([
                    'from_assignment' => $from, 'to_assignment' => $to,
                    'from_office_id' => $office($m->from_holder_id, $from),
                    'to_office_id' => $office($m->to_holder_id, $to),
                    'from_custodian' => $from === 'staff' ? $m->from_holder : null, 'to_custodian' => $to === 'staff' ? $m->to_holder : null,
                    'from_branch_id' => $branches[$m->log_resource_id] ?? null, 'to_branch_id' => $branches[$m->log_resource_id] ?? null,
                    'path' => "{$from}_to_{$to}",
                ]);
            }
        });
        if ($pg) {
            DB::unprepared('ALTER TABLE log_asset_movements ENABLE TRIGGER log_asset_movements_append_only');
        }
    }

    public function down(): void
    {
        Schema::table('log_asset_movements', function (Blueprint $table) {
            $table->dropIndex(['organization_id', 'path', 'occurred_at']);
            $table->dropIndex(['organization_id', 'to_branch_id', 'occurred_at']);
            $table->dropIndex(['organization_id', 'from_branch_id', 'occurred_at']);
            $table->dropColumn(['from_branch_id', 'to_branch_id', 'from_assignment', 'to_assignment', 'from_office_id', 'to_office_id',
                'from_custodian', 'to_custodian', 'condition', 'received_by', 'path']);
        });
    }
};
