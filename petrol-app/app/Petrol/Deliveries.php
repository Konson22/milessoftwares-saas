<?php

namespace App\Petrol;

use App\Models\FuelProduct;
use App\Models\FuelReceipt;
use App\Models\PurchaseLine;
use App\Models\PurchaseOrder;
use App\Models\Shift;
use App\Models\ShiftException;
use App\Models\Station;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Tank;
use App\Models\User;
use App\Support\BusinessDate;
use App\Support\DocumentNumbers;
use App\Support\Money;
use App\Support\Volume;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Miles\PlatformClient\Events\Outbox;

/**
 * The one way fuel enters a tank from a supplier. A delivery stays pending
 * until a second person accepts a quantity: expected (order), declared
 * (supplier), dip before, dip after, sales during unloading, received,
 * accepted. Sales during unloading are subtracted from the expected dip,
 * using the stock movements the sales already posted. Meters are not
 * deducted again. Stock and the supplier bill are posted once, at approval.
 *
 * When the tank cannot be measured the delivery can still be completed,
 * with a reason; it opens an exception and its approval needs a note.
 */
class Deliveries
{
    public function __construct(
        private readonly TankLedger $tanks,
        private readonly Rates $rates,
        private readonly Outbox $outbox,
        private readonly Audit $audit,
        private readonly DocumentNumbers $numbers,
        private readonly ShiftExceptions $exceptions,
    ) {}

    /**
     * @param  array{tank_id: string, declared: string, before: string, unit_cost: string, currency: ?string, tanker: ?string, driver: ?string, supplier_reference: ?string, purchase_line_id: ?string, idempotency_key: ?string, delivery_note?: ?string, before_depth_mm?: ?int}  $input
     */
    public function start(string $branchId, Supplier $supplier, array $input, User $by): FuelReceipt
    {
        $key = $input['idempotency_key'];
        if ($key !== null) {
            $existing = FuelReceipt::query()->where('idempotency_key', $key)->first();
            if ($existing !== null) {
                return $existing;
            }
        }

        return DB::transaction(function () use ($branchId, $supplier, $input, $by, $key) {
            $tank = $this->tank($branchId, $input['tank_id']);
            $tank = Tank::query()->whereKey($tank->id)->lockForUpdate()->firstOrFail();
            if (FuelReceipt::query()->where('tank_id', $tank->id)->where('status', FuelReceipt::PENDING)->exists()) {
                throw ValidationException::withMessages(['tank_id' => 'This tank already has a delivery that is not approved.']);
            }
            $line = $this->line($branchId, $supplier, $tank, $input['purchase_line_id']);
            $reference = $input['supplier_reference'];
            if ($reference !== null && FuelReceipt::query()->where('supplier_id', $supplier->id)->where('supplier_reference', $reference)->where('status', '!=', FuelReceipt::REJECTED)->exists()) {
                throw ValidationException::withMessages(['supplier_reference' => 'That delivery reference is already recorded.']);
            }
            try {
                $declared = Volume::toMilli($input['declared']);
                $before = Volume::toMilli($input['before']);
                $currency = strtoupper((string) ($input['currency'] ?? Money::currency()));
                $unitCost = Money::toMinor($input['unit_cost'], $currency);
            } catch (\InvalidArgumentException $e) {
                throw ValidationException::withMessages(['declared' => $e->getMessage()]);
            }
            if ($declared < 1) {
                throw ValidationException::withMessages(['declared' => 'Enter the quantity the supplier declared.']);
            }
            if ($unitCost < 0) {
                throw ValidationException::withMessages(['unit_cost' => 'Enter the unit cost.']);
            }
            if ($before < 0 || $before > $tank->capacity_milli) {
                throw ValidationException::withMessages(['before' => 'The tank reading before unloading is outside the tank capacity.']);
            }
            if ($before + $declared > $tank->fillLimit()) {
                throw ValidationException::withMessages(['declared' => 'The declared quantity would pass the tank safe fill of '.Volume::toLitres($tank->fillLimit()).' L.']);
            }
            $ordered = $line === null ? null : max(0, $line->quantity_milli - $line->received_milli);
            $receipt = FuelReceipt::query()->create([
                'branch_id' => $branchId,
                'supplier_id' => $supplier->id,
                'purchase_order_id' => $line?->purchase_order_id,
                'purchase_line_id' => $line?->id,
                'tank_id' => $tank->id,
                'number' => $this->numbers->next('receipt', 'GR'),
                'tanker' => $input['tanker'],
                'driver' => $input['driver'],
                'declared_milli' => $declared,
                'measured_milli' => $before,
                'discrepancy_milli' => 0,
                'status' => FuelReceipt::PENDING,
                'unit_cost_minor' => $unitCost,
                'total_minor' => 0,
                'currency' => $currency,
                'supplier_reference' => $reference,
                'idempotency_key' => $key,
                'received_by' => $by->id,
                'received_at' => now(),
                'started_at' => now(),
                'before_milli' => $before,
                'before_depth_mm' => $input['before_depth_mm'] ?? null,
                'book_before_milli' => $tank->quantity_milli,
                'ordered_milli' => $ordered,
                'delivery_note' => $input['delivery_note'] ?? null,
                'reconciliation' => 'provisional',
            ]);
            $this->audit->record($by, 'fuel.delivery.started', $receipt, null, ['declared_milli' => $declared], $branchId);

            return $receipt;
        });
    }

