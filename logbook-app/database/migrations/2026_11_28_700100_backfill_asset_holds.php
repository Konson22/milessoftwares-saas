<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * ADR-0036 D2: existing rental items and vehicle trips get their row in
 * log_asset_reservations, so the one availability service sees every hold.
 * Additive only: nothing is changed or deleted in the source tables, and
 * running it again adds nothing (one row per source record).
 *
 * Holds that already overlap one another (made before the shared check
 * existed) are kept, marked not exclusive, so the history stays whole.
 */
return new class extends Migration
{
    public function up(): void
    {
        $zones = DB::table('workspaces')->pluck('timezone', 'organization_id');
        $have = fn (string $source) => DB::table('log_asset_reservations')->where('source', $source)->pluck('source_id')->flip();

        $done = $have('rental');
        $items = DB::table('log_rental_items as i')->join('log_rental_agreements as a', 'a.id', '=', 'i.agreement_id')
            ->where('a.status', '!=', 'draft')
            ->get(['i.id', 'i.organization_id', 'i.log_resource_id', 'i.handed_over_at', 'i.returned_at', 'a.reference', 'a.direction', 'a.status',
                'a.starts_at', 'a.ends_at', 'a.department_id', 'a.responsible_id', 'a.created_by', 'a.reserved_by', 'a.reserved_at',
                'a.cancelled_by', 'a.cancelled_at', 'a.cancelled_reason']);
        foreach ($items as $i) {
            if ($done->has($i->id)) {
                continue;
            }
            $status = match ($i->status) {
                'reserved' => 'confirmed',
                'active' => $i->returned_at !== null ? 'completed' : ($i->handed_over_at !== null ? 'active' : 'confirmed'),
                'cancelled' => 'cancelled',
                default => 'completed',
            };
            $this->insert([
                'organization_id' => $i->organization_id, 'log_resource_id' => $i->log_resource_id,
                'source' => 'rental', 'source_id' => $i->id, 'status' => $status, 'exclusive' => $i->direction === 'outbound',
                'starts_at' => $i->starts_at, 'ends_at' => $i->ends_at,
                'department_id' => $i->department_id, 'responsible_id' => $i->responsible_id,
                'purpose' => $i->reference.' · '.($i->direction === 'outbound' ? 'Hired out' : 'Hired in'),
                'created_by' => $i->reserved_by ?? $i->created_by, 'confirmed_by' => $i->reserved_by, 'confirmed_at' => $i->reserved_at,
                'completed_at' => $status === 'completed' ? ($i->returned_at ?? $i->ends_at) : null,
                'cancelled_by' => $status === 'cancelled' ? $i->cancelled_by : null,
                'cancelled_at' => $status === 'cancelled' ? ($i->cancelled_at ?? now()) : null,
                'cancel_reason' => $status === 'cancelled' ? $i->cancelled_reason : null,
            ]);
        }

        $done = $have('trip');
        foreach (DB::table('log_dispatches')->orderBy('created_at')->get() as $d) {
            if ($done->has($d->id)) {
                continue;
            }
            $tz = $zones[$d->organization_id] ?? 'UTC';
            $day = substr((string) $d->planned_on, 0, 10);
            $from = CarbonImmutable::parse($day.' '.($d->planned_time !== null ? substr((string) $d->planned_time, 0, 5) : '00:00'), $tz)->utc();
            $to = CarbonImmutable::parse($day, $tz)->addDay()->utc();
            $status = match ($d->status) {
                'planned' => 'confirmed', 'started' => 'active', 'done' => 'completed', default => 'cancelled',
            };
            $this->insert([
                'organization_id' => $d->organization_id, 'log_resource_id' => $d->log_resource_id,
                'source' => 'trip', 'source_id' => $d->id, 'status' => $status, 'exclusive' => false,
                'starts_at' => $from, 'ends_at' => $to,
                'for_user_id' => $d->user_id, 'operator_id' => $d->user_id,
                'purpose' => mb_substr('Trip'.($d->destination !== null ? " to {$d->destination}" : ''), 0, 500),
                'created_by' => $d->created_by, 'confirmed_by' => $d->created_by, 'confirmed_at' => $d->created_at,
                'completed_at' => $status === 'completed' ? $d->updated_at : null,
                'cancelled_by' => $status === 'cancelled' ? $d->cancelled_by : null,
                'cancelled_at' => $status === 'cancelled' ? ($d->cancelled_at ?? $d->updated_at) : null,
                'cancel_reason' => $status === 'cancelled' ? $d->cancel_reason : null,
            ]);
        }
    }

    public function down(): void
    {
        // Only the rows this backfill could have made: holds of rentals and trips.
        DB::table('log_asset_reservations')->whereIn('source', ['rental', 'trip'])->delete();
    }

    /** @param  array<string, mixed>  $row */
    private function insert(array $row): void
    {
        $row = ['id' => (string) Str::uuid7(), ...$row, 'revision' => 1, 'created_at' => now(), 'updated_at' => now()];
        try {
            DB::transaction(fn () => DB::table('log_asset_reservations')->insert($row));
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) !== '23P01') {
                throw $e;
            }
            DB::table('log_asset_reservations')->insert([...$row, 'exclusive' => false]);
        }
    }
};
