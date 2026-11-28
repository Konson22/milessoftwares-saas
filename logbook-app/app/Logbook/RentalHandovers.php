<?php

namespace App\Logbook;

use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\MeterEvent;
use App\Logbook\Models\RentalAgreement;
use App\Logbook\Models\RentalItem;
use App\Logbook\Models\ResourceAssignment;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Rentals R2 (ADR-0035 §4): handovers, returns, damage, verification and
 * closing. Operational only: closing asks for no settlement.
 *
 * - Holders of rentals.handover (or rental managers) hand each asset over
 *   with its condition and, if it has a meter, the opening reading; the
 *   first handover puts the agreement on hire. Our internal custodian
 *   stays accountable (D-R1): custody does not change.
 * - Returns are recorded asset by asset, with condition, the closing
 *   reading (not below the opening unless a meter was replaced, reset or
 *   corrected in between) and any damage, raised as an issue linked to the
 *   agreement. The last return makes the agreement "returned".
 * - Holders of rentals.close verify each return. Whoever recorded it may
 *   verify it only by overriding, with a note (D-R3).
 * - Closing needs every asset returned and verified. Damage issues stay
 *   open. A hired-in asset is given back: retired, "Returned to provider"
 *   (D-R2), unless it is booked on another agreement.
 */
final class RentalHandovers
{
    public const HANDOVER = 'logbook.rentals.handover';

    public const CLOSE = 'logbook.rentals.close';

    public static function hands(?Member $member = null): bool
    {
        $member ??= Member::current();

        return $member->can(self::HANDOVER) || Rentals::manages($member);
    }

    public static function closes(?Member $member = null): bool
    {
        $member ??= Member::current();

        return $member->can(self::CLOSE) || $member->can('logbook.manage');
    }

    /** @param  array<string, mixed>  $data  handed_over_at, reading_measure, opening_reading, condition, note, entry_id */
    public static function handover(RentalAgreement $agreement, RentalItem $item, array $data, User $by): RentalItem
    {
        abort_unless(self::hands(), 403, 'You do not record rental handovers here.');

        $key = is_string($data['key'] ?? null) ? $data['key'] : null;
        if ($key !== null && ($done = RentalItem::query()->where('handover_key', $key)->first()) !== null) {
            return $done;
        }

        return DB::transaction(function () use ($agreement, $item, $data, $by, $key) {
            $agreement = self::lock($agreement, ['reserved', 'active'], 'Only a reserved agreement or one on hire is handed over.');
            $item = self::item($agreement, $item);
            if ($item->handed_over_at !== null) {
                throw ValidationException::withMessages(['item' => 'This asset was already handed over.']);
            }
            $resource = LogResource::query()->whereKey($item->log_resource_id)->lockForUpdate()->firstOrFail();
            if ($agreement->direction === 'outbound' && in_array($resource->operational_status, ['out_of_service', 'under_maintenance', 'inactive'], true)) {
                throw ValidationException::withMessages(['item' => "{$resource->label()} is ".str_replace('_', ' ', $resource->operational_status).': it is not handed over.']);
            }
            $at = self::when($data['handed_over_at'] ?? null, 'handed_over_at');
            [$measure, $reading] = self::reading($data, 'opening_reading');
            if ($agreement->direction === 'outbound') {
                // ADR-0036 phase 4: the shared register and reading history.
                AssetCheckouts::mustBeIn($resource->id, $item->id);
                $last = $measure !== null && $reading !== null ? AssetCheckouts::lastReading($resource->id, $measure) : null;
                if ($last !== null && $reading < $last) {
                    throw ValidationException::withMessages(['opening_reading' => "It is below the last {$last} recorded. If the meter was replaced, reset or corrected, record that on the asset first."]);
                }
            }
            $condition = self::condition($data['condition'] ?? null);
            $entry = self::entry($data['entry_id'] ?? null);
            $item->forceFill([
                'handed_over_at' => $at, 'handed_over_by' => $by->id, 'reading_measure' => $measure, 'opening_reading' => $reading,
                'handover_condition' => $condition, 'handover_note' => self::text($data['note'] ?? null), 'handover_entry_id' => $entry,
                'handover_key' => $key,
            ])->save();
            if ($condition !== $resource->condition) {
                $resource->forceFill(['condition' => $condition])->save();
            }
            if ($agreement->status === 'reserved') {
                $agreement->forceFill(['status' => 'active'])->save();
            }
            $agreement->forceFill(['revision' => $agreement->revision + 1])->save();
            $details = ['rental' => $agreement->reference, 'at' => Rentals::local($at), 'condition' => LogResource::CONDITIONS[$condition] ?? $condition,
                'reading' => $reading !== null ? "{$reading} ".self::unit($measure) : null];
            Rentals::syncHolds($agreement, $by);
            AuditTrail::record('rental.handed_over', $agreement, $by, ['asset' => $resource->label(), ...$details]);
            AuditTrail::record('resource.rental_handed_over', $resource, $by, $details);

            return $item;
        });
    }