    /**
     * The dip after unloading. Accepted defaults to what the dips show was
     * received; accepting a different quantity needs a reason and opens an
     * exception. No dip at all needs a reason and opens an exception.
     *
     * @param  array{override_reason?: ?string, unmeasured_reason?: ?string, after_depth_mm?: ?int}  $notes
     */
    public function complete(FuelReceipt $receipt, ?string $afterLitres, ?string $acceptedLitres, User $by, array $notes = []): FuelReceipt
    {
        return DB::transaction(function () use ($receipt, $afterLitres, $acceptedLitres, $by, $notes) {
            $locked = FuelReceipt::query()->whereKey($receipt->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== FuelReceipt::PENDING || $locked->started_at === null || $locked->completed_at !== null) {
                throw ValidationException::withMessages(['receipt' => 'This delivery is not waiting for a closing measurement.']);
            }
            try {
                $after = $afterLitres === null || $afterLitres === '' ? null : Volume::toMilli($afterLitres);
                $accepted = $acceptedLitres === null || $acceptedLitres === '' ? null : Volume::toMilli($acceptedLitres);
            } catch (\InvalidArgumentException $e) {
                throw ValidationException::withMessages(['accepted' => $e->getMessage()]);
            }
            $tank = Tank::query()->whereKey($locked->tank_id)->lockForUpdate()->firstOrFail();
            $override = trim((string) ($notes['override_reason'] ?? ''));
            $unmeasured = trim((string) ($notes['unmeasured_reason'] ?? ''));
            if ($after !== null && $after > $tank->capacity_milli) {
                throw ValidationException::withMessages(['after' => 'The reading is above the tank capacity.']);
            }
            $received = $after === null ? null : $this->received($locked, $tank, $after);
            if ($after === null) {
                if ($unmeasured === '') {
                    throw ValidationException::withMessages(['after' => 'Measure the tank after unloading, or say why it cannot be measured.']);
                }
                if ($accepted === null) {
                    throw ValidationException::withMessages(['accepted' => 'Without a measurement, enter the quantity to accept.']);
                }
            }
            $accepted ??= $received;
            if ($accepted === null || $accepted < 1) {
                throw ValidationException::withMessages(['accepted' => 'The tank readings show no fuel received. Check the dips or enter the quantity to accept with a reason.']);
            }
            $tolerances = Station::query()->where('branch_id', $locked->branch_id)->first()?->tolerances() ?? Tolerances::from(null);
            $overridden = $received !== null && abs($accepted - $received) > $tolerances->delivery($received);
            if ($overridden && $override === '') {
                throw ValidationException::withMessages(['override_reason' => 'The accepted quantity differs from what the dips show was received. Give a reason.']);
            }
            $figures = $after === null ? null : $this->figures($locked, $tank, $accepted, $after);
            $limit = $figures === null ? $tank->quantity_milli + $accepted : $figures['expected'];
            if ($limit > $tank->fillLimit()) {
                throw ValidationException::withMessages(['accepted' => 'That quantity would pass the tank safe fill of '.Volume::toLitres($tank->fillLimit()).' L.']);
            }
            $currency = $locked->currency ?: Money::currency();
            $total = Volume::amount($accepted, (int) $locked->unit_cost_minor);
            $snapshot = $this->rates->snapshot($locked->branch_id, $currency, $total);
            $locked->forceFill([
                'measured_milli' => $after ?? (int) $locked->before_milli,
                'accepted_milli' => $accepted,
                'discrepancy_milli' => $accepted - (int) $locked->declared_milli,
                'total_minor' => $total,
                'completed_at' => now(),
                'after_milli' => $after,
                'after_depth_mm' => $notes['after_depth_mm'] ?? null,
                'received_milli' => $received,
                'completed_by' => $by->id,
                'override_reason' => $override === '' ? null : mb_substr($override, 0, 250),
                'unmeasured_reason' => $unmeasured === '' || $after !== null ? null : mb_substr($unmeasured, 0, 250),
                'dispensed_milli' => $figures['dispensed'] ?? null,
                'expected_milli' => $figures['expected'] ?? null,
                'receiving_variance_milli' => $figures['variance'] ?? null,
                'reconciliation' => $figures === null ? 'unmeasured' : 'verified',
                'currency' => $snapshot['currency'],
                'fx_base' => $snapshot['fx_base'],
                'fx_quote' => $snapshot['fx_quote'],
                'fx_rate_minor' => $snapshot['fx_rate_minor'],
                'reporting_total_minor' => $snapshot['reporting_minor'],
                'reporting_unit_cost_minor' => $currency === Money::currency()
                    ? $locked->unit_cost_minor
                    : (int) intdiv($snapshot['reporting_minor'] * 1000 + intdiv($accepted, 2), $accepted),
            ])->save();
            if ($figures === null) {
                $this->flag($locked, 'delivery_unmeasured', ShiftException::CRITICAL,
                    'Delivery '.$locked->number.' was completed without a tank measurement: '.$unmeasured,
                    $by, null, $accepted);
            } elseif ($overridden) {
                $this->flag($locked, 'delivery_override', ShiftException::CRITICAL,
                    'Delivery '.$locked->number.': accepted '.Volume::toLitres($accepted).' L, the dips show '.Volume::toLitres((int) $received).' L received.',
                    $by, (int) $received, $accepted);
            }
            $basis = $received ?? $accepted;
            if (abs($basis - (int) $locked->declared_milli) > $tolerances->delivery((int) $locked->declared_milli)) {
                $this->flag($locked, 'delivery_shortage', $basis < $locked->declared_milli ? ShiftException::CRITICAL : ShiftException::WARNING,
                    'Delivery '.$locked->number.': supplier declared '.Volume::toLitres((int) $locked->declared_milli).' L, '
                        .($received === null ? 'accepted ' : 'the dips show ').Volume::toLitres($basis).' L.',
                    $by, (int) $locked->declared_milli, $basis);
            }
            $this->audit->record($by, 'fuel.delivery.completed', $locked, null, [
                'accepted_milli' => $accepted,
                'receiving_variance_milli' => $figures['variance'] ?? null,
            ], $locked->branch_id);

            return $locked;
        });
    }

