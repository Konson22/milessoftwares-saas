<?php

namespace App\Logbook;

use App\Logbook\Models\LogResource;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * An asset's lifecycle stage (ADR-0034 §8), apart from whether it can be
 * used today (Availability). Stages move along allowed transitions only,
 * each one in the asset's history with its reason. `status` follows the
 * stage (LogResource::statusFor), so only commissioned and active assets
 * take new records, and decommissioned, disposed and retired ones keep
 * every record they have. "Disposed" is reached only through an approved
 * disposal (ADR-0034 phase 3), never set by hand.
 */
final class Lifecycle
{
    /** @var array<string, list<string>> */
    public const NEXT = [
        'registered' => ['received', 'commissioned', 'active', 'decommissioned'],
        'received' => ['commissioned', 'active', 'decommissioned'],
        'commissioned' => ['active', 'temporarily_inactive', 'decommissioned'],
        'active' => ['temporarily_inactive', 'decommissioned', 'retired'],
        'temporarily_inactive' => ['active', 'decommissioned', 'retired'],
        'decommissioned' => ['active', 'retired'],
        // Restoring a retired asset was possible before the stages; it still is.
        'retired' => ['active'],
        'disposed' => [],
    ];

    /** Only a completed disposal (Disposals::complete) reaches "disposed", from any stage. */
    public static function dispose(LogResource $resource, string $note, User $by): LogResource
    {
        $from = $resource->lifecycle_stage;
        $resource->lifecycle_stage = 'disposed';
        $resource->save();
        Movements::record($resource, 'disposal', ['from' => Assignments::custodianRow($resource->id), 'reason' => $note, 'executed_by' => $by->id, 'source_type' => 'disposal']);
        AuditTrail::record('resource.lifecycle', $resource, $by, [
            'from' => LogResource::LIFECYCLE[$from] ?? $from, 'to' => LogResource::LIFECYCLE['disposed'], 'note' => mb_substr($note, 0, 500),
        ]);

        return $resource;
    }

    /** ADR-0035 D-R2: a hired-in asset given back to its provider is retired, from any stage but disposed. */
    public static function returnToProvider(LogResource $resource, string $note, User $by): LogResource
    {
        $from = $resource->lifecycle_stage;
        if ($from === 'disposed' || $from === 'retired') {
            return $resource;
        }
        $resource->lifecycle_stage = 'retired';
        $resource->save();
        Movements::record($resource, 'retirement', ['from' => Assignments::custodianRow($resource->id), 'to' => ['provider', null, 'Returned to provider'], 'reason' => $note, 'executed_by' => $by->id, 'source_type' => 'rental']);
        AuditTrail::record('resource.lifecycle', $resource, $by, [
            'from' => LogResource::LIFECYCLE[$from] ?? $from, 'to' => LogResource::LIFECYCLE['retired'], 'note' => mb_substr($note, 0, 500),
        ]);

        return $resource;
    }

    public static function change(LogResource $resource, string $stage, ?string $note, User $by): LogResource
    {
        $from = $resource->lifecycle_stage;
        if (! in_array($stage, self::NEXT[$from] ?? [], true)) {
            throw ValidationException::withMessages(['lifecycle_stage' => sprintf(
                '%s cannot move to %s.', LogResource::LIFECYCLE[$from] ?? $from, mb_strtolower(LogResource::LIFECYCLE[$stage] ?? $stage),
            )]);
        }
        $note = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 500) : null;
        if (in_array($stage, ['temporarily_inactive', 'decommissioned', 'retired'], true) && $note === null) {
            throw ValidationException::withMessages(['lifecycle_note' => 'Say why, so the asset history explains it.']);
        }

        return DB::transaction(function () use ($resource, $stage, $from, $note, $by) {
            $resource->lifecycle_stage = $stage;
            if ($stage === 'commissioned' && $resource->commissioned_on === null) {
                $resource->commissioned_on = CarbonImmutable::now();
            }
            $resource->save();
            AuditTrail::record('resource.lifecycle', $resource, $by, [
                'from' => LogResource::LIFECYCLE[$from] ?? $from, 'to' => LogResource::LIFECYCLE[$stage], 'note' => $note,
            ]);
            if ($stage === 'retired') {
                Movements::record($resource, 'retirement', ['from' => Assignments::custodianRow($resource->id), 'reason' => $note, 'executed_by' => $by->id, 'source_type' => 'register']);
            }

            return $resource;
        });
    }

    /**
     * The stages an asset can move to next, as options.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function options(LogResource $resource): array
    {
        return array_map(fn (string $s) => ['value' => $s, 'label' => LogResource::LIFECYCLE[$s]], self::NEXT[$resource->lifecycle_stage] ?? []);
    }
}
