<?php

namespace App\Logbook;

use App\Logbook\Models\AssetTransfer;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\ResourceAssignment;
use Illuminate\Support\Collection;

/**
 * The RFP's lifecycle status of an asset (ADR-0039 C1, brief §10), derived
 * from the records, never stored or edited: a status changes only when a
 * workflow (custody, transfer, maintenance, disposal, loss report) does.
 *
 * Order of precedence: disposed, retired, lost, in transit, under repair,
 * damaged, then custody (assigned to a person, shared use, in store).
 * Physical condition and request status stay separate.
 */
final class AssetStatus
{
    public const STATUSES = [
        'in_store' => 'In store', 'assigned' => 'Assigned', 'shared_use' => 'Shared use', 'in_transit' => 'In transit',
        'under_repair' => 'Under repair', 'lost' => 'Lost', 'damaged' => 'Damaged', 'retired' => 'Retired', 'disposed' => 'Disposed',
    ];

    /** Statuses in which an asset is not issued to anyone (brief §10). */
    public const NOT_ISSUABLE = ['in_transit', 'under_repair', 'lost', 'damaged', 'retired', 'disposed'];

    public static function of(LogResource $resource): string
    {
        return self::forMany(collect([$resource]))[$resource->id];
    }

    /**
     * @param  Collection<int, LogResource>  $resources
     * @return array<string, string> id => status
     */
    public static function forMany(Collection $resources): array
    {
        $ids = $resources->pluck('id')->all();
        if ($ids === []) {
            return [];
        }
        $today = Assignments::today();
        $custody = ResourceAssignment::query()->whereIn('log_resource_id', $ids)->where('role', 'custodian')->whereNull('ended_at')
            ->whereDate('starts_on', '<=', $today)->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today))
            ->get()->keyBy('log_resource_id');
        $transit = AssetTransfer::query()->whereIn('resource_id', $ids)->where('status', 'in_transit')->pluck('resource_id')->flip();
        $repair = Maintenance::query()->whereIn('resource_id', $ids)->where('status', 'in_progress')->pluck('resource_id')->flip();
        $out = [];
        foreach ($resources as $r) {
            $held = $custody->get($r->id);
            $out[$r->id] = match (true) {
                $r->lifecycle_stage === 'disposed' => 'disposed',
                in_array($r->lifecycle_stage, ['retired', 'decommissioned'], true) || $r->status === 'retired' => 'retired',
                $r->lost_at !== null => 'lost',
                $transit->has($r->id) => 'in_transit',
                $r->operational_status === 'under_maintenance' || $repair->has($r->id) => 'under_repair',
                in_array($r->condition, ['damaged', 'unusable'], true) || $r->operational_status === 'out_of_service' => 'damaged',
                $held !== null && ($held->user_id !== null || $held->person_id !== null) => $held->allocation_type === 'shared' ? 'shared_use' : 'assigned',
                $held !== null && $held->department_id !== null => 'shared_use',
                default => 'in_store',
            };
        }

        return $out;
    }
}
