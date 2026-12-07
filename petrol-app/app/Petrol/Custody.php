<?php

namespace App\Petrol;

use App\Models\Attendant;
use App\Models\BankDeposit;
use App\Models\CashCount;
use App\Models\CashMovement;
use App\Models\CashTransfer;
use App\Models\FuelSale;
use App\Models\PaymentMethod;
use App\Models\Safe;
use App\Models\Shift;
use App\Models\ShiftException;
use App\Models\Station;
use App\Models\User;
use App\Support\DocumentNumbers;
use App\Support\Money;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Physical cash moving between an attendant, the shift drawer, a safe, and a bank.
 * A confirmed handover is not a sale. Pending cash stays with the sender.
 */
class Custody
{
    public function __construct(
        private readonly Cashbook $cash,
        private readonly Rates $rates,
        private readonly Audit $audit,
        private readonly DocumentNumbers $numbers,
        private readonly ShiftExceptions $exceptions,
    ) {}

    public function submitRemittance(Shift $shift, Attendant $attendant, string $cashierId, int $amount, ?string $currency, User $by, string $key, ?string $note, bool $settles = false): CashTransfer
    {
        if (! $shift->isOpen() || $attendant->user_id !== $by->id) {
            throw ValidationException::withMessages(['attendant' => 'The attendant on this shift submits their own cash.']);
        }
        if ($cashierId === $by->id) {
            throw ValidationException::withMessages(['cashier_id' => 'Someone else has to receive this cash.']);
        }

        $this->assertSettles($shift->branch_id, $currency, $settles);
        $transfer = $this->openTransfer($shift->branch_id, $shift->id, CashTransfer::REMITTANCE, CashTransfer::ATTENDANT, $attendant->id, CashTransfer::CASHIER_HOLDER, $cashierId, $amount, $currency, $by, $key, $note);
        if ($settles && $transfer->status === CashTransfer::PENDING && $transfer->settles_currency === null) {
            $transfer->forceFill(['settles_currency' => Money::currency()])->save();
        }

        return $transfer;
    }

    /** G14: only foreign cash settles, and only where the station has a rate for it. */
    private function assertSettles(string $branchId, ?string $currency, bool $settles): void
    {
        if (! $settles) {
            return;
        }
        $code = $this->currency($currency);
        if ($code === Money::currency()) {
            throw ValidationException::withMessages(['settles' => 'Cash in '.$code.' already counts toward '.$code.'.']);
        }
        if ($this->rates->optionalSnapshot($branchId, $code, 100)['reporting_minor'] === null) {
            throw ValidationException::withMessages(['settles' => 'There is no station rate for '.$code.'. Set one before settling in it.']);
        }
    }

    public function submitToSafe(Shift $shift, Safe $safe, int $amount, ?string $currency, User $by, string $key, ?string $note): CashTransfer
    {
        $this->openSafe($safe, $shift->branch_id);
        if ($safe->custodian_user_id === $by->id) {
            throw ValidationException::withMessages(['safe_id' => 'The safe custodian has to confirm this, not the person sending it.']);
        }

        return $this->openTransfer($shift->branch_id, $shift->id, CashTransfer::TO_SAFE, CashTransfer::CASHIER_HOLDER, $by->id, CashTransfer::SAFE, $safe->id, $amount, $currency, $by, $key, $note);
    }

    public function submitBetweenSafes(Safe $source, Safe $destination, int $amount, ?string $currency, User $by, string $key, ?string $note): CashTransfer
    {
        if ($source->branch_id !== $destination->branch_id || $source->id === $destination->id) {
            throw ValidationException::withMessages(['destination_safe_id' => 'Choose another safe at this station.']);
        }
        $this->openSafe($source, $source->branch_id);
        $this->openSafe($destination, $source->branch_id);

        return $this->openTransfer($source->branch_id, null, CashTransfer::BETWEEN_SAFES, CashTransfer::SAFE, $source->id, CashTransfer::SAFE, $destination->id, $amount, $currency, $by, $key, $note);
    }

    /**
     * The cashier on duty receives and counts an attendant's cash in one
     * step, for an attendant without a phone (audit 2026-12-07, G12). Marked
     * as recorded by the cashier; the attendant may acknowledge it on the
     * phone or sign the printed slip.
     */
    public function receiveForAttendant(Shift $shift, Attendant $attendant, int $amount, ?string $currency, User $by, string $key, ?string $note, bool $settles = false): CashTransfer
    {
        $this->assertSettles($shift->branch_id, $currency, $settles);
        if (! $shift->isOpen()) {
            throw ValidationException::withMessages(['attendant' => 'Open a shift first.']);
        }
        if ($attendant->user_id === $by->id) {
            throw ValidationException::withMessages(['attendant' => 'Hand in your own cash to the cashier.']);
        }
        if ($shift->cashier_user_id !== $by->id) {
            throw ValidationException::withMessages(['attendant' => 'Only the cashier on duty records a hand-in for an attendant. Take the desk first.']);
        }

        return DB::transaction(function () use ($shift, $attendant, $amount, $currency, $by, $key, $note, $settles) {
            $transfer = $this->openTransfer($shift->branch_id, $shift->id, CashTransfer::REMITTANCE, CashTransfer::ATTENDANT, $attendant->id, CashTransfer::CASHIER_HOLDER, $by->id, $amount, $currency, $by, $key, $note);
            if ($transfer->status !== CashTransfer::PENDING) {
                return $transfer;
            }
            $transfer->forceFill(['recorded_by_cashier' => true, 'settles_currency' => $settles ? Money::currency() : null])->save();

            return $this->confirm($transfer, $amount, $by, true);
        });
    }

