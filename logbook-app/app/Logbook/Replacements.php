<?php

namespace App\Logbook;

use App\Logbook\Models\AssetReplacement;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\ResourceAssignment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Temporary replacements (ADR-0039 phase A2, brief §15).
 *
 * - An asset officer gives the holder of a faulty or unavailable asset a
 *   replacement until a date. It is issued through the normal custody path
 *   as a "replacement" allocation, so allocation limits apply: with a
 *   one-laptop rule the holder needs an approved policy exception, never a
 *   silent bypass.
 * - The replacement stays linked to the original (and its repair) until it
 *   is resolved: returned (automatically, when its return is received),
 *   made a permanent assignment (only if the rule then allows it), or
 *   another authorized resolution once it is no longer held.
 */
final class Replacements
{
    /**
     * @param  array<string, mixed>  $data  original_resource_id, replacement_resource_id, reason, maintenance_id, expected_return_on, accessories, condition
     */
    public static function create(array $data, User $by): AssetReplacement
    {
        abort_unless(Handovers::officer(), 403, 'Only asset officers issue replacements.');
        $errors = [];
        $original = is_string($data['original_resource_id'] ?? null) ? LogResource::query()->where('kind', 'asset')->find($data['original_resource_id']) : null;
        $replacement = is_string($data['replacement_resource_id'] ?? null) ? LogResource::query()->where('kind', 'asset')->find($data['replacement_resource_id']) : null;
        $custody = $original !== null ? Assignments::custodianRow($original->id) : null;
        if ($original === null || $custody === null || ($custody->user_id === null && $custody->person_id === null)) {
            $errors['original_resource_id'] = 'Choose an asset someone holds personally.';
        }
        if ($replacement === null) {
            $errors['replacement_resource_id'] = 'Choose the replacement asset.';
        } elseif ($original !== null && $replacement->id === $original->id) {
            $errors['replacement_resource_id'] = 'The replacement must be another asset.';
        } elseif (in_array($replacement->lifecycle_stage, ['disposed', 'retired', 'decommissioned'], true) || $replacement->status === 'retired') {
            $errors['replacement_resource_id'] = 'That asset is out of use.';
        } elseif (($replacement->operational_status ?? 'available') !== 'available') {
            $errors['replacement_resource_id'] = 'That asset is not available ('.(LogResource::OPERATIONAL[$replacement->operational_status] ?? $replacement->operational_status).').';
        } elseif (($held = Assignments::custodianRow($replacement->id)) !== null && ($held->user_id !== null || $held->person_id !== null)) {
            $errors['replacement_resource_id'] = 'That asset is already allocated to '.$held->holder().'.';
        }
        $reason = is_string($data['reason'] ?? null) ? trim($data['reason']) : '';
        if (mb_strlen($reason) < 5) {
            $errors['reason'] = 'Say why a replacement is needed.';
        }
        $maintenance = null;
        if (is_string($data['maintenance_id'] ?? null) && $data['maintenance_id'] !== '') {
            $maintenance = Maintenance::query()->find($data['maintenance_id']);
            if ($maintenance === null || $maintenance->resource_id !== $original?->id) {
                $errors['maintenance_id'] = 'Choose a maintenance record of the original asset.';
            }
        }
        $until = is_string($data['expected_return_on'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $data['expected_return_on']) ? $data['expected_return_on'] : null;
        if ($until === null || $until < Assignments::today()) {
            $errors['expected_return_on'] = 'Give the day it is expected back (today or later).';
        }
        if ($original !== null && AssetReplacement::query()->where('original_resource_id', $original->id)->where('status', 'open')->exists()) {
            $errors['original_resource_id'] = 'This asset already has a replacement out.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        /** @var LogResource $original */
        /** @var LogResource $replacement */
        /** @var ResourceAssignment $custody */
        [$type, $holder] = Handovers::holderOf($custody);

        return DB::transaction(function () use ($original, $replacement, $type, $holder, $reason, $maintenance, $until, $data, $by) {
            $reference = References::next('replacement', 'RPL');
            $assignment = Assignments::makeCustodian($replacement, [
                'target_type' => $type, 'target_id' => $holder, 'allocation_type' => 'replacement', 'expected_return_on' => $until,
                'condition' => $data['condition'] ?? null, 'accessories' => $data['accessories'] ?? null,
                'note' => "Replacement for {$original->label()}", 'source' => 'replacement', 'source_reference' => $reference,
            ], $by);
            $row = AssetReplacement::query()->create([
                'reference' => $reference, 'original_resource_id' => $original->id, 'replacement_resource_id' => $replacement->id,
                'holder_type' => $type, 'holder_id' => $holder, 'reason' => mb_substr($reason, 0, 2000), 'maintenance_id' => $maintenance?->id,
                'replacement_assignment_id' => $assignment->id, 'issued_on' => $assignment->starts_on->toDateString(),
                'expected_return_on' => $until, 'created_by' => $by->id,
            ]);
            AuditTrail::record('resource.replacement_issued', $original, $by, [
                'replacement' => $reference, 'asset' => $replacement->label(), 'holder' => $assignment->holder(),
                'until' => $until, 'maintenance' => $maintenance?->reference, 'policy_exception' => $assignment->policy_exception_id,
            ]);

            return $row;
        });
    }

    /** The replacement stays with the holder for good, if the allocation rule allows it then. */
    public static function makePermanent(AssetReplacement $replacement, User $by, ?string $note): AssetReplacement
    {
        abort_unless(Handovers::officer(), 403, 'Only asset officers resolve replacements.');

        return DB::transaction(function () use ($replacement, $by, $note) {
            $replacement = AssetReplacement::query()->whereKey($replacement->id)->lockForUpdate()->firstOrFail();
            $custody = ResourceAssignment::query()->whereKey($replacement->replacement_assignment_id)->lockForUpdate()->firstOrFail();
            if ($replacement->status !== 'open' || ! Handovers::open($custody)) {
                throw ValidationException::withMessages(['replacement' => 'Only an open replacement still held can become permanent.']);
            }
            AllocationPolicy::lockHolder($replacement->holder_type, $replacement->holder_id);
            // As an ordinary assignment it must fit the rule: the original returned, or another exception.
            $exception = AllocationPolicy::assertAllowed($replacement->replacement()->firstOrFail(), $replacement->holder_type, $replacement->holder_id, null, 'individual', 'replacement');
            $custody->forceFill(['allocation_type' => 'individual', 'expected_return_on' => null, 'policy_exception_id' => $exception?->id, 'flagged_at' => null, 'flag_reason' => null])->save();

            return self::settle($replacement, $by, 'made_permanent', $note);
        });
    }

    /** Another authorized resolution, once the replacement is no longer held under it. */
    public static function resolve(AssetReplacement $replacement, User $by, ?string $note): AssetReplacement
    {
        abort_unless(Handovers::officer(), 403, 'Only asset officers resolve replacements.');
        $note = is_string($note) && trim($note) !== '' ? trim($note) : throw ValidationException::withMessages(['reason' => 'Say how it was resolved.']);
        $custody = ResourceAssignment::query()->findOrFail($replacement->replacement_assignment_id);
        if (Handovers::open($custody)) {
            throw ValidationException::withMessages(['replacement' => 'It is still held as a replacement: receive its return or make it permanent.']);
        }

        return self::settle($replacement, $by, 'other', $note);
    }

    /** Closes the record; called by the return receipt and the actions above. */
    public static function settle(AssetReplacement $replacement, User $by, string $resolution, ?string $note): AssetReplacement
    {
        if ($replacement->status !== 'open') {
            throw ValidationException::withMessages(['replacement' => 'This replacement is already resolved.']);
        }
        $replacement->forceFill([
            'status' => 'resolved', 'resolution' => $resolution, 'resolution_note' => $note !== null ? mb_substr($note, 0, 2000) : null,
            'resolved_by' => $by->id, 'resolved_at' => now(),
        ])->save();
        AuditTrail::record('resource.replacement_resolved', $replacement->original()->firstOrFail(), $by, [
            'replacement' => $replacement->reference, 'resolution' => $resolution, 'note' => $note,
        ]);

        return $replacement;
    }

    /** @return array<string, mixed> */
    public static function present(AssetReplacement $r): array
    {
        $today = Assignments::today();

        return [
            'id' => $r->id, 'reference' => $r->reference,
            'original' => ['id' => $r->original_resource_id, 'label' => $r->original->label()],
            'replacement' => ['id' => $r->replacement_resource_id, 'label' => $r->replacement->label()],
            'holder' => AllocationPolicy::holderName($r->holder_type, $r->holder_id),
            'reason' => $r->reason, 'maintenance' => $r->maintenance?->reference,
            'issuedOn' => $r->issued_on->toDateString(), 'expectedReturnOn' => $r->expected_return_on->toDateString(),
            'overdue' => $r->status === 'open' && $r->expected_return_on->toDateString() < $today,
            'status' => $r->status, 'resolution' => $r->resolution !== null ? AssetReplacement::RESOLUTIONS[$r->resolution] : null,
            'resolutionNote' => $r->resolution_note, 'resolvedAt' => $r->resolved_at?->toIso8601String(),
            'held' => $r->status === 'open' && Handovers::open($r->replacementAssignment),
        ];
    }

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(Assignments::today());
    }
}
