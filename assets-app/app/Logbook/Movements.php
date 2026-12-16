<?php

namespace App\Logbook;

use App\Logbook\Models\AssetMovement;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\ResourceAssignment;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * The asset movement history (ADR-0039 phase B1, brief §17).
 *
 * Domain services call record() in the transaction that moves the asset:
 * custody (Assignments, Handovers), transfers, verification, maintenance
 * with an outside provider, retirement and disposal, and register edits of
 * the location. Nothing else writes here, nothing changes a row; a mistake
 * gets a correction row (correct()), which never moves the asset itself.
 */
final class Movements
{
    /**
     * ADR-0040 O4 (brief §16): each side also gets its branch, assignment
     * type, office and custodian, from the custody rows given; the
     * asset's condition and who received it are kept too.
     *
     * @param  array{from?: ResourceAssignment|array{0: string, 1: string|null, 2: string|null}|null, to?: ResourceAssignment|array{0: string, 1: string|null, 2: string|null}|null, from_location_id?: string|null, to_location_id?: string|null, from_branch_id?: string|null, condition?: string|null, received_by?: string|null, reason?: string|null, initiated_by?: string|null, approved_by?: string|null, executed_by?: string|null, source_type?: string|null, source_id?: string|null, source_reference?: string|null, corrects_id?: string|null}  $data
     */
    public static function record(LogResource $resource, string $kind, array $data): AssetMovement
    {
        $from = self::holder($data['from'] ?? null);
        $to = array_key_exists('to', $data) ? self::holder($data['to']) : $from;
        $fromSide = self::side($data['from'] ?? null);
        $toSide = array_key_exists('to', $data) ? self::side($data['to']) : $fromSide;
        $fromLocation = array_key_exists('from_location_id', $data) ? $data['from_location_id'] : $resource->location_id;
        $toLocation = array_key_exists('to_location_id', $data) ? $data['to_location_id'] : $fromLocation;
        $paths = Location::query()->whereIn('id', array_filter([$fromLocation, $toLocation]))->get()->mapWithKeys(fn (Location $l) => [$l->id => $l->path()]);
        $fromBranch = array_key_exists('from_branch_id', $data) ? $data['from_branch_id'] : ($resource->getOriginal('branch_id') ?? $resource->branch_id);

        return AssetMovement::query()->create([
            'log_resource_id' => $resource->id, 'kind' => $kind,
            'from_holder_type' => $from[0], 'from_holder_id' => $from[1], 'from_holder' => $from[2],
            'to_holder_type' => $to[0], 'to_holder_id' => $to[1], 'to_holder' => $to[2],
            'from_branch_id' => $fromBranch, 'to_branch_id' => $resource->branch_id,
            'from_assignment' => $fromSide['type'], 'to_assignment' => $toSide['type'],
            'from_office_id' => $fromSide['office'], 'to_office_id' => $toSide['office'],
            'from_custodian' => $fromSide['custodian'], 'to_custodian' => $toSide['custodian'],
            'path' => "{$fromSide['type']}_to_{$toSide['type']}",
            'condition' => is_string($data['condition'] ?? null) && $data['condition'] !== '' ? $data['condition'] : $resource->condition,
            'received_by' => $data['received_by'] ?? null,
            'from_location_id' => $fromLocation, 'from_location' => $fromLocation !== null ? ($paths[$fromLocation] ?? null) : null,
            'to_location_id' => $toLocation, 'to_location' => $toLocation !== null ? ($paths[$toLocation] ?? null) : null,
            'from_department_id' => $resource->getOriginal('department_id') ?? $resource->department_id, 'to_department_id' => $resource->department_id,
            'occurred_at' => now(),
            'reason' => isset($data['reason']) && trim((string) $data['reason']) !== '' ? mb_substr(trim((string) $data['reason']), 0, 2000) : null,
            'initiated_by' => $data['initiated_by'] ?? $data['executed_by'] ?? null,
            'approved_by' => $data['approved_by'] ?? null,
            'executed_by' => $data['executed_by'] ?? null,
            'source_type' => $data['source_type'] ?? null, 'source_id' => $data['source_id'] ?? null,
            'source_reference' => isset($data['source_reference']) ? mb_substr((string) $data['source_reference'], 0, 40) : null,
            'corrects_id' => $data['corrects_id'] ?? null,
        ]);
    }