    /**
     * @param  array<string, mixed>  $data  returned_at, closing_reading, condition, note, entry_id,
     *                                      damage (title, description, severity, restriction)
     */
    public static function receive(RentalAgreement $agreement, RentalItem $item, array $data, User $by): RentalItem
    {
        abort_unless(self::hands(), 403, 'You do not record rental returns here.');

        $key = is_string($data['key'] ?? null) ? $data['key'] : null;
        if ($key !== null && ($done = RentalItem::query()->where('return_key', $key)->first()) !== null) {
            return $done;
        }

        return DB::transaction(function () use ($agreement, $item, $data, $by, $key) {
            $agreement = self::lock($agreement, ['active'], 'Only an agreement on hire takes returns.');
            $item = self::item($agreement, $item);
            if ($item->handed_over_at === null) {
                throw ValidationException::withMessages(['item' => 'This asset was never handed over.']);
            }
            if ($item->returned_at !== null) {
                throw ValidationException::withMessages(['item' => 'This asset was already returned.']);
            }
            $resource = LogResource::query()->whereKey($item->log_resource_id)->lockForUpdate()->firstOrFail();
            $at = self::when($data['returned_at'] ?? null, 'returned_at');
            if ($at->lt($item->handed_over_at)) {
                throw ValidationException::withMessages(['returned_at' => 'It comes back after it was handed over ('.Rentals::local($item->handed_over_at).').']);
            }
            $closing = null;
            if ($item->reading_measure !== null) {
                $value = $data['closing_reading'] ?? null;
                if (! is_numeric($value) || (float) $value < 0) {
                    throw ValidationException::withMessages(['closing_reading' => 'Give the '.self::unit($item->reading_measure).' reading on return.']);
                }
                $closing = round((float) $value, 2);
                $meterChanged = MeterEvent::query()->where('log_resource_id', $resource->id)->where('measure', $item->reading_measure)
                    ->whereBetween('occurred_at', [$item->handed_over_at, $at])->exists();
                if ($closing < (float) $item->opening_reading && ! $meterChanged) {
                    throw ValidationException::withMessages(['closing_reading' => "It is below the opening reading ({$item->opening_reading}). If the meter was replaced, reset or corrected, record that on the asset first."]);
                }
            }
            $condition = self::condition($data['condition'] ?? null);
            $entry = self::entry($data['entry_id'] ?? null);
            $item->forceFill([
                'returned_at' => $at, 'returned_by' => $by->id, 'closing_reading' => $closing, 'return_condition' => $condition,
                'return_note' => self::text($data['note'] ?? null), 'return_entry_id' => $entry, 'return_key' => $key,
            ])->save();
            if ($condition !== $resource->condition) {
                $resource->forceFill(['condition' => $condition])->save();
            }
            $damage = is_array($data['damage'] ?? null) ? $data['damage'] : null;
            $issue = $damage !== null && self::text($damage['title'] ?? null) !== null ? self::raise($agreement, $resource, $damage, $by) : null;
            $left = $agreement->items()->whereNull('returned_at')->count();
            if ($left === 0) {
                $agreement->forceFill(['status' => 'returned'])->save();
                Notifications::later(self::class, 'notifyReturned', [$agreement->id, $by->id]);
            }
            $agreement->forceFill(['revision' => $agreement->revision + 1])->save();
            $details = ['rental' => $agreement->reference, 'at' => Rentals::local($at), 'condition' => LogResource::CONDITIONS[$condition] ?? $condition,
                'reading' => $closing !== null ? "{$closing} ".self::unit($item->reading_measure) : null, 'issue' => $issue?->reference];
            Rentals::syncHolds($agreement, $by);
            AuditTrail::record('rental.returned', $agreement, $by, ['asset' => $resource->label(), ...$details]);
            AuditTrail::record('resource.rental_returned', $resource, $by, $details);

            return $item;
        });
    }