    /** The attendant confirms on their phone a hand-in the cashier recorded for them. */
    public function acknowledge(CashTransfer $transfer, User $by): CashTransfer
    {
        $attendant = Attendant::query()->whereKey($transfer->source_id)->first();
        if (! $transfer->recorded_by_cashier || $attendant === null || $attendant->user_id !== $by->id) {
            throw ValidationException::withMessages(['transfer' => 'Only the attendant acknowledges a hand-in recorded for them.']);
        }
        if ($transfer->acknowledged_at === null) {
            $transfer->forceFill(['acknowledged_at' => now()])->save();
            $this->audit->record($by, 'cash.acknowledged', $transfer, null, ['acknowledged' => true], $transfer->branch_id);
        }

        return $transfer;
    }

    public function confirm(CashTransfer $transfer, int $counted, User $by, bool $recordedByReceiver = false): CashTransfer
    {
        return DB::transaction(function () use ($transfer, $counted, $by, $recordedByReceiver) {
            $locked = CashTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            if (in_array($locked->status, [CashTransfer::CONFIRMED, CashTransfer::DISPUTED], true)) {
                return $locked;
            }
            if ($locked->status !== CashTransfer::PENDING) {
                throw ValidationException::withMessages(['transfer' => 'This handover is '.$locked->status.'.']);
            }
            if ($locked->initiated_by === $by->id && ! ($recordedByReceiver && $locked->recorded_by_cashier)) {
                throw ValidationException::withMessages(['transfer' => 'The person who sent the cash cannot confirm it.']);
            }
            if ($locked->kind !== CashTransfer::ADJUSTMENT && $counted < 1) {
                throw ValidationException::withMessages(['counted' => 'Enter the amount you counted, or reject the handover.']);
            }
            if ($locked->kind === CashTransfer::ADJUSTMENT && $counted === 0) {
                throw ValidationException::withMessages(['counted' => 'An adjustment needs an amount.']);
            }
            if ($locked->kind === CashTransfer::ADJUSTMENT) {
                $counted = (int) $locked->declared_minor;
            }
            if (in_array($locked->destination_type, [CashTransfer::CASHIER_HOLDER, CashTransfer::PAYOUT, 'adjustment'], true) && $locked->destination_id !== $by->id) {
                throw ValidationException::withMessages(['transfer' => 'The named person confirms this handover.']);
            }
            if ($locked->destination_type === CashTransfer::SAFE) {
                $safe = Safe::query()->whereKey($locked->destination_id)->firstOrFail();
                if ($safe->custodian_user_id !== null && $safe->custodian_user_id !== $by->id) {
                    throw ValidationException::withMessages(['transfer' => 'The safe custodian confirms this handover.']);
                }
            }

            // Two outflows from the same safe or drawer at once must not both
            // pass the balance check: hold the source row first.
            if ($locked->source_type === CashTransfer::SAFE) {
                Safe::query()->whereKey($locked->source_id)->lockForUpdate()->firstOrFail();
            } elseif ($locked->shift_id !== null) {
                Shift::query()->whereKey($locked->shift_id)->lockForUpdate()->firstOrFail();
            }
            $this->guardSource($locked, $counted);
            $snapshot = $this->rates->optionalSnapshot($locked->branch_id, $this->currency($locked->currency), abs($counted));
            if ($counted < 0 && $snapshot['reporting_minor'] !== null) {
                $snapshot['reporting_minor'] = -$snapshot['reporting_minor'];
            }
            $status = $counted === (int) $locked->declared_minor ? CashTransfer::CONFIRMED : CashTransfer::DISPUTED;
            $locked->forceFill([
                'status' => $status,
                'counted_minor' => $counted,
                'fx_base' => $snapshot['fx_base'],
                'fx_quote' => $snapshot['fx_quote'],
                'fx_rate_minor' => $snapshot['fx_rate_minor'],
                'reporting_minor' => $snapshot['reporting_minor'],
                // G14: at the station rate snapshot taken now; nobody types a rate.
                'settles_minor' => $locked->settles_currency !== null ? $snapshot['reporting_minor'] : null,
                'confirmed_by' => $by->id,
                'confirmed_at' => now(),
            ])->save();
            if ($locked->settles_currency !== null && $locked->settles_minor === null) {
                throw ValidationException::withMessages(['counted' => 'There is no station rate to settle this cash at.']);
            }
            $this->postDrawer($locked, $counted, $by);
            $this->audit->record($by, 'cash.confirmed', $locked, ['status' => CashTransfer::PENDING], [
                'status' => $status,
                'declared_minor' => $locked->declared_minor,
                'counted_minor' => $counted,
            ], $locked->branch_id);
            if ($status === CashTransfer::DISPUTED) {
                $currency = $this->currency($locked->currency);
                $shift = $locked->shift_id === null ? null : Shift::query()->whereKey($locked->shift_id)->first();
                $this->exceptions->raise($locked->branch_id, $shift, 'cash_dispute', ShiftException::WARNING,
                    'Handover '.($locked->number ?? '').' was declared at '.Money::format((int) $locked->declared_minor, $currency)
                        .' and counted at '.Money::format($counted, $currency).' by the receiver.',
                    $by, 'cash_dispute:'.$locked->id, [
                        'source_type' => 'cash_transfer',
                        'source_id' => $locked->id,
                        'expected' => (int) $locked->declared_minor,
                        'actual' => $counted,
                        'unit' => $currency,
                    ]);
            }

            return $locked;
        });
    }

