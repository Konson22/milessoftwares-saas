<?php

namespace App\Logbook;

use App\Logbook\Models\LogResource;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Register checks that ask for a person's review rather than refusing
 * (ADR-0039 C1, brief §7, §10).
 *
 * - Serial numbers: an asset whose serial another asset of the
 *   organization already has is flagged, with the other one, for review;
 *   an asset officer clears the flag with what they found.
 * - Loss: reported (with what is known) by an officer, or by an approved
 *   verification finding; cleared when the asset is found. A lost asset is
 *   issued to nobody.
 */
final class AssetRegister
{
    /** Flags this asset and every other with the same serial; returns how many others share it. */
    public static function checkSerial(LogResource $resource, User $by): int
    {
        $serial = trim((string) $resource->serial_number);
        if ($serial === '' || $resource->kind !== 'asset') {
            return 0;
        }
        $others = LogResource::query()->where('kind', 'asset')->whereKeyNot($resource->id)
            ->whereRaw('lower(serial_number) = ?', [mb_strtolower($serial)])->get();
        if ($others->isEmpty()) {
            return 0;
        }
        foreach ([$resource, ...$others] as $asset) {
            if ($asset->serial_flagged_at === null || $asset->serial_reviewed_at !== null) {
                $asset->forceFill(['serial_flagged_at' => now(), 'serial_reviewed_at' => null, 'serial_reviewed_by' => null, 'serial_review_note' => null])->save();
            }
        }
        AuditTrail::record('resource.serial_duplicate', $resource, $by, ['serial' => $serial, 'also' => $others->map(fn (LogResource $o) => $o->label())->all()]);

        return $others->count();
    }

    public static function reviewSerial(LogResource $resource, string $note, User $by): LogResource
    {
        abort_unless(Handovers::officer(), 403, 'Only asset officers review serial numbers.');
        $note = trim($note);
        if (mb_strlen($note) < 5) {
            throw ValidationException::withMessages(['serial_review_note' => 'Say what you found (both are real assets, a typing mistake corrected, …).']);
        }
        if ($resource->serial_flagged_at === null || $resource->serial_reviewed_at !== null) {
            throw ValidationException::withMessages(['serial_review_note' => 'Nothing is waiting for review.']);
        }
        $resource->forceFill(['serial_reviewed_at' => now(), 'serial_reviewed_by' => $by->id, 'serial_review_note' => mb_substr($note, 0, 500)])->save();
        AuditTrail::record('resource.serial_reviewed', $resource, $by, ['note' => $note]);

        return $resource;
    }

    public static function reportLost(LogResource $resource, string $note, User $by, ?string $source = null): LogResource
    {
        $note = trim($note);
        if ($note === '') {
            throw ValidationException::withMessages(['lost_note' => 'Say what is known: when and where it was last seen.']);
        }
        if ($resource->lost_at !== null) {
            throw ValidationException::withMessages(['lost_note' => 'It is already reported lost.']);
        }
        $resource->forceFill(['lost_at' => now(), 'lost_reported_by' => $by->id, 'lost_note' => mb_substr($note, 0, 500)])->save();
        AuditTrail::record('resource.lost', $resource, $by, ['note' => $note, 'source' => $source]);

        return $resource;
    }

    public static function found(LogResource $resource, string $note, User $by): LogResource
    {
        abort_unless(Handovers::officer(), 403, 'Only asset officers record a lost asset as found.');
        if ($resource->lost_at === null) {
            throw ValidationException::withMessages(['found_note' => 'It is not reported lost.']);
        }
        $note = trim($note) !== '' ? trim($note) : throw ValidationException::withMessages(['found_note' => 'Say where and how it was found.']);
        $resource->forceFill(['lost_at' => null, 'lost_reported_by' => null, 'lost_note' => null])->save();
        AuditTrail::record('resource.found', $resource, $by, ['note' => $note]);

        return $resource;
    }
}