    public function approve(FuelReceipt $receipt, User $by, ?string $note = null): FuelReceipt
    {
        $note = trim((string) $note);

        return DB::transaction(function () use ($receipt, $by, $note) {
            $locked = FuelReceipt::query()->whereKey($receipt->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === FuelReceipt::APPROVED) {
                return $locked;
            }
            if ($locked->status !== FuelReceipt::PENDING || $locked->completed_at === null || $locked->accepted_milli === null) {
                throw ValidationException::withMessages(['receipt' => 'Finish the delivery measurements before approving.']);
            }
            if ($locked->received_by === $by->id || $locked->completed_by === $by->id) {
                throw ValidationException::withMessages(['receipt' => 'Someone else has to approve a delivery you received.']);
            }
            $flagged = ShiftException::query()
                ->where('source_type', 'fuel_receipt')
                ->where('source_id', $locked->id)
                ->where('severity', ShiftException::CRITICAL)
                ->whereIn('status', ShiftException::UNRESOLVED)
                ->exists();
            if ($locked->reconciliation !== 'verified' && $locked->reconciliation !== 'unmeasured') {
                throw ValidationException::withMessages(['receipt' => 'The receiving reconciliation is still provisional.']);
            }
            if (($flagged || $locked->reconciliation === 'unmeasured') && $note === '') {
                throw ValidationException::withMessages(['approval_note' => 'This delivery has an open exception. Approve it with a note, or resolve the exception first.']);
            }
            $tank = Tank::query()->whereKey($locked->tank_id)->lockForUpdate()->firstOrFail();
            if ($tank->quantity_milli + (int) $locked->accepted_milli > $tank->capacity_milli) {
                throw ValidationException::withMessages(['receipt' => 'Posting this delivery would put more in the tank than its capacity. Check the book and the dips.']);
            }
            $bookUnit = (int) ($locked->reporting_unit_cost_minor ?: $locked->unit_cost_minor);
            $this->tanks->receive($tank, (int) $locked->accepted_milli, $bookUnit, $by, $locked->id);
            $locked->forceFill([
                'status' => FuelReceipt::APPROVED,
                'approved_by' => $by->id,
                'approved_at' => now(),
                'approval_note' => $note === '' ? null : mb_substr($note, 0, 250),
            ])->save();
            $this->closeOrder($locked);
            $product = FuelProduct::query()->whereKey($tank->fuel_product_id)->firstOrFail();
            $supplier = Supplier::query()->whereKey($locked->supplier_id)->firstOrFail();
            $this->outbox->record('finance', 'finance.bill.received', 1, 'goods_receipt:'.$locked->id, [
                'bill_number' => $locked->number,
                'supplier_reference' => $locked->supplier_reference,
                'supplier_name' => $supplier->name,
                'supplier_id' => $supplier->id,
                'branch_id' => $locked->branch_id,
                'currency' => Money::currency(),
                'total_minor' => (int) $locked->reporting_total_minor,
                'tax_minor' => 0,
                'received_on' => BusinessDate::today(),
                'due_on' => null,
                'lines' => [[
                    'description' => $product->name.' '.Volume::toLitres((int) $locked->accepted_milli).' L',
                    'quantity' => (float) Volume::toLitres((int) $locked->accepted_milli),
                    'amount_minor' => (int) $locked->reporting_total_minor,
                    'expense_account' => null,
                ]],
            ], $locked->approved_at);
            $this->audit->record($by, 'fuel.delivery.approved', $locked, null, [
                'accepted_milli' => $locked->accepted_milli,
                'note' => $note === '' ? null : $note,
            ], $locked->branch_id);

            return $locked;
        });
    }