    /** An authorized note that a recorded movement was wrong. It changes nothing on the asset. */
    public static function correct(AssetMovement $movement, string $reason, User $by): AssetMovement
    {
        abort_unless(Handovers::officer(), 403, 'Only asset officers record corrections.');
        $reason = trim($reason);
        if (mb_strlen($reason) < 10) {
            throw ValidationException::withMessages(['reason' => 'Explain what was wrong and what is right (at least a sentence).']);
        }
        if ($movement->kind === 'correction') {
            throw ValidationException::withMessages(['reason' => 'Correct the original movement, not a correction.']);
        }
        $correction = AssetMovement::query()->create([
            'log_resource_id' => $movement->log_resource_id, 'kind' => 'correction',
            'from_holder_type' => $movement->from_holder_type, 'from_holder_id' => $movement->from_holder_id, 'from_holder' => $movement->from_holder,
            'to_holder_type' => $movement->to_holder_type, 'to_holder_id' => $movement->to_holder_id, 'to_holder' => $movement->to_holder,
            'from_location_id' => $movement->from_location_id, 'from_location' => $movement->from_location,
            'to_location_id' => $movement->to_location_id, 'to_location' => $movement->to_location,
            'from_department_id' => $movement->from_department_id, 'to_department_id' => $movement->to_department_id,
            'from_branch_id' => $movement->from_branch_id, 'to_branch_id' => $movement->to_branch_id,
            'from_assignment' => $movement->from_assignment, 'to_assignment' => $movement->to_assignment,
            'from_office_id' => $movement->from_office_id, 'to_office_id' => $movement->to_office_id,
            'from_custodian' => $movement->from_custodian, 'to_custodian' => $movement->to_custodian,
            'path' => $movement->path, 'condition' => $movement->condition,
            'occurred_at' => now(), 'reason' => mb_substr($reason, 0, 2000),
            'initiated_by' => $by->id, 'executed_by' => $by->id, 'corrects_id' => $movement->id,
            'source_type' => 'movement', 'source_id' => $movement->id,
        ]);
        AuditTrail::record('resource.movement_corrected', $movement->resource, $by, ['movement' => $movement->id, 'reason' => $reason]);

        return $correction;
    }

    /** Movement paths as people read them (brief §16). */
    public const SIDES = [
        'staff' => 'Staff', 'office' => 'Office', 'store' => 'Store', 'location' => 'Place', 'department' => 'Department',
        'unallocated' => 'Unallocated', 'outside' => 'Outside (repairer, provider)',
    ];

    /**
     * The assignment type, office and custodian of one side.
     *
     * @param  ResourceAssignment|array{0: string, 1: string|null, 2: string|null}|null  $holder
     * @return array{type: string, office: string|null, custodian: string|null}
     */
    private static function side(ResourceAssignment|array|null $holder): array
    {
        if ($holder === null) {
            return ['type' => 'unallocated', 'office' => null, 'custodian' => null];
        }
        if (is_array($holder)) {
            $type = match ($holder[0]) {
                'user', 'person' => 'staff',
                'department' => 'department',
                'location' => self::placeType($holder[1]),
                default => 'outside',
            };

            return ['type' => $type, 'office' => $type === 'office' ? $holder[1] : null, 'custodian' => $type === 'staff' && $holder[2] !== null ? mb_substr($holder[2], 0, 200) : null];
        }
        $type = $holder->assignment_type ?? match (true) {
            $holder->user_id !== null, $holder->person_id !== null => 'staff',
            $holder->department_id !== null => 'department',
            default => self::placeType($holder->location_id),
        };
        $custodian = $type === 'staff' ? $holder->holder() : $holder->accountable?->name;

        return ['type' => $type, 'office' => $type === 'office' ? $holder->location_id : null, 'custodian' => $custodian !== null ? mb_substr($custodian, 0, 200) : null];
    }

    private static function placeType(?string $locationId): string
    {
        return match ($locationId !== null ? Location::query()->whereKey($locationId)->value('kind') : null) {
            'store' => 'store', 'office', 'room' => 'office', default => 'location',
        };
    }

    /**
     * @param  ResourceAssignment|array{0: string, 1: string|null, 2: string|null}|null  $holder
     * @return array{0: string|null, 1: string|null, 2: string|null}
     */
    private static function holder(ResourceAssignment|array|null $holder): array
    {
        if ($holder === null) {
            return [null, null, null];
        }
        if (is_array($holder)) {
            return [$holder[0], $holder[1], $holder[2] !== null ? mb_substr($holder[2], 0, 200) : null];
        }
        [$type, $id] = Handovers::holderOf($holder);

        return [$type, $id, mb_substr($holder->holder(), 0, 200)];
    }
}
