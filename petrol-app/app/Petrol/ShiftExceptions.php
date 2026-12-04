<?php

namespace App\Petrol;

use App\Models\Attendant;
use App\Models\Shift;
use App\Models\ShiftException;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The register of differences: fuel against meters, meters against the
 * previous closing, tanks against the book, cash against the count,
 * deliveries against what the supplier declared, refused phone sales.
 *
 * An exception describes a difference to explain. It never says who is to
 * blame: "confirmed" is a person's decision, recorded at resolution.
 * Exceptions stay after a shift closes. A shift that closes with one still
 * open is approved but unreconciled until the last one is settled.
 */
class ShiftExceptions
{
    public function __construct(private readonly Audit $audit) {}

    /**
     * The older entry point (manual exceptions and handovers).
     */
    public function open(Shift $shift, ?string $assignmentId, ?string $handoverId, string $type, string $description, string $severity, User $by, ?string $sourceType = null, ?string $sourceId = null): ShiftException
    {
        if ($sourceId !== null) {
            $existing = ShiftException::query()
                ->where('shift_id', $shift->id)
                ->where('type', $type)
                ->where('source_id', $sourceId)
                ->whereIn('status', ShiftException::UNRESOLVED)
                ->first();
            if ($existing !== null) {
                return $existing;
            }
        }
        $row = ShiftException::query()->create([
            'branch_id' => $shift->branch_id,
            'shift_id' => $shift->id,
            'assignment_id' => $assignmentId,
            'handover_id' => $handoverId,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'type' => $type,
            'description' => mb_substr(trim($description), 0, 250),
            'severity' => $severity,
            'status' => ShiftException::OPEN,
            'created_by' => $by->id,
            'detected_at' => now(),
        ]);
        $this->audit->record($by, 'exception.opened', $row, null, ['type' => $type, 'severity' => $severity], $shift->branch_id);
        $this->settle($shift->id, $by);

        return $row;
    }

    /**
     * A difference the system found. The same underlying issue (same
     * dedupe key) is one exception: new figures update it, and a settled
     * one whose figures changed opens again.
     *
     * @param  array{expected?: ?int, actual?: ?int, unit?: ?string, source_type?: ?string, source_id?: ?string, attendant_id?: ?string, assignment_id?: ?string, nozzle_id?: ?string, tank_id?: ?string, evidence?: array<string, mixed>}  $facts
     */
    public function raise(string $branchId, ?Shift $shift, string $type, string $severity, string $description, User $by, string $dedupeKey, array $facts = []): ShiftException
    {
        $expected = $facts['expected'] ?? null;
        $actual = $facts['actual'] ?? null;
        $values = [
            'expected_value' => $expected,
            'actual_value' => $actual,
            'difference_value' => $expected === null || $actual === null ? null : $actual - $expected,
            'unit' => $facts['unit'] ?? null,
            'description' => mb_substr(trim($description), 0, 250),
            'severity' => $severity,
            'evidence' => $facts['evidence'] ?? null,
        ];

        $row = DB::transaction(function () use ($branchId, $shift, $type, $by, $dedupeKey, $facts, $values) {
            $existing = ShiftException::query()->where('dedupe_key', $dedupeKey)->lockForUpdate()->first();
            if ($existing === null) {
                try {
                    return DB::transaction(fn () => $this->create($branchId, $shift, $type, $by, $dedupeKey, $facts, $values));
                } catch (UniqueConstraintViolationException) {
                    $existing = ShiftException::query()->where('dedupe_key', $dedupeKey)->lockForUpdate()->firstOrFail();
                }
            }

            if ($existing->difference_value === $values['difference_value'] && $existing->severity === $values['severity']) {
                return $existing;
            }

            $before = ['status' => $existing->status, 'difference_value' => $existing->difference_value];
            $reopen = ! in_array($existing->status, ShiftException::UNRESOLVED, true);
            $existing->forceFill($values + ($reopen ? [
                'status' => ShiftException::OPEN,
                'resolution' => 'Opened again: the figures changed after it was settled.',
                'resolved_by' => null,
                'resolved_at' => null,
                'closed_by' => null,
                'closed_at' => null,
                'approved_by' => null,
                'approved_at' => null,
            ] : []))->save();
            $this->audit->record($by, 'exception.updated', $existing, $before, [
                'status' => $existing->status,
                'difference_value' => $existing->difference_value,
            ], $existing->branch_id);

            return $existing;
        });

        $this->settle($row->shift_id, $by);

        return $row;
    }

    public function review(ShiftException $exception, User $by): ShiftException
    {
        return $this->move($exception, $by, [ShiftException::OPEN], ShiftException::UNDER_REVIEW, 'exception.reviewed', [
            'reviewer_id' => $by->id,
        ]);
    }

    public function resolve(ShiftException $exception, User $by, string $resolution): ShiftException
    {
        $resolution = trim($resolution);
        if ($resolution === '') {
            throw ValidationException::withMessages(['resolution' => 'Say how this was resolved.']);
        }
        $this->independent($exception, $by);

        return $this->move($exception, $by, ShiftException::UNRESOLVED, ShiftException::RESOLVED, 'exception.resolved', [
            'resolution' => $resolution,
            'resolved_by' => $by->id,
            'resolved_at' => now(),
        ]);
    }