    /**
     * Damage or another problem noticed while on hire, linked to the agreement.
     *
     * @param  array<string, mixed>  $data
     */
    public static function reportIssue(RentalAgreement $agreement, RentalItem $item, array $data, User $by): LogException
    {
        abort_unless(self::hands(), 403, 'You do not report rental damage here.');
        if (! in_array($agreement->status, ['active', 'returned'], true)) {
            throw ValidationException::withMessages(['title' => 'Damage is reported once the asset is handed over.']);
        }
        if (self::text($data['title'] ?? null) === null) {
            throw ValidationException::withMessages(['title' => 'Say what is wrong.']);
        }
        $item = self::item($agreement, $item);

        return DB::transaction(fn () => self::raise($agreement, LogResource::query()->findOrFail($item->log_resource_id), $data, $by));
    }

    public static function verify(RentalAgreement $agreement, RentalItem $item, ?string $note, bool $override, User $by): RentalItem
    {
        abort_unless(self::closes(), 403, 'Only people who close rentals verify returns.');
        $note = self::text($note);

        return DB::transaction(function () use ($agreement, $item, $note, $override, $by) {
            $agreement = self::lock($agreement, ['active', 'returned'], 'Returns are verified while the agreement is open.');
            $item = self::item($agreement, $item);
            if ($item->returned_at === null) {
                throw ValidationException::withMessages(['item' => 'It has not been returned yet.']);
            }
            if ($item->verified_at !== null) {
                throw ValidationException::withMessages(['item' => 'This return was already verified.']);
            }
            $self = $item->returned_by === $by->id;
            if ($self && (! $override || $note === null)) {
                throw ValidationException::withMessages(['verification_note' => 'You recorded this return. Someone else verifies it, or override and say why.']);
            }
            $item->forceFill(['verified_at' => now(), 'verified_by' => $by->id, 'verification_note' => $note])->save();
            $agreement->forceFill(['revision' => $agreement->revision + 1])->save();
            AuditTrail::record('rental.return_verified', $agreement, $by, [
                'asset' => $item->resource()->firstOrFail()->label(), 'note' => $note, 'override' => $self ? 'verified by whoever recorded the return' : null,
            ]);

            return $item;
        });
    }

    /** Closes the agreement: no settlement step exists. */
    public static function close(RentalAgreement $agreement, ?string $note, User $by): RentalAgreement
    {
        abort_unless(self::closes(), 403, 'Only people who close rentals close them.');

        return DB::transaction(function () use ($agreement, $note, $by) {
            $agreement = self::lock($agreement, ['returned'], 'An agreement closes once every asset is returned.');
            $items = $agreement->items()->with('resource')->get();
            $unverified = $items->whereNull('verified_at')->count();
            if ($unverified > 0) {
                throw ValidationException::withMessages(['agreement' => "{$unverified} ".($unverified === 1 ? 'return is' : 'returns are').' not verified yet.']);
            }
            $note = self::text($note);
            $agreement->forceFill(['status' => 'closed', 'closed_by' => $by->id, 'closed_at' => now(), 'closing_note' => $note, 'revision' => $agreement->revision + 1])->save();
            Rentals::syncHolds($agreement, $by);
            $givenBack = [];
            if ($agreement->direction === 'inbound') {
                foreach ($items as $item) {
                    $resource = $item->resource;
                    $bookedAgain = RentalItem::query()->where('log_resource_id', $resource->id)->where('agreement_id', '!=', $agreement->id)
                        ->whereHas('agreement', fn ($q) => $q->whereIn('status', RentalAgreement::HOLDING))->exists();
                    if ($bookedAgain) {
                        continue;
                    }
                    $today = CarbonImmutable::now(Workspace::current()->timezone ?? 'UTC')->toDateString();
                    foreach (ResourceAssignment::query()->where('log_resource_id', $resource->id)->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>', $today))->get() as $assignment) {
                        $assignment->forceFill(['ends_on' => max($today, $assignment->starts_on->toDateString()), 'ended_at' => now(), 'ended_by' => $by->id])->save();
                    }
                    Lifecycle::returnToProvider($resource, "Returned to provider ({$agreement->reference})", $by);
                    if ($resource->operational_status !== 'inactive') {
                        Availability::change($resource, 'inactive', "Returned to provider ({$agreement->reference})", $by);
                    }
                    $givenBack[] = $resource->label();
                }
            }
            $open = LogException::query()->where('rental_agreement_id', $agreement->id)->whereIn('status', LogException::OPEN)->count();
            AuditTrail::record('rental.closed', $agreement, $by, ['note' => $note, 'returned_to_provider' => $givenBack ?: null, 'open_issues' => $open ?: null]);

            return $agreement;
        });
    }