    /**
     * Turn a pending delivery away. Nothing was posted, the record stays.
     */
    public function reject(FuelReceipt $receipt, User $by, string $reason): FuelReceipt
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Give a reason.']);
        }

        return DB::transaction(function () use ($receipt, $by, $reason) {
            $locked = FuelReceipt::query()->whereKey($receipt->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== FuelReceipt::PENDING) {
                throw ValidationException::withMessages(['receipt' => 'Only a pending delivery can be rejected.']);
            }
            $locked->forceFill([
                'status' => FuelReceipt::REJECTED,
                'rejected_by' => $by->id,
                'rejection_reason' => mb_substr($reason, 0, 250),
            ])->save();
            $this->audit->record($by, 'fuel.delivery.rejected', $locked, ['status' => FuelReceipt::PENDING], [
                'status' => FuelReceipt::REJECTED,
                'reason' => $reason,
            ], $locked->branch_id);

            return $locked;
        });
    }

    /**
     * What the dips say came off the tanker: the rise in the tank plus
     * whatever left it while unloading (sales, tests, transfers).
     */
    private function received(FuelReceipt $receipt, Tank $tank, int $after): int
    {
        return $after - (int) $receipt->before_milli - $this->movedSince($receipt, $tank);
    }

    /**
     * Net litres the book moved since unloading started (sales negative).
     * Nothing else can be received into the tank meanwhile: one pending
     * delivery per tank.
     */
    private function movedSince(FuelReceipt $receipt, Tank $tank): int
    {
        if ($receipt->book_before_milli !== null) {
            return $tank->quantity_milli - (int) $receipt->book_before_milli;
        }

        // Deliveries started before the book was snapshotted.
        return (int) StockMovement::query()
            ->where('tank_id', $tank->id)
            ->where('occurred_at', '>=', $receipt->started_at)
            ->where('occurred_at', '<=', now())
            ->sum('quantity_milli');
    }

    /**
     * @return array{dispensed: int, expected: int, variance: int}
     */
    private function figures(FuelReceipt $receipt, Tank $tank, int $accepted, int $after): array
    {
        $movements = StockMovement::query()
            ->where('tank_id', $tank->id)
            ->where('occurred_at', '>=', $receipt->started_at)
            ->where('occurred_at', '<=', now())
            ->get();
        $dispensed = 0;
        foreach ($movements as $movement) {
            if ($movement->kind === StockMovement::SALE && $movement->created_at >= $receipt->created_at) {
                $dispensed += -((int) $movement->quantity_milli);
            }
        }
        $net = $this->movedSince($receipt, $tank);
        $before = (int) $receipt->before_milli;
        $expected = $before + $accepted + $net;

        return [
            'dispensed' => $dispensed,
            'expected' => $expected,
            'variance' => $after - $expected,
        ];
    }

    private function tank(string $branchId, string $tankId): Tank
    {
        $tank = Tank::query()->whereKey($tankId)->where('branch_id', $branchId)->where('status', Tank::ACTIVE)->first();
        if ($tank === null) {
            throw ValidationException::withMessages(['tank_id' => 'Choose an active tank at this station.']);
        }

        return $tank;
    }

    private function line(string $branchId, Supplier $supplier, Tank $tank, ?string $lineId): ?PurchaseLine
    {
        if ($lineId === null) {
            return null;
        }
        $line = PurchaseLine::query()->with('order')->whereKey($lineId)->first();
        if ($line === null || $line->order->branch_id !== $branchId || $line->order->supplier_id !== $supplier->id || $line->order->status === PurchaseOrder::CANCELLED) {
            throw ValidationException::withMessages(['purchase_line_id' => 'That order line is not open for this supplier.']);
        }
        if ($line->fuel_product_id !== $tank->fuel_product_id) {
            throw ValidationException::withMessages(['tank_id' => 'The tank does not hold the fuel on this order line.']);
        }

        return $line;
    }

    private function closeOrder(FuelReceipt $receipt): void
    {
        if ($receipt->purchase_line_id === null) {
            return;
        }
        $line = PurchaseLine::query()->with('order.lines')->whereKey($receipt->purchase_line_id)->first();
        if ($line === null) {
            return;
        }
        $line->forceFill(['received_milli' => $line->received_milli + (int) $receipt->accepted_milli])->save();
        $order = $line->order;
        $order->load('lines');
        $open = $order->lines->contains(fn (PurchaseLine $row) => $row->received_milli < $row->quantity_milli);
        $any = $order->lines->contains(fn (PurchaseLine $row) => $row->received_milli > 0);
        $order->forceFill([
            'status' => $open ? ($any ? PurchaseOrder::PARTIAL : PurchaseOrder::ORDERED) : PurchaseOrder::RECEIVED,
        ])->save();
    }

    /**
     * Raised on the open shift when there is one, at station level when not:
     * a delivery at night is checked like any other.
     */
    private function flag(FuelReceipt $receipt, string $type, string $severity, string $description, User $by, ?int $expected, ?int $actual): void
    {
        $shift = Shift::query()->where('branch_id', $receipt->branch_id)->where('status', Shift::OPEN)->first();
        $this->exceptions->raise($receipt->branch_id, $shift, $type, $severity, $description, $by, $type.':'.$receipt->id, [
            'source_type' => 'fuel_receipt',
            'source_id' => $receipt->id,
            'tank_id' => $receipt->tank_id,
            'expected' => $expected,
            'actual' => $actual,
            'unit' => ShiftException::LITRES,
            'evidence' => array_filter([
                'number' => $receipt->number,
                'declared_milli' => $receipt->declared_milli,
                'before_milli' => $receipt->before_milli,
                'after_milli' => $receipt->after_milli,
                'supplier_reference' => $receipt->supplier_reference,
                'delivery_note' => $receipt->delivery_note,
            ], fn ($value) => $value !== null),
        ]);
    }
}
