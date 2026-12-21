<?php

namespace App\Finance;

use App\Models\Account;
use App\Models\Bill;
use App\Models\PaymentRequest;
use App\Models\PaymentRun;
use App\Models\Supplier;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Scheduled payment runs (RFQ 5.5.10). A run names a day and a "due by" date. On the day (the
 * daily job, or "raise now") it raises one supplier payment request per supplier for the bills
 * due by then, paid from the chosen account on the run's date. The requests are the ordinary
 * ones: reviewed and approved by others, held to the payment limits and budget control, and the
 * person who scheduled the run is their preparer, so they never approve them. A run moves no
 * money and posts nothing itself.
 *
 * Bills already on an open request, bills in another currency, and suppliers whose request is
 * refused (a limit, a duplicate, a locked month) are left out and listed on the run.
 */
class PaymentRuns
{
    public function __construct(
        private readonly PaymentRequests $requests,
        private readonly DocumentNumbers $numbers,
        private readonly Audit $audit,
    ) {}

    /**
     * @throws ValidationException
     */
    public function schedule(string $name, CarbonImmutable $runOn, CarbonImmutable $dueBy, Account $from, User $by): PaymentRun
    {
        if (! $from->isBank() || ! $from->active) {
            throw ValidationException::withMessages(['account_id' => 'Pay from an open bank or cash account.']);
        }
        if ($runOn->lessThan(CarbonImmutable::today())) {
            throw ValidationException::withMessages(['run_on' => 'A run cannot be scheduled in the past.']);
        }
        if (trim($name) === '') {
            throw ValidationException::withMessages(['name' => 'Name the run.']);
        }

        return DB::transaction(function () use ($name, $runOn, $dueBy, $from, $by) {
            $run = PaymentRun::query()->create([
                'number' => $this->numbers->next('payment_run', 'RUN', 4),
                'name' => mb_substr(trim($name), 0, 160),
                'run_on' => $runOn,
                'due_by' => $dueBy,
                'account_id' => $from->id,
                'status' => PaymentRun::SCHEDULED,
                'created_by' => $by->id,
            ]);
            $this->audit->record('payment_run.scheduled', $run, null, ['name' => $run->name, 'run_on' => $runOn->toDateString(), 'due_by' => $dueBy->toDateString(), 'account' => $from->code], $by);

            return $run;
        });
    }

    /**
     * @throws ValidationException when it has already been raised or cancelled
     */
    public function cancel(PaymentRun $run, User $by): PaymentRun
    {
        return DB::transaction(function () use ($run, $by) {
            $locked = $this->scheduled($run);
            if ($locked->created_by !== $by->id && ! $by->can('finance.approvals.configure')) {
                throw ValidationException::withMessages(['run' => 'Only the person who scheduled it cancels it.']);
            }
            $locked->forceFill(['status' => PaymentRun::CANCELLED, 'cancelled_by' => $by->id, 'cancelled_at' => now()])->save();
            $this->audit->record('payment_run.cancelled', $locked, ['status' => PaymentRun::SCHEDULED], ['status' => PaymentRun::CANCELLED], $by);

            return $locked;
        });
    }

    /**
     * Raises the run's requests now. Safe to repeat: once raised it is not raised again.
     *
     * @throws ValidationException when it is not scheduled
     */
    public function raise(PaymentRun $run, ?User $by = null): PaymentRun
    {
        return DB::transaction(function () use ($run, $by) {
            $locked = $this->scheduled($run);
            $preparer = $locked->creator;
            $from = $locked->account;
            $inOpenRequests = PaymentRequest::query()->whereIn('status', PaymentRequest::OPEN)->where('kind', PaymentRequest::SUPPLIER)->pluck('details')
                ->flatMap(fn ($details) => array_keys($details['allocations'] ?? []))->flip();

            $bills = Bill::query()->with('supplier')->whereColumn('paid_minor', '<', 'total_minor')
                ->whereRaw('coalesce(due_on, bill_date) <= ?', [$locked->due_by->toDateString()])
                ->orderBy('due_on')->get();
            $result = ['requests' => [], 'skipped' => []];
            foreach ($bills->groupBy('supplier_id') as $group) {
                /** @var Supplier $supplier */
                $supplier = $group->first()->supplier;
                $payable = $group->reject(fn (Bill $bill) => isset($inOpenRequests[$bill->id]) || $bill->currency !== null);
                if ($payable->isEmpty()) {
                    $result['skipped'][] = ['supplier' => $supplier->name, 'reason' => 'Its bills are already on a payment request or in another currency.'];

                    continue;
                }
                $allocations = $payable->mapWithKeys(fn (Bill $bill) => [$bill->id => $bill->outstanding()])->all();
                $amount = array_sum($allocations);

                try {
                    // Each supplier on its own savepoint: one refusal does not stop the run.
                    $request = DB::transaction(fn () => $this->requests->submit(PaymentRequest::SUPPLIER, $from, $amount, $locked->run_on, "Payment run {$locked->number}: {$locked->name}", $preparer, [
                        'supplier' => $supplier, 'allocations' => $allocations, 'reference' => $locked->number,
                    ]));
                    $result['requests'][] = ['number' => $request->number, 'supplier' => $supplier->name, 'amountMinor' => $amount];
                } catch (ValidationException $e) {
                    $result['skipped'][] = ['supplier' => $supplier->name, 'reason' => collect($e->errors())->flatten()->first() ?? 'Refused.'];
                }
            }

            $locked->forceFill(['status' => PaymentRun::RAISED, 'raised_at' => now(), 'result' => $result])->save();
            $this->audit->record('payment_run.raised', $locked, ['status' => PaymentRun::SCHEDULED], ['status' => PaymentRun::RAISED, 'requests' => count($result['requests']), 'skipped' => count($result['skipped'])], $by ?? $preparer);

            return $locked;
        });
    }

    /**
     * Raises every scheduled run whose day has come.
     *
     * @return int how many runs were raised
     */
    public function raiseDue(CarbonImmutable $today): int
    {
        $raised = 0;
        foreach (PaymentRun::query()->where('status', PaymentRun::SCHEDULED)->whereDate('run_on', '<=', $today)->orderBy('run_on')->get() as $run) {
            $this->raise($run);
            $raised++;
        }

        return $raised;
    }

    private function scheduled(PaymentRun $run): PaymentRun
    {
        $locked = PaymentRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
        if ($locked->status !== PaymentRun::SCHEDULED) {
            throw ValidationException::withMessages(['run' => "{$locked->number} is already {$locked->status}."]);
        }

        return $locked;
    }
}
