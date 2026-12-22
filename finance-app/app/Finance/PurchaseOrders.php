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
 * shortcut: one expense account per order, books currency only; no foreign-currency orders or account per line.
 * An order has lines (quantity x unit price) or only a total. Orders from Procurement stay read-only.
 */
class PurchaseOrders
{
    public const SOURCE = 'finance';

    public function __construct(private readonly DocumentNumbers $numbers, private readonly Audit $audit) {}

    /**
     * With $lines (description, quantity_milli, unit_minor) the total is their sum and $totalMinor is ignored.
     *
     * @param  list<array{description: string, quantity_milli: int, unit_minor: int}>  $lines
     */
    public function create(Supplier $supplier, Account $account, CarbonImmutable $date, int $totalMinor, string $description, bool $threeWay, User $by, array $lines = []): PurchaseOrder
    {
        $priced = [];
        foreach ($lines as $index => $line) {
            $amount = $line['quantity_milli'] * $line['unit_minor'];
            if ($line['quantity_milli'] <= 0 || $line['unit_minor'] <= 0 || ! is_int($amount) || trim($line['description']) === '') {
                throw ValidationException::withMessages(["lines.{$index}" => 'Each line needs a description, a quantity and a price above nothing.']);
            }
            $priced[] = $line + ['amount_minor' => intdiv($amount + 500, 1000)];
        }
        if ($priced !== []) {
            $totalMinor = array_sum(array_column($priced, 'amount_minor'));
        }
        if ($totalMinor <= 0) {
            throw ValidationException::withMessages(['total' => 'An order is for more than nothing.']);
        }

        return DB::transaction(function () use ($supplier, $account, $date, $totalMinor, $description, $threeWay, $by, $priced) {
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
            foreach ($priced as $position => $line) {
                $order->lines()->create($line + ['position' => $position + 1]);
            }
            $this->audit->record('purchase_order.created', $order, null, ['number' => $order->number, 'supplier' => $supplier->name, 'total_minor' => $totalMinor, 'three_way' => $threeWay, 'lines' => count($priced)], $by);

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
    public function receive(PurchaseOrder $order, int $amountMinor, User $by, ?string $reference = null, ?CarbonImmutable $on = null): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $amountMinor, $by, $reference, $on) {
            $locked = $this->lock($order);
            if ($locked->status !== PurchaseOrder::APPROVED) {
                throw ValidationException::withMessages(['amount' => "{$locked->number} is not an approved order."]);
            }
            if ($locked->lines()->exists()) {
                throw ValidationException::withMessages(['amount' => "{$locked->number} has lines: record what was received on each line."]);
            }
            if ($amountMinor <= 0 || $locked->received_minor + $amountMinor > $locked->total_minor) {
                throw ValidationException::withMessages(['amount' => 'Received must be more than nothing and not more than the order.']);
            }
            $locked->forceFill(['received_minor' => $locked->received_minor + $amountMinor])->save();
            $this->recordReceipt($locked, $amountMinor, null, $reference, $on, $by);
            $this->audit->record('purchase_order.received', $locked, null, ['number' => $locked->number, 'amount_minor' => $amountMinor, 'received_minor' => $locked->received_minor], $by);

            return $locked;
        });
    }

    /**
     * Confirms quantities received on lines (thousandths, by line id); the order's received amount is
     * what the lines received are worth.
     *
     * @param  array<string, int>  $received
     *
     * @throws ValidationException
     */
    public function receiveLines(PurchaseOrder $order, array $received, User $by, ?string $reference = null, ?CarbonImmutable $on = null): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $received, $by, $reference, $on) {
            $locked = $this->lock($order);
            if ($locked->status !== PurchaseOrder::APPROVED) {
                throw ValidationException::withMessages(['quantities' => "{$locked->number} is not an approved order."]);
            }
            $lines = $locked->lines()->lockForUpdate()->get()->keyBy('id');
            $received = array_filter($received, fn (int $milli) => $milli !== 0);
            if ($received === []) {
                throw ValidationException::withMessages(['quantities' => 'Enter a quantity received on at least one line.']);
            }
            foreach ($received as $lineId => $milli) {
                $line = $lines[$lineId] ?? throw ValidationException::withMessages(['quantities' => 'That line is not on this order.']);
                if ($milli < 0 || $line->received_milli + $milli > $line->quantity_milli) {
                    throw ValidationException::withMessages(['quantities' => "More than is left to receive on \"{$line->description}\"."]);
                }
                $line->forceFill(['received_milli' => $line->received_milli + $milli])->save();
            }
            $before = $locked->received_minor;
            $locked->forceFill(['received_minor' => $lines->sum(fn ($line) => $line->valueOf($line->received_milli))])->save();
            $this->recordReceipt($locked, $locked->received_minor - $before, $received, $reference, $on, $by);
            $this->audit->record('purchase_order.received', $locked, null, ['number' => $locked->number, 'lines' => $received, 'received_minor' => $locked->received_minor], $by);

            return $locked;
        });
    }

    /** @param  array<string, int>|null  $lines */
    private function recordReceipt(PurchaseOrder $order, int $amountMinor, ?array $lines, ?string $reference, ?CarbonImmutable $on, User $by): void
    {
        $order->receipts()->create([
            'reference' => $reference === null || trim($reference) === '' ? null : trim($reference),
            'received_on' => $on ?? CarbonImmutable::today(),
            'amount_minor' => $amountMinor,
            'lines' => $lines,
            'received_by' => $by->id,
        ]);
    }

    /** "2.5" as thousandths; null when it is not a quantity. */
    public static function quantityMilli(string $quantity): ?int
    {
        return preg_match('/^\d{1,9}(\.\d{1,3})?$/', $quantity) === 1 ? (int) round((float) $quantity * 1000) : null;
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
