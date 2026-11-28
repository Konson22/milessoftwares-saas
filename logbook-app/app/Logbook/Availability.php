<?php

namespace App\Logbook;

use App\Logbook\Models\LogResource;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * An asset's operational status (ADR-0033 §2.6): the one stored override
 * of availability. It changes only here, by an asset manager, with a
 * reason whenever the asset is not simply available, and every change is
 * in the asset's history. "In use" (an open trip) and "maintenance due"
 * are derived elsewhere and never stored.
 */
final class Availability
{
    public static function change(LogResource $resource, string $status, ?string $note, User $by): LogResource
    {
        if (! array_key_exists($status, LogResource::OPERATIONAL)) {
            throw ValidationException::withMessages(['operational_status' => 'Choose one of the statuses offered.']);
        }
        $note = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 500) : null;
        if ($status !== 'available' && $note === null) {
            throw ValidationException::withMessages(['operational_note' => 'Say why, so drivers and supervisors know what to expect.']);
        }
        if ($status === $resource->operational_status && $note === $resource->operational_note) {
            return $resource;
        }

        return DB::transaction(function () use ($resource, $status, $note, $by) {
            $from = $resource->operational_status;
            $resource->forceFill([
                'operational_status' => $status,
                'operational_note' => $status === 'available' ? null : $note,
                'operational_changed_at' => CarbonImmutable::now(),
            ])->save();
            AuditTrail::record('resource.operational_status', $resource, $by, [
                'from' => LogResource::OPERATIONAL[$from] ?? $from, 'to' => LogResource::OPERATIONAL[$status], 'note' => $note,
            ]);

            return $resource;
        });
    }
}