    /**
     * The difference is real and accepted as it stands (evaporation inside
     * a known pattern, a meter fault that was repaired). The figures stay.
     */
    public function approveVariance(ShiftException $exception, User $by, string $note): ShiftException
    {
        $note = trim($note);
        if ($note === '') {
            throw ValidationException::withMessages(['resolution' => 'Say why this difference is accepted.']);
        }
        $this->independent($exception, $by, strict: true);

        return $this->move($exception, $by, ShiftException::UNRESOLVED, ShiftException::APPROVED_VARIANCE, 'exception.variance_approved', [
            'resolution' => $note,
            'approved_by' => $by->id,
            'approved_at' => now(),
        ]);
    }

    public function close(ShiftException $exception, User $by): ShiftException
    {
        return $this->move($exception, $by, [ShiftException::RESOLVED], ShiftException::CLOSED, 'exception.closed', [
            'closed_by' => $by->id,
            'closed_at' => now(),
        ]);
    }

    public function reopen(ShiftException $exception, User $by, string $reason): ShiftException
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Give a reason.']);
        }

        return $this->move($exception, $by, [ShiftException::RESOLVED, ShiftException::CLOSED, ShiftException::APPROVED_VARIANCE], ShiftException::OPEN, 'exception.reopened', [
            'resolution' => $reason,
            'resolved_by' => null,
            'resolved_at' => null,
            'closed_by' => null,
            'closed_at' => null,
            'approved_by' => null,
            'approved_at' => null,
        ]);
    }

    /**
     * An approved shift is reconciled when nothing on it is still open.
     * Shifts not yet approved are left alone: approval sets the status.
     */
    public function settle(?string $shiftId, User $by): void
    {
        if ($shiftId === null) {
            return;
        }
        $shift = Shift::query()->whereKey($shiftId)->first();
        if ($shift === null || ! $shift->isApproved()) {
            return;
        }
        $status = $this->unresolvedOn($shift->id) > 0 ? Shift::UNRECONCILED : Shift::RECONCILED;
        if ($shift->reconciliation_status === $status) {
            return;
        }
        $before = $shift->reconciliation_status;
        $shift->forceFill([
            'reconciliation_status' => $status,
            'reconciled_at' => $status === Shift::RECONCILED ? now() : null,
        ])->save();
        $this->audit->record($by, 'shift.'.$status, $shift, ['reconciliation_status' => $before], ['reconciliation_status' => $status], $shift->branch_id);
    }

    public function unresolvedOn(string $shiftId): int
    {
        return ShiftException::query()->where('shift_id', $shiftId)->whereIn('status', ShiftException::UNRESOLVED)->count();
    }

    /**
     * @param  array<string, mixed>  $facts
     * @param  array<string, mixed>  $values
     */
    private function create(string $branchId, ?Shift $shift, string $type, User $by, string $dedupeKey, array $facts, array $values): ShiftException
    {
        $row = ShiftException::query()->create($values + [
            'branch_id' => $branchId,
            'shift_id' => $shift?->id,
            'assignment_id' => $facts['assignment_id'] ?? null,
            'attendant_id' => $facts['attendant_id'] ?? null,
            'nozzle_id' => $facts['nozzle_id'] ?? null,
            'tank_id' => $facts['tank_id'] ?? null,
            'source_type' => $facts['source_type'] ?? null,
            'source_id' => $facts['source_id'] ?? null,
            'type' => $type,
            'status' => ShiftException::OPEN,
            'created_by' => $by->id,
            'dedupe_key' => $dedupeKey,
            'detected_at' => now(),
        ]);
        $this->audit->record($by, 'exception.opened', $row, null, [
            'type' => $type,
            'severity' => $row->severity,
            'difference_value' => $row->difference_value,
            'unit' => $row->unit,
        ], $branchId);

        return $row;
    }

    /**
     * A difference the system found is settled by someone other than the
     * person whose action produced it. Accepting a variance also excludes
     * the attendant it concerns and the person who submitted the shift.
     */
    private function independent(ShiftException $exception, User $by, bool $strict = false): void
    {
        if ($exception->dedupe_key === null && ! $strict) {
            return;
        }
        $involved = [$exception->created_by];
        if ($strict) {
            if ($exception->shift_id !== null) {
                $involved[] = Shift::query()->whereKey($exception->shift_id)->value('submitted_by');
            }
            if ($exception->attendant_id !== null) {
                $involved[] = Attendant::query()->whereKey($exception->attendant_id)->value('user_id');
            }
        }
        if (in_array($by->id, array_filter($involved), true)) {
            throw ValidationException::withMessages(['exception' => 'Someone not involved in this difference has to settle it.']);
        }
    }

    /**
     * @param  list<string>  $from
     * @param  array<string, mixed>  $extra
     */
    private function move(ShiftException $exception, User $by, array $from, string $to, string $action, array $extra): ShiftException
    {
        $row = DB::transaction(function () use ($exception, $by, $from, $to, $action, $extra) {
            $locked = ShiftException::query()->whereKey($exception->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, $from, true)) {
                throw ValidationException::withMessages(['exception' => 'This exception is '.str_replace('_', ' ', $locked->status).'.']);
            }
            $before = $locked->status;
            $locked->forceFill(['status' => $to] + $extra)->save();
            $this->audit->record($by, $action, $locked, ['status' => $before], ['status' => $to] + $extra, $locked->branch_id);

            return $locked;
        });
        $this->settle($row->shift_id, $by);

        return $row;
    }
}
