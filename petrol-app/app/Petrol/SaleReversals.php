<?php

namespace App\Petrol;

use App\Models\FuelSale;
use App\Models\PaymentMethod;
use App\Models\SalePayment;
use App\Models\SaleReversal;
use App\Models\Shift;
use App\Models\ShiftException;
use App\Models\Station;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cancelling a sale is a request and a decision by two different people.
 * The request records what happened to the fuel; the decision applies it
 * once. The original sale is never edited beyond its status: price,
 * currency, payments and the rate snapshot stay as they were sold.
 *
 * Whether stock comes back depends on the fuel, not on the money:
 *  - not dispensed, duplicate: the meter never moved, stock is restored;
 *  - fuel returned: it went back into the tank, stock is restored, and the
 *    meter litres stay accounted for at the nozzle;
 *  - refund, correction: the fuel is gone, stock stays down and Finance is
 *    told the cost became a stock loss.
 */
class SaleReversals
{
    public function __construct(
        private readonly Sales $sales,
        private readonly ShiftExceptions $exceptions,
        private readonly Audit $audit,
    ) {}

    public function request(FuelSale $sale, string $type, string $reason, User $by): SaleReversal
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Give a reason.']);
        }
        if (! in_array($type, SaleReversal::TYPES, true)) {
            throw ValidationException::withMessages(['type' => 'Say what happened to the fuel.']);
        }

        try {
            return DB::transaction(function () use ($sale, $type, $reason, $by) {
                $locked = FuelSale::query()->whereKey($sale->id)->lockForUpdate()->firstOrFail();
                if (! $locked->isPosted()) {
                    throw ValidationException::withMessages(['reason' => 'This sale is already voided.']);
                }
                if ($locked->isMetered()) {
                    throw ValidationException::withMessages(['reason' => 'A metered sale follows the meter readings. Correct the reading instead; the sale is posted again.']);
                }
                $shift = Shift::query()->whereKey($locked->shift_id)->firstOrFail();
                if ($shift->isApproved()) {
                    throw ValidationException::withMessages(['reason' => 'An approved shift cannot be changed. Record the difference as an exception instead.']);
                }
                $live = SaleReversal::query()->where('fuel_sale_id', $locked->id)->whereIn('status', [SaleReversal::PENDING, SaleReversal::APPROVED])->first();
                if ($live !== null) {
                    throw ValidationException::withMessages(['reason' => 'A cancellation of this sale is already '.$live->status.'.']);
                }
                $nonCredit = $locked->payments()->get()->filter(fn (SalePayment $payment) => $payment->kind !== PaymentMethod::CREDIT);
                if ($nonCredit->count() > 1) {
                    throw ValidationException::withMessages(['reason' => 'A sale paid by more than one non-credit method cannot be voided here. Finance can refund only one method.']);
                }

                $reversal = SaleReversal::query()->create([
                    'branch_id' => $locked->branch_id,
                    'fuel_sale_id' => $locked->id,
                    'shift_id' => $locked->shift_id,
                    'type' => $type,
                    'reason' => mb_substr($reason, 0, 250),
                    'restores_stock' => in_array($type, SaleReversal::RESTORING, true),
                    'status' => SaleReversal::PENDING,
                    'requested_by' => $by->id,
                    'requested_at' => now(),
                ]);
                $this->audit->record($by, 'sale.reversal.requested', $reversal, null, [
                    'sale' => $locked->number,
                    'type' => $type,
                    'reason' => $reason,
                ], $locked->branch_id);
                $this->watchPattern($shift, $by);

                return $reversal;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['reason' => 'A cancellation of this sale is already waiting.']);
        }
    }

    public function approve(SaleReversal $reversal, User $by, ?string $note = null): SaleReversal
    {
        return DB::transaction(function () use ($reversal, $by, $note) {
            $locked = SaleReversal::query()->whereKey($reversal->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === SaleReversal::APPROVED) {
                return $locked;
            }
            if ($locked->status !== SaleReversal::PENDING) {
                throw ValidationException::withMessages(['reversal' => 'This cancellation was already decided.']);
            }
            $sale = FuelSale::query()->whereKey($locked->fuel_sale_id)->firstOrFail();
            $this->independent($locked, $sale, $by);

            $this->sales->void($sale, $by, $locked->reason, $locked->restores_stock, $locked->id);
            $locked->forceFill([
                'status' => SaleReversal::APPROVED,
                'decided_by' => $by->id,
                'decided_at' => now(),
                'decision_note' => $this->note($note),
            ])->save();
            $this->audit->record($by, 'sale.reversal.approved', $locked, ['status' => SaleReversal::PENDING], [
                'status' => SaleReversal::APPROVED,
                'restores_stock' => $locked->restores_stock,
            ], $locked->branch_id);

            return $locked;
        });
    }

    public function reject(SaleReversal $reversal, User $by, string $note): SaleReversal
    {
        $note = trim($note);
        if ($note === '') {
            throw ValidationException::withMessages(['decision_note' => 'Say why the sale stands.']);
        }

        return DB::transaction(function () use ($reversal, $by, $note) {
            $locked = SaleReversal::query()->whereKey($reversal->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== SaleReversal::PENDING) {
                throw ValidationException::withMessages(['reversal' => 'This cancellation was already decided.']);
            }
            $sale = FuelSale::query()->whereKey($locked->fuel_sale_id)->firstOrFail();
            $this->independent($locked, $sale, $by);
            $locked->forceFill([
                'status' => SaleReversal::REJECTED,
                'decided_by' => $by->id,
                'decided_at' => now(),
                'decision_note' => $this->note($note),
            ])->save();
            $this->audit->record($by, 'sale.reversal.rejected', $locked, ['status' => SaleReversal::PENDING], [
                'status' => SaleReversal::REJECTED,
                'note' => $note,
            ], $locked->branch_id);

            return $locked;
        });
    }

    public function pendingOn(string $shiftId): int
    {
        return SaleReversal::query()->where('shift_id', $shiftId)->where('status', SaleReversal::PENDING)->count();
    }

    private function independent(SaleReversal $reversal, FuelSale $sale, User $by): void
    {
        if ($reversal->requested_by === $by->id) {
            throw ValidationException::withMessages(['reversal' => 'Someone else has to decide a cancellation you asked for.']);
        }
        if ($sale->sold_by === $by->id) {
            throw ValidationException::withMessages(['reversal' => 'Someone else has to decide on cancelling a sale you recorded.']);
        }
    }

    /**
     * Many cancellations on one shift is worth a look. It says nothing about
     * any person: the reviewer decides what it means.
     */
    private function watchPattern(Shift $shift, User $by): void
    {
        $limit = Station::query()->where('branch_id', $shift->branch_id)->first()?->tolerances()->reversalsPerShift()
            ?? Tolerances::from(null)->reversalsPerShift();
        $count = SaleReversal::query()->where('shift_id', $shift->id)->count();
        if ($limit === 0 || $count <= $limit) {
            return;
        }
        $this->exceptions->raise($shift->branch_id, $shift, 'reversal_pattern', ShiftException::WARNING,
            $count.' sale cancellations requested on shift '.$shift->number.' (station limit '.$limit.').',
            $by, 'reversal_pattern:'.$shift->id, [
                'source_type' => 'shift',
                'source_id' => $shift->id,
                'expected' => $limit,
                'actual' => $count,
                'unit' => 'count',
            ]);
    }

    private function note(?string $note): ?string
    {
        $note = trim((string) $note);

        return $note === '' ? null : mb_substr($note, 0, 250);
    }
}