    /**
     * Undo a confirmed hand-in, drawer→safe, safe→safe or payout (audit
     * 2026-12-07, G13): the counted amount moves back to where it came
     * from, once; the original stays on record as reversed. Someone other
     * than the sender and the receiver decides it, and the holder must still
     * have the cash. A closed shift's drawer is not changed.
     */
    public function reverse(CashTransfer $transfer, User $by, string $reason): CashTransfer
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Say why the transfer is reversed.']);
        }

        return DB::transaction(function () use ($transfer, $by, $reason) {
            $locked = CashTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === CashTransfer::REVERSED) {
                return $locked;
            }
            $kinds = [CashTransfer::REMITTANCE, CashTransfer::TO_SAFE, CashTransfer::BETWEEN_SAFES, CashTransfer::PAYOUT];
            if (! in_array($locked->status, [CashTransfer::CONFIRMED, CashTransfer::DISPUTED], true) || ! in_array($locked->kind, $kinds, true)) {
                throw ValidationException::withMessages(['transfer' => 'Only a confirmed hand-in, safe transfer or payout can be reversed.']);
            }
            if (in_array($by->id, [$locked->initiated_by, $locked->confirmed_by], true)) {
                throw ValidationException::withMessages(['transfer' => 'Someone other than the sender and the receiver reverses it.']);
            }
            $amount = (int) $locked->counted_minor;
            $currency = $locked->currency;
            $drawerSide = $locked->shift_id !== null && ($locked->kind !== CashTransfer::PAYOUT || $locked->source_type === CashTransfer::CASHIER_HOLDER);
            if ($drawerSide) {
                $shift = Shift::query()->whereKey($locked->shift_id)->lockForUpdate()->firstOrFail();
                if (! in_array($shift->status, [Shift::OPEN, Shift::REJECTED], true)) {
                    throw ValidationException::withMessages(['transfer' => 'Shift '.$shift->number.' is closed: reopen it to reverse this, or record a correction on the open shift.']);
                }
            }
            // The holder the cash goes back from must still have it.
            $holder = match ($locked->kind) {
                CashTransfer::REMITTANCE => $this->cash->drawer((string) $locked->shift_id, $currency),
                CashTransfer::TO_SAFE, CashTransfer::BETWEEN_SAFES => $this->safeBalance(Safe::query()->whereKey($locked->destination_id)->lockForUpdate()->firstOrFail(), $currency),
                default => PHP_INT_MAX,
            };
            if ($holder < $amount) {
                throw ValidationException::withMessages(['transfer' => 'The receiver no longer holds '.Money::format($amount, $this->currency($currency)).' to give back.']);
            }

            $key = 'transfer:'.$locked->id.':reversed';
            $note = 'Reversed '.$locked->number.': '.$reason;
            match (true) {
                $locked->kind === CashTransfer::REMITTANCE => $this->cash->move($locked->branch_id, $locked->shift_id, CashMovement::REMITTANCE, -$amount, $by, $key, $note, [], $currency),
                $locked->kind === CashTransfer::TO_SAFE => $this->cash->move($locked->branch_id, $locked->shift_id, CashMovement::TO_SAFE, $amount, $by, $key, $note, [], $currency),
                $locked->kind === CashTransfer::PAYOUT && $drawerSide => $this->cash->move($locked->branch_id, $locked->shift_id, CashMovement::PAYOUT, $amount, $by, $key, $note, [], $currency),
                default => null,
            };
            $before = $locked->status;
            $locked->forceFill([
                'status' => CashTransfer::REVERSED,
                'reversed_by' => $by->id,
                'reversed_at' => now(),
                'reversal_reason' => mb_substr($reason, 0, 250),
            ])->save();
            $this->audit->record($by, 'cash.reversed', $locked, ['status' => $before], ['status' => CashTransfer::REVERSED, 'amount_minor' => $amount, 'reason' => $reason], $locked->branch_id);

            return $locked;
        });
    }

    /**
     * Undo a bank confirmation entered by mistake (G13): the deposit is in
     * transit again, to be confirmed or refused properly. Not by whoever
     * prepared or confirmed it.
     */
    public function reopenDeposit(BankDeposit $deposit, User $by, string $reason): BankDeposit
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Say why the confirmation is undone.']);
        }

        return DB::transaction(function () use ($deposit, $by, $reason) {
            $locked = BankDeposit::query()->whereKey($deposit->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== BankDeposit::CONFIRMED) {
                throw ValidationException::withMessages(['deposit' => 'Only a confirmed deposit can be reopened.']);
            }
            if (in_array($by->id, [$locked->prepared_by, $locked->confirmed_by], true)) {
                throw ValidationException::withMessages(['deposit' => 'Someone other than the preparer and the confirmer undoes it.']);
            }
            $before = ['status' => $locked->status, 'confirmed_amount_minor' => $locked->confirmed_amount_minor];
            $locked->forceFill([
                'status' => BankDeposit::SUBMITTED,
                'confirmed_amount_minor' => null,
                'confirmed_by' => null,
                'confirmed_at' => null,
                'reporting_minor' => null,
                'notes' => trim(($locked->notes ? $locked->notes.' ' : '').'Confirmation undone: '.$reason),
            ])->save();
            $this->audit->record($by, 'cash.deposit_reopened', $locked, $before, ['status' => BankDeposit::SUBMITTED, 'reason' => $reason], $locked->branch_id);

            return $locked;
        });
    }

    public function reject(CashTransfer $transfer, User $by, string $note): CashTransfer
    {
        return DB::transaction(function () use ($transfer, $by, $note) {
            $locked = CashTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === CashTransfer::REJECTED) {
                return $locked;
            }
            if ($locked->status !== CashTransfer::PENDING) {
                throw ValidationException::withMessages(['transfer' => 'This handover is already '.$locked->status.'.']);
            }
            if ($locked->initiated_by === $by->id) {
                throw ValidationException::withMessages(['transfer' => 'The person who sent the cash cannot reject it.']);
            }
            if (in_array($locked->destination_type, [CashTransfer::CASHIER_HOLDER, CashTransfer::PAYOUT, 'adjustment'], true) && $locked->destination_id !== $by->id) {
                throw ValidationException::withMessages(['transfer' => 'Only the person named on this handover can refuse it.']);
            }
            if ($locked->destination_type === CashTransfer::SAFE) {
                $safe = Safe::query()->whereKey($locked->destination_id)->first();
                if ($safe?->custodian_user_id !== null && $safe->custodian_user_id !== $by->id) {
                    throw ValidationException::withMessages(['transfer' => 'Only the safe custodian can refuse this handover.']);
                }
            }
            $locked->forceFill([
                'status' => CashTransfer::REJECTED,
                'confirmed_by' => $by->id,
                'confirmed_at' => now(),
                'notes' => trim($note) === '' ? $locked->notes : trim($note),
            ])->save();
            $this->audit->record($by, 'cash.rejected', $locked, ['status' => CashTransfer::PENDING], ['status' => CashTransfer::REJECTED], $locked->branch_id);

            return $locked;
        });
    }

    public function prepareDeposit(Safe $safe, string $bankReference, int $amount, ?string $currency, string $depositOn, ?string $slip, User $by, string $key, ?string $bankName = null): BankDeposit
    {
        $this->openSafe($safe, $safe->branch_id);

        return DB::transaction(function () use ($safe, $bankReference, $amount, $currency, $depositOn, $slip, $by, $key, $bankName) {
            $existing = BankDeposit::query()->where('idempotency_key', $key)->first();
            if ($existing !== null) {
                return $existing;
            }
            if ($amount < 1) {
                throw ValidationException::withMessages(['amount' => 'Enter an amount.']);
            }

            $deposit = BankDeposit::query()->create([
                'branch_id' => $safe->branch_id,
                'safe_id' => $safe->id,
                'number' => $this->numbers->next('bank_deposit', 'BD'),
                'bank_reference' => trim($bankReference),
                'bank_name' => $bankName !== null && trim($bankName) !== '' ? trim($bankName) : null,
                'currency' => $this->storedCurrency($currency),
                'amount_minor' => $amount,
                'deposit_on' => $depositOn,
                'status' => BankDeposit::PREPARED,
                'slip_reference' => $slip,
                'idempotency_key' => $key,
                'prepared_by' => $by->id,
            ]);
            $this->audit->record($by, 'cash.deposit_prepared', $deposit, null, ['amount_minor' => $amount], $safe->branch_id);

            return $deposit;
        });
    }

    public function submitDeposit(BankDeposit $deposit, User $by): BankDeposit
    {
        return DB::transaction(function () use ($deposit, $by) {
            $locked = BankDeposit::query()->whereKey($deposit->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === BankDeposit::SUBMITTED) {
                return $locked;
            }
            if ($locked->status !== BankDeposit::PREPARED) {
                throw ValidationException::withMessages(['deposit' => 'Only a prepared deposit can leave the safe.']);
            }
            $safe = Safe::query()->whereKey($locked->safe_id)->lockForUpdate()->firstOrFail();
            if ($this->safeBalance($safe, $locked->currency) < (int) $locked->amount_minor) {
                throw ValidationException::withMessages(['amount' => 'The safe does not hold that much in this currency.']);
            }
            $locked->forceFill(['status' => BankDeposit::SUBMITTED, 'submitted_at' => now()])->save();
            $this->audit->record($by, 'cash.deposit_submitted', $locked, ['status' => BankDeposit::PREPARED], ['status' => BankDeposit::SUBMITTED], $locked->branch_id);

            return $locked;
        });
    }

    public function confirmDeposit(BankDeposit $deposit, User $by, ?int $confirmedAmount = null): BankDeposit
    {
        return DB::transaction(function () use ($deposit, $by, $confirmedAmount) {
            $locked = BankDeposit::query()->whereKey($deposit->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === BankDeposit::CONFIRMED) {
                return $locked;
            }
            if ($locked->status !== BankDeposit::SUBMITTED) {
                throw ValidationException::withMessages(['deposit' => 'The deposit has not left the safe.']);
            }
            if ($locked->prepared_by === $by->id) {
                throw ValidationException::withMessages(['deposit' => 'Someone else confirms the bank took the cash.']);
            }
            $confirmedAmount ??= (int) $locked->amount_minor;
            if ($confirmedAmount < 1 || $confirmedAmount > (int) $locked->amount_minor) {
                throw ValidationException::withMessages(['confirmed' => 'The bank amount cannot exceed the cash that left the safe.']);
            }
            $snapshot = $this->rates->optionalSnapshot($locked->branch_id, $this->currency($locked->currency), $confirmedAmount);
            $locked->forceFill([
                'status' => BankDeposit::CONFIRMED,
                'confirmed_amount_minor' => $confirmedAmount,
                'confirmed_by' => $by->id,
                'confirmed_at' => now(),
                'fx_base' => $snapshot['fx_base'],
                'fx_quote' => $snapshot['fx_quote'],
                'fx_rate_minor' => $snapshot['fx_rate_minor'],
                'reporting_minor' => $snapshot['reporting_minor'],
            ])->save();
            $this->audit->record($by, 'cash.deposit_confirmed', $locked, ['status' => BankDeposit::SUBMITTED, 'amount_minor' => $locked->amount_minor], [
                'status' => BankDeposit::CONFIRMED,
                'confirmed_amount_minor' => $confirmedAmount,
            ], $locked->branch_id);
            if ($confirmedAmount < (int) $locked->amount_minor) {
                // Cash left the safe and less reached the bank. The deposit
                // stays as confirmed; the gap is a separate open record.
                $currency = $this->currency($locked->currency);
                $this->exceptions->raise($locked->branch_id, null, 'bank_shortfall', ShiftException::CRITICAL,
                    'Deposit '.$locked->bank_reference.': '.Money::format((int) $locked->amount_minor, $currency).' left the safe, the bank confirmed '
                        .Money::format($confirmedAmount, $currency).'.',
                    $by, 'bank_shortfall:'.$locked->id, [
                        'source_type' => 'bank_deposit',
                        'source_id' => $locked->id,
                        'expected' => (int) $locked->amount_minor,
                        'actual' => $confirmedAmount,
                        'unit' => $currency,
                    ]);
            }

            return $locked;
        });
    }

    public function rejectDeposit(BankDeposit $deposit, User $by, string $note): BankDeposit
    {
        return DB::transaction(function () use ($deposit, $by, $note) {
            $locked = BankDeposit::query()->whereKey($deposit->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === BankDeposit::REJECTED) {
                return $locked;
            }
            if (! in_array($locked->status, [BankDeposit::PREPARED, BankDeposit::SUBMITTED], true)) {
                throw ValidationException::withMessages(['deposit' => 'This deposit is '.$locked->status.'.']);
            }
            if ($locked->status === BankDeposit::SUBMITTED && $locked->prepared_by === $by->id) {
                throw ValidationException::withMessages(['deposit' => 'Someone else decides on a deposit you took to the bank.']);
            }
            // Refused after it left the safe (G7): the cash is somewhere
            // between the bank and the safe until the custodian counts it back.
            $travelling = $locked->status === BankDeposit::SUBMITTED;
            $locked->forceFill([
                'status' => BankDeposit::REJECTED,
                'confirmed_by' => $by->id,
                'notes' => trim($note),
                'return_pending' => $travelling,
            ])->save();
            $this->audit->record($by, 'cash.deposit_rejected', $locked, null, ['status' => BankDeposit::REJECTED, 'return_pending' => $travelling], $locked->branch_id);

            return $locked;
        });
    }

    /**
     * The safe custodian counts the cash of a refused deposit back into the
     * safe. Less than left raises a critical `deposit_not_returned`.
     */
    public function confirmReturn(BankDeposit $deposit, int $counted, User $by): BankDeposit
    {
        return DB::transaction(function () use ($deposit, $counted, $by) {
            $locked = BankDeposit::query()->whereKey($deposit->id)->lockForUpdate()->firstOrFail();
            if ($locked->returned_at !== null) {
                return $locked;
            }
            if ($locked->status !== BankDeposit::REJECTED || ! $locked->return_pending) {
                throw ValidationException::withMessages(['deposit' => 'Only a refused deposit on its way back is counted into the safe.']);
            }
            $safe = Safe::query()->whereKey($locked->safe_id)->firstOrFail();
            if ($safe->custodian_user_id !== null ? $safe->custodian_user_id !== $by->id : $locked->prepared_by === $by->id) {
                throw ValidationException::withMessages(['deposit' => 'The safe custodian counts the returned cash.']);
            }
            $amount = (int) $locked->amount_minor;
            if ($counted < 0 || $counted > $amount) {
                throw ValidationException::withMessages(['counted' => 'Count what came back: no more than the deposit.']);
            }
            $locked->forceFill(['return_pending' => false, 'returned_minor' => $counted, 'returned_by' => $by->id, 'returned_at' => now()])->save();
            $this->audit->record($by, 'cash.deposit_returned', $locked, ['return_pending' => true], ['returned_minor' => $counted], $locked->branch_id);
            if ($counted < $amount) {
                $currency = $this->currency($locked->currency);
                $this->exceptions->raise($locked->branch_id, null, 'deposit_not_returned', ShiftException::CRITICAL,
                    'Refused deposit '.$locked->bank_reference.': '.Money::format($amount, $currency).' left the safe, '
                        .Money::format($counted, $currency).' came back.',
                    $by, 'deposit_not_returned:'.$locked->id, [
                        'source_type' => 'bank_deposit',
                        'source_id' => $locked->id,
                        'expected' => $amount,
                        'actual' => $counted,
                        'unit' => $currency,
                    ]);
            }

            return $locked;
        });
    }

    public function submitPayout(Shift $shift, string $approverId, int $amount, ?string $currency, User $by, string $key, ?string $note, ?Safe $safe = null): CashTransfer
    {
        if (! $shift->isOpen() || $approverId === $by->id) {
            throw ValidationException::withMessages(['approver_id' => 'Another person authorises cash leaving the station.']);
        }
        if ($safe !== null) {
            $this->openSafe($safe, $shift->branch_id);

            return $this->openTransfer($shift->branch_id, null, CashTransfer::PAYOUT, CashTransfer::SAFE, $safe->id, CashTransfer::PAYOUT, $approverId, $amount, $currency, $by, $key, $note);
        }

        return $this->openTransfer($shift->branch_id, $shift->id, CashTransfer::PAYOUT, CashTransfer::CASHIER_HOLDER, $by->id, CashTransfer::PAYOUT, $approverId, $amount, $currency, $by, $key, $note);
    }

    public function submitAdjustment(Shift $shift, string $approverId, int $signedAmount, ?string $currency, User $by, string $key, ?string $note): CashTransfer
    {
        if (! $shift->isOpen() || $approverId === $by->id || $signedAmount === 0) {
            throw ValidationException::withMessages(['approver_id' => 'Another person approves a drawer adjustment.']);
        }

        return $this->openTransfer($shift->branch_id, $shift->id, CashTransfer::ADJUSTMENT, CashTransfer::CASHIER_HOLDER, $by->id, 'adjustment', $approverId, $signedAmount, $currency, $by, $key, $note);
    }

    public function count(string $branchId, string $holderType, string $holderId, ?string $shiftId, ?string $currency, int $counted, User $by): CashCount
    {
        $expected = match ($holderType) {
            CashTransfer::ATTENDANT => $this->attendantHeld((string) $shiftId, $holderId, $currency),
            CashTransfer::SAFE => $this->safeBalance(Safe::query()->whereKey($holderId)->where('branch_id', $branchId)->firstOrFail(), $currency),
            default => $shiftId === null ? 0 : $this->cash->drawer($shiftId, $currency),
        };
        $row = CashCount::query()->create([
            'branch_id' => $branchId,
            'holder_type' => $holderType,
            'holder_id' => $holderId,
            'shift_id' => $shiftId,
            'currency' => $this->storedCurrency($currency),
            'expected_minor' => $expected,
            'counted_minor' => $counted,
            'difference_minor' => $counted - $expected,
            'counted_by' => $by->id,
            'counted_at' => now(),
        ]);
        $this->audit->record($by, 'cash.counted', $row, null, [
            'expected_minor' => $expected,
            'counted_minor' => $counted,
        ], $branchId);

        return $row;
    }

    public function attendantHeld(string $shiftId, string $attendantId, ?string $currency): int
    {
        $wanted = $this->currency($currency);
        $sales = 0;
        $posted = FuelSale::query()
            ->with('payments')
            ->where('shift_id', $shiftId)
            ->where('attendant_id', $attendantId)
            ->where('collected_by', 'attendant')
            ->where('status', FuelSale::POSTED)
            ->get();
        foreach ($posted as $sale) {
            $saleCurrency = $this->currency($sale->currency);
            foreach ($sale->payments as $payment) {
                $paymentCurrency = $this->currency($payment->currency ?: $saleCurrency);
                if ($payment->kind === PaymentMethod::CASH && $paymentCurrency === $wanted) {
                    $sales += (int) $payment->amount_minor;
                }
            }
        }

        $shift = Shift::query()->whereKey($shiftId)->first();
        if ($shift !== null) {
            $sales += app(MeteredCash::class)->forAttendant($shift, $attendantId)[$wanted] ?? 0;
        }

        // G14: a hand-in that settles across currencies counts toward the
        // currency it settles, at its rate, not toward its own.
        $books = Money::currency();
        $out = (int) CashTransfer::query()
            ->where('shift_id', $shiftId)
            ->where('source_type', CashTransfer::ATTENDANT)
            ->where('source_id', $attendantId)
            ->whereIn('status', [CashTransfer::CONFIRMED, CashTransfer::DISPUTED])
            ->get()
            ->filter(fn (CashTransfer $row) => $row->countsToward($books) === $wanted)
            ->sum(fn (CashTransfer $row) => $row->countsFor());

        return $sales - $out;
    }

    public function attendantPending(string $shiftId, string $attendantId, ?string $currency): int
    {
        $wanted = $this->currency($currency);

        return (int) CashTransfer::query()
            ->where('shift_id', $shiftId)
            ->where('source_type', CashTransfer::ATTENDANT)
            ->where('source_id', $attendantId)
            ->where('status', CashTransfer::PENDING)
            ->get()
            ->filter(fn (CashTransfer $row) => $this->currency($row->currency) === $wanted)
            ->sum('declared_minor');
    }

    public function safeBalance(Safe $safe, ?string $currency): int
    {
        $wanted = $this->currency($currency);
        $in = $this->safeSide($safe->id, 'destination', $wanted);
        $out = $this->safeSide($safe->id, 'source', $wanted);
        // Gone: at the bank, on the way, or refused and not (all) back yet.
        $left = (int) BankDeposit::query()
            ->where('safe_id', $safe->id)
            ->where(fn ($query) => $query->whereIn('status', [BankDeposit::SUBMITTED, BankDeposit::CONFIRMED])
                ->orWhere(fn ($refused) => $refused->where('status', BankDeposit::REJECTED)->where(fn ($q) => $q->where('return_pending', true)->orWhereNotNull('returned_at'))))
            ->get()
            ->filter(fn (BankDeposit $row) => $this->currency($row->currency) === $wanted)
            ->sum(fn (BankDeposit $row) => (int) $row->amount_minor - (int) ($row->returned_minor ?? 0));

        return $in - $out - $left;
    }

    private function openTransfer(string $branchId, ?string $shiftId, string $kind, string $sourceType, string $sourceId, string $destinationType, ?string $destinationId, int $amount, ?string $currency, User $by, string $key, ?string $note): CashTransfer
    {
        return DB::transaction(function () use ($branchId, $shiftId, $kind, $sourceType, $sourceId, $destinationType, $destinationId, $amount, $currency, $by, $key, $note) {
            $existing = CashTransfer::query()->where('idempotency_key', $key)->first();
            if ($existing !== null) {
                return $existing;
            }
            if ($amount === 0 || ($kind !== CashTransfer::ADJUSTMENT && $amount < 1)) {
                throw ValidationException::withMessages(['amount' => 'Enter an amount.']);
            }
            app(Currencies::class)->assertAccepted($branchId, $currency);

            $transfer = CashTransfer::query()->create([
                'branch_id' => $branchId,
                'number' => $this->numbers->next('cash_transfer', 'CT'),
                'kind' => $kind,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'destination_type' => $destinationType,
                'destination_id' => $destinationId,
                'shift_id' => $shiftId,
                'currency' => $this->storedCurrency($currency),
                'declared_minor' => $amount,
                'status' => CashTransfer::PENDING,
                'idempotency_key' => $key,
                'initiated_by' => $by->id,
                'notes' => $note,
            ]);
            $this->audit->record($by, 'cash.submitted', $transfer, null, ['declared_minor' => $amount, 'kind' => $kind], $branchId);

            return $transfer;
        });
    }

    private function guardSource(CashTransfer $transfer, int $counted): void
    {
        if ($transfer->source_type === 'adjustment') {
            return;
        }
        // At a bills-only station the attendant's cash is known from the
        // meter only at a closing reading: take what they hand in now.
        if ($transfer->source_type === CashTransfer::ATTENDANT && Station::billsOnlyAt($transfer->branch_id)) {
            return;
        }
        $held = match ($transfer->source_type) {
            CashTransfer::ATTENDANT => $this->attendantHeld((string) $transfer->shift_id, $transfer->source_id, $transfer->currency),
            CashTransfer::SAFE => $this->safeBalance(Safe::query()->whereKey($transfer->source_id)->firstOrFail(), $transfer->currency),
            default => $transfer->shift_id === null ? 0 : $this->cash->drawer($transfer->shift_id, $transfer->currency),
        };
        $needed = $transfer->kind === CashTransfer::ADJUSTMENT ? max(0, -$counted) : $counted;
        // G14: foreign cash that settles is checked against what the attendant owes in the settled currency.
        if ($transfer->source_type === CashTransfer::ATTENDANT && $transfer->settles_currency !== null) {
            $held = $this->attendantHeld((string) $transfer->shift_id, $transfer->source_id, $transfer->settles_currency);
            $needed = $this->rates->optionalSnapshot($transfer->branch_id, $this->currency($transfer->currency), $counted)['reporting_minor'] ?? PHP_INT_MAX;
        }
        if ($needed > $held) {
            throw ValidationException::withMessages(['counted' => 'That is more than this custodian holds in that currency.']);
        }
    }

    private function postDrawer(CashTransfer $transfer, int $counted, User $by): void
    {
        if ($transfer->shift_id === null) {
            return;
        }
        // G8: a closed shift's drawer is final. A transfer still waiting
        // when it closed cannot change it afterwards.
        $status = Shift::query()->whereKey($transfer->shift_id)->value('status');
        if (! in_array($status, [Shift::OPEN, Shift::REJECTED], true)) {
            throw ValidationException::withMessages(['transfer' => 'Shift closed: this transfer can no longer change its drawer. Reject it and record it on the open shift.']);
        }
        $currency = $transfer->currency;
        if ($transfer->kind === CashTransfer::REMITTANCE) {
            $this->cash->move($transfer->branch_id, $transfer->shift_id, CashMovement::REMITTANCE, $counted, $by, 'transfer:'.$transfer->id.':in', $transfer->number, [], $currency);
        }
        if ($transfer->kind === CashTransfer::TO_SAFE || ($transfer->kind === CashTransfer::PAYOUT && $transfer->source_type === CashTransfer::CASHIER_HOLDER)) {
            $kind = $transfer->kind === CashTransfer::PAYOUT ? CashMovement::PAYOUT : CashMovement::TO_SAFE;
            $this->cash->move($transfer->branch_id, $transfer->shift_id, $kind, -$counted, $by, 'transfer:'.$transfer->id.':out', $transfer->number, [], $currency);
        }
        if ($transfer->kind === CashTransfer::ADJUSTMENT) {
            $this->cash->move($transfer->branch_id, $transfer->shift_id, CashMovement::ADJUSTMENT, $counted, $by, 'transfer:'.$transfer->id.':adjustment', $transfer->number, [], $currency);
        }
    }

    /**
     * @return EloquentCollection<int, CashTransfer>
     */
    private function settled(string $shiftId, string $sourceType, string $sourceId, string $wanted): EloquentCollection
    {
        return CashTransfer::query()
            ->where('shift_id', $shiftId)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->whereIn('status', [CashTransfer::CONFIRMED, CashTransfer::DISPUTED])
            ->get()
            ->filter(fn (CashTransfer $row) => $this->currency($row->currency) === $wanted);
    }

    private function safeSide(string $safeId, string $side, string $wanted): int
    {
        $column = $side === 'destination' ? 'destination_id' : 'source_id';
        $type = $side === 'destination' ? 'destination_type' : 'source_type';

        return (int) CashTransfer::query()
            ->where($type, CashTransfer::SAFE)
            ->where($column, $safeId)
            ->whereIn('status', [CashTransfer::CONFIRMED, CashTransfer::DISPUTED])
            ->get()
            ->filter(fn (CashTransfer $row) => $this->currency($row->currency) === $wanted)
            ->sum('counted_minor');
    }

    private function openSafe(Safe $safe, string $branchId): void
    {
        if ($safe->branch_id !== $branchId || $safe->status !== Safe::OPEN) {
            throw ValidationException::withMessages(['safe_id' => 'Choose an open safe at this station.']);
        }
    }

    private function currency(?string $currency): string
    {
        $currency = strtoupper((string) $currency);

        return $currency === '' ? Money::currency() : $currency;
    }

    private function storedCurrency(?string $currency): ?string
    {
        $currency = $this->currency($currency);

        return $currency === Money::currency() ? null : $currency;
    }
}