    public static function notifyReturned(string $agreementId, ?string $actorId): void
    {
        $agreement = RentalAgreement::query()->with('party:id,name')->find($agreementId);
        if ($agreement === null) {
            return;
        }
        $to = array_unique(array_filter([...Notifications::holders(self::CLOSE), $agreement->responsible_id]));
        foreach ($to as $userId) {
            Notifications::tell((string) $userId, [
                'category' => 'rental', 'event' => 'rental.returned', 'title' => "{$agreement->reference}: returned, to verify",
                'body' => $agreement->party->name, 'subject_type' => 'rental', 'subject_id' => $agreement->id,
                'link' => "rentals/{$agreement->id}", 'dedupe' => "rental:{$agreement->id}:returned", 'email' => false,
            ], null, $actorId);
        }
    }

    /** @param  array<string, mixed>  $data  title, description, severity, restriction, category */
    private static function raise(RentalAgreement $agreement, LogResource $resource, array $data, User $by): LogException
    {
        return Exceptions::raiseOnAsset($resource, $data, $by, $agreement->id, $agreement->reference);
    }

    /** @param  list<string>  $allowed */
    private static function lock(RentalAgreement $agreement, array $allowed, string $message): RentalAgreement
    {
        $locked = RentalAgreement::query()->whereKey($agreement->id)->lockForUpdate()->firstOrFail();
        if (! in_array($locked->status, $allowed, true)) {
            throw ValidationException::withMessages(['agreement' => $message]);
        }

        return $locked;
    }

    private static function item(RentalAgreement $agreement, RentalItem $item): RentalItem
    {
        abort_unless($item->agreement_id === $agreement->id, 404);

        return RentalItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
    }

    private static function when(mixed $value, string $field): CarbonImmutable
    {
        if ($value === null || $value === '') {
            return CarbonImmutable::now();
        }
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $value) !== 1) {
            throw ValidationException::withMessages([$field => 'Give a date and time.']);
        }
        $at = CarbonImmutable::parse($value, Workspace::current()->timezone ?? 'UTC')->utc();
        if ($at->gt(CarbonImmutable::now()->addMinutes(5))) {
            throw ValidationException::withMessages([$field => 'Record it once it has happened.']);
        }

        return $at;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: string|null, 1: float|null}
     */
    private static function reading(array $data, string $field): array
    {
        $measure = is_string($data['reading_measure'] ?? null) && $data['reading_measure'] !== '' ? $data['reading_measure'] : null;
        if ($measure === null) {
            return [null, null];
        }
        if (! in_array($measure, MeterEvent::MEASURES, true)) {
            throw ValidationException::withMessages(['reading_measure' => 'Choose odometer or hour meter.']);
        }
        $value = $data[$field] ?? null;
        if (! is_numeric($value) || (float) $value < 0) {
            throw ValidationException::withMessages([$field => 'Give the '.self::unit($measure).' reading.']);
        }

        return [$measure, round((float) $value, 2)];
    }

    private static function condition(mixed $value): string
    {
        if (! is_string($value) || ! array_key_exists($value, LogResource::CONDITIONS)) {
            throw ValidationException::withMessages(['condition' => 'Say what condition it is in.']);
        }

        return $value;
    }

    private static function entry(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        if (! Access::entries()->where('status', '!=', 'draft')->whereKey($value)->exists()) {
            throw ValidationException::withMessages(['entry_id' => 'Choose a submitted inspection entry you can read.']);
        }

        return $value;
    }

    private static function unit(?string $measure): string
    {
        return $measure === 'hour_meter' ? 'hour meter' : 'odometer';
    }

    private static function text(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : mb_substr($value, 0, 2000);
    }
}
