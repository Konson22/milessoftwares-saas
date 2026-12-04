<?php

namespace App\Petrol;

use App\Models\Device;
use App\Models\OfflineRejection;
use App\Models\Shift;
use App\Models\ShiftException;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * What the station knows about phones: the last time each one called in,
 * how many items it said it still held, how far its clock was off, and
 * every submission the station refused. A refused or let-go sale stays on
 * record for a manager even after the phone forgets it.
 */
class OfflineRecords
{
    /** A phone clock further off than this is worth a look. */
    public const CLOCK_SKEW_SECONDS = 600;

    public function __construct(
        private readonly ShiftExceptions $exceptions,
        private readonly Audit $audit,
    ) {}

    public function seen(Request $request, User $member, string $branchId): ?Device
    {
        $deviceId = $this->deviceId($request);
        if ($deviceId === null) {
            return null;
        }
        $skew = null;
        $claimed = $request->header('X-Device-Time');
        if (is_string($claimed) && $claimed !== '') {
            try {
                $skew = CarbonImmutable::parse($claimed)->utc()->diffInSeconds(CarbonImmutable::now(), false);
                $skew = (int) -$skew;
            } catch (\Throwable) {
                $skew = null;
            }
        }
        $values = [
            'app_version' => mb_substr((string) $request->header('X-App-Version', ''), 0, 32) ?: null,
            'pending_count' => max(0, (int) $request->header('X-Pending-Count', '0')),
            'clock_skew_seconds' => $skew,
            'last_seen_at' => now(),
        ];
        $keys = ['branch_id' => $branchId, 'user_id' => $member->id, 'device_id' => $deviceId];
        try {
            $device = Device::query()->updateOrCreate($keys, $values);
        } catch (UniqueConstraintViolationException) {
            $device = Device::query()->where($keys)->firstOrFail();
            $device->forceFill($values)->save();
        }
        if ($skew !== null && abs($skew) > self::CLOCK_SKEW_SECONDS) {
            $this->exceptions->raise($branchId, $this->openShift($branchId), 'device_clock', ShiftException::WARNING,
                'A phone used by '.$member->name.' has a clock '.$this->minutes($skew).' the station. Times it records are checked against the station clock.',
                $member, 'device_clock:'.$device->id.':'.now()->format('Y-m-d'), [
                    'source_type' => 'device',
                    'source_id' => $device->id,
                    'expected' => 0,
                    'actual' => $skew,
                    'unit' => 's',
                ]);
        }

        return $device;
    }

