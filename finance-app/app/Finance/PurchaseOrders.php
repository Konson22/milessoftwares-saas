<?php

namespace App\Finance;

use App\Models\Account;
use App\Models\Bill;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderCommitment;
use App\Models\Supplier;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Purchase orders raised in Finance (RFQ 5.13.05, 5.5.15). One person prepares, a different person
 * approves; approval holds the order as a commitment against the budget (the same record Miles
 * Procurement's orders use). A bill is then matched to it: its supplier and total must fit what is
 * left on the order, and for a three-way order only what has been confirmed received. Matching
 * changes no journal: the bill was already posted and approved on its own.
 *
 * shortcut: one total and one expense account per order, books currency only; no order lines,
 * partial deliveries by line, or foreign-currency orders. Orders from Procurement stay read-only.
 */
class PurchaseOrders
{
    public const SOURCE = 'finance';

    public function __construct(private readonly DocumentNumbers $numbers, private readonly Audit $audit) {}

    public function create(Supplier $supplier, Account $account, CarbonImmutable $date, int $totalMinor, string $description, bool $threeWay, User $by): PurchaseOrder
    {
        if ($totalMinor <= 0) {
            throw ValidationException::withMessages(['total' => 'An order is for more than nothing.']);
        }

        return DB::transaction(function () use ($supplier, $account, $date, $totalMinor, $description, $threeWay, $by) {
            $order = PurchaseOrder::query()->create([
                'number' => $this->numbers->next('purchase_order', 'PO'),
                'supplier_id' => $supplier->id,
                'account_id' => $account->id,
                'order_date' => $date,
                'description' => trim($description),
                'total_minor' => $totalMinor,
                'three_way' => $threeWay,
                'status' => PurchaseOrder::PENDING,
                'prepared_by' => $by->id,
            ]);
            $this->audit->record('purchase_order.created', $order, null, ['number' => $order->number, 'supplier' => $supplier->name, 'total_minor' => $totalMinor, 'three_way' => $threeWay], $by);

            return $order;
        });
    }

    /**
     * @throws ValidationException
     */
    public function approve(PurchaseOrder $order, User $by): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $by) {
            $locked = $this->lock($order);
            if ($locked->status !== PurchaseOrder::PENDING) {
                throw ValidationException::withMessages(['order' => "{$locked->number} is not waiting for approval."]);
            }
            if ($locked->prepared_by === $by->id) {
                throw ValidationException::withMessages(['order' => 'Someone else has to approve an order you prepared.']);
            }

            $commitment = PurchaseOrderCommitment::query()->create([
                'source_app' => self::SOURCE,
                'source_order_id' => $locked->id,
                'number' => $locked->number,
                'revision' => 1,
                'supplier_name' => $locked->supplier->name,
                'account_id' => $locked->account_id,
                'issued_on' => $locked->order_date,
                'total_minor' => $locked->total_minor,
                'billed_minor' => 0,
                'status' => PurchaseOrderCommitment::OPEN,
            ]);
            $locked->forceFill(['status' => PurchaseOrder::APPROVED, 'approved_by' => $by->id, 'approved_at' => now(), 'commitment_id' => $commitment->id])->save();
            $this->audit->record('purchase_order.approved', $locked, null, ['number' => $locked->number, 'total_minor' => $locked->total_minor], $by);

            return $locked;
        });
    }

    /**
     * Cancels an order nothing has been billed against, and releases its commitment.
     *
     * @throws ValidationException
     */
    public function cancel(PurchaseOrder $order, string $reason, User $by): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $reason, $by) {
            $locked = $this->lock($order);
            if ($locked->status === PurchaseOrder::CANCELLED) {
                throw ValidationException::withMessages(['reason' => "{$locked->number} is already cancelled."]);
            }
            $commitment = $locked->commitment_id === null ? null : PurchaseOrderCommitment::query()->whereKey($locked->commitment_id)->lockForUpdate()->first();
            if ($commitment !== null && $commitment->billed_minor > 0) {
                throw ValidationException::withMessages(['reason' => "Bills are already matched to {$locked->number}."]);
            }
            $commitment?->forceFill(['status' => PurchaseOrderCommitment::RELEASED, 'released_reason' => 'cancelled', 'released_on' => now()->toDateString()])->save();
            $locked->forceFill(['status' => PurchaseOrder::CANCELLED, 'cancelled_reason' => trim($reason)])->save();
            $this->audit->record('purchase_order.cancelled', $locked, null, ['number' => $locked->number, 'reason' => trim($reason)], $by);

            return $locked;
        });
    }

    /**
     * Confirms goods or services received, up to the order's total.
     *
     * @throws ValidationException
     */
    public function receive(PurchaseOrder $order, int $amountMinor, User $by): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $amountMinor, $by) {
            $locked = $this->lock($order);
            if ($locked->status !== PurchaseOrder::APPROVED) {
                throw ValidationException::withMessages(['amount' => "{$locked->number} is not an approved order."]);
            }
            if ($amountMinor <= 0 || $locked->received_minor + $amountMinor > $locked->total_minor) {
                throw ValidationException::withMessages(['amount' => 'Received must be more than nothing and not more than the order.']);
            }
            $locked->forceFill(['received_minor' => $locked->received_minor + $amountMinor])->save();
            $this->audit->record('purchase_order.received', $locked, null, ['number' => $locked->number, 'amount_minor' => $amountMinor, 'received_minor' => $locked->received_minor], $by);

            return $locked;
        });
    }

    /**
     * Sets a bill against the order (two-way: supplier and amount; three-way: also received).
     *
     * @throws ValidationException
     */
    public function match(PurchaseOrder $order, Bill $bill, User $by): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $bill, $by) {
            $locked = $this->lock($order);
            $commitment = $locked->commitment_id === null ? null : PurchaseOrderCommitment::query()->whereKey($locked->commitment_id)->lockForUpdate()->first();
            $bill = Bill::query()->whereKey($bill->id)->lockForUpdate()->firstOrFail();
            $fail = fn (string $message) => throw ValidationException::withMessages(['bill_id' => $message]);

            if ($locked->status !== PurchaseOrder::APPROVED || $commitment === null || $commitment->status !== PurchaseOrderCommitment::OPEN) {
                $fail("{$locked->number} is not open for bills.");
            }
            if ($bill->purchase_order_commitment_id !== null) {
                $fail("Bill {$bill->number} is already matched to an order.");
            }
            if ($bill->supplier_id !== $locked->supplier_id) {
                $fail("Bill {$bill->number} is from another supplier than {$locked->number}.");
            }
            if ($bill->currency !== null) {
                $fail('Only bills in the books\' currency are matched to an order.');
            }
            if ($bill->total_minor > $commitment->total_minor - $commitment->billed_minor) {
                $fail("Bill {$bill->number} is more than is left on {$locked->number}.");
            }
            if ($locked->three_way && $commitment->billed_minor + $bill->total_minor > $locked->received_minor) {
                $fail("{$locked->number} is a three-way order: only what has been received can be billed.");
            }

            $bill->forceFill(['purchase_order_commitment_id' => $commitment->id])->save();
            $commitment->forceFill(['billed_minor' => $commitment->billed_minor + $bill->total_minor])->save();
            $this->audit->record('purchase_order.bill_matched', $locked, null, ['number' => $locked->number, 'bill' => $bill->number, 'amount_minor' => $bill->total_minor, 'billed_minor' => $commitment->billed_minor], $by);

            return $locked;
        });
    }

    private function lock(PurchaseOrder $order): PurchaseOrder
    {
        return PurchaseOrder::query()->with('supplier')->whereKey($order->id)->lockForUpdate()->firstOrFail();
    }
}