    /**
     * The station said no. Kept once per submission id; another attempt
     * counts up. A refused sale opens an exception: fuel may have left the
     * nozzle without a sale on the books.
     *
     * @param  array<string, mixed>  $payload
     */
    public function refused(Request $request, string $submissionId, string $kind, array $payload, string $error, User $member, string $branchId, ?CarbonImmutable $occurredAt = null): OfflineRejection
    {
        $rejection = DB::transaction(function () use ($request, $submissionId, $kind, $payload, $error, $member, $branchId) {
            $existing = OfflineRejection::query()->where('submission_id', $submissionId)->lockForUpdate()->first();
            if ($existing !== null) {
                $existing->forceFill([
                    'attempts' => $existing->attempts + 1,
                    'error' => mb_substr($error, 0, 250),
                    'status' => $existing->status === OfflineRejection::DISMISSED ? OfflineRejection::DISMISSED : OfflineRejection::REFUSED,
                ])->save();

                return $existing;
            }

            return OfflineRejection::query()->create([
                'branch_id' => $branchId,
                'user_id' => $member->id,
                'submission_id' => $submissionId,
                'kind' => $kind,
                'payload' => $payload,
                'error' => mb_substr($error, 0, 250),
                'attempts' => 1,
                'device_id' => $this->deviceId($request),
                'device_time' => $this->time($payload['occurred_at'] ?? null),
                'received_at' => now(),
                'status' => OfflineRejection::REFUSED,
            ]);
        });
        Device::query()->where('branch_id', $branchId)->where('user_id', $member->id)->where('device_id', $this->deviceId($request))->increment('refused_count');

        if ($kind === 'sale.record' && $rejection->exception_id === null) {
            $shift = $occurredAt === null ? $this->openShift($branchId) : $this->shiftAt($branchId, $occurredAt);
            $litres = is_scalar($payload['litres'] ?? null) ? ' ('.$payload['litres'].' L)' : '';
            $exception = $this->exceptions->raise($branchId, $shift, 'offline_refused', ShiftException::CRITICAL,
                'A sale from a phone'.$litres.' was refused by the station: '.$error,
                $member, 'offline_refused:'.$rejection->id, [
                    'source_type' => 'offline_rejection',
                    'source_id' => $rejection->id,
                    'evidence' => array_filter([
                        'submission_id' => $submissionId,
                        'occurred_at' => $occurredAt?->toIso8601String(),
                        'nozzle_id' => is_scalar($payload['nozzle_id'] ?? null) ? $payload['nozzle_id'] : null,
                        'attendant_id' => is_scalar($payload['attendant_id'] ?? null) ? $payload['attendant_id'] : null,
                    ]),
                ]);
            $rejection->forceFill(['exception_id' => $exception->id])->save();
        }

        return $rejection;
    }

    /**
     * A later attempt went through: the refusal is history, not an open item.
     */
    public function applied(string $submissionId): void
    {
        OfflineRejection::query()->where('submission_id', $submissionId)->whereIn('status', OfflineRejection::OPEN)->update([
            'status' => OfflineRejection::APPLIED,
            'updated_at' => now(),
        ]);
    }

    /**
     * The person on the phone lets an item go. The phone may forget it; the
     * station does not. An item the station never saw is recorded now.
     *
     * @param  array<string, mixed>  $payload
     */
    public function dismissed(Request $request, string $submissionId, string $kind, array $payload, string $reason, User $member, string $branchId): OfflineRejection
    {
        $rejection = OfflineRejection::query()->where('submission_id', $submissionId)->first()
            ?? $this->refused($request, $submissionId, $kind, $payload, 'Let go on the phone before the station accepted it.', $member, $branchId, $this->time($payload['occurred_at'] ?? null));
        if ($rejection->user_id !== $member->id) {
            abort(409, 'This submission belongs to someone else.');
        }
        if ($rejection->status === OfflineRejection::APPLIED) {
            return $rejection;
        }
        $rejection->forceFill([
            'status' => OfflineRejection::DISMISSED,
            'dismissed_by' => $member->id,
            'dismissed_at' => now(),
            'dismiss_reason' => mb_substr($reason, 0, 250),
        ])->save();
        $this->audit->record($member, 'offline.dismissed', $rejection, null, [
            'kind' => $rejection->kind,
            'reason' => $reason,
        ], $branchId);

        return $rejection;
    }

    private function deviceId(Request $request): ?string
    {
        $id = $request->header('X-Device-Id');

        return is_string($id) && preg_match('/^[A-Za-z0-9._-]{8,64}$/', $id) === 1 ? $id : null;
    }

    private function time(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    private function openShift(string $branchId): ?Shift
    {
        return Shift::query()->where('branch_id', $branchId)->where('status', Shift::OPEN)->first();
    }

    /**
     * The shift that was running at a moment, open or closed since.
     */
    private function shiftAt(string $branchId, CarbonImmutable $at): ?Shift
    {
        return Shift::query()
            ->where('branch_id', $branchId)
            ->where('opened_at', '<=', $at)
            ->orderByDesc('opened_at')
            ->first();
    }

    private function minutes(int $seconds): string
    {
        return intdiv(abs($seconds), 60).' min '.($seconds > 0 ? 'ahead of' : 'behind');
    }
}
