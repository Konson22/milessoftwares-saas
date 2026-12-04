<?php

namespace App\Petrol;

use App\Models\CashMovement;
use App\Models\Expense;
use App\Models\FuelProduct;
use App\Models\FuelReceipt;
use App\Models\PurchaseLine;
use App\Models\PurchaseOrder;
use App\Models\Shift;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\Tank;
use App\Models\User;
use App\Support\DocumentNumbers;
use App\Support\Money;
use App\Support\Volume;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Miles\PlatformClient\Events\Outbox;

/**
 * Fuel orders and deliveries. The measured quantity is what enters the tank.
 * Finance hears of the bill; paying the supplier here does not settle it there.
 */
class Purchasing
{
    public function __construct(
        private readonly TankLedger $tanks,
        private readonly Cashbook $cash,
        private readonly Outbox $outbox,
        private readonly Audit $audit,
        private readonly DocumentNumbers $numbers,
        private readonly Rates $rates,
    ) {}

    /**
     * @param  list<array{fuel_product_id: string, litres: string, unit_cost: string, currency?: ?string}>  $lines
     */
    public function order(string $branchId, Supplier $supplier, array $lines, ?string $expectedOn, ?string $notes, User $by): PurchaseOrder
    {
        return DB::transaction(function () use ($branchId, $supplier, $lines, $expectedOn, $notes, $by) {
            if ($lines === []) {
                throw ValidationException::withMessages(['lines' => 'Add a fuel line.']);
            }

            $order = PurchaseOrder::query()->create([
                'branch_id' => $branchId,
                'supplier_id' => $supplier->id,
                'number' => $this->numbers->next('purchase', 'PO'),
                'status' => PurchaseOrder::ORDERED,
                'ordered_at' => now(),
                'expected_on' => $expectedOn,
                'notes' => $notes,
                'created_by' => $by->id,
            ]);

            foreach ($lines as $line) {
                $product = FuelProduct::query()->whereKey($line['fuel_product_id'])->where('active', true)->first();
                if ($product === null) {
                    throw ValidationException::withMessages(['lines' => 'Choose an active fuel grade.']);
                }

                $currency = strtoupper((string) ($line['currency'] ?? Money::currency()));
                $unit = Money::input($line['unit_cost'], $currency, 'lines');
                $snapshot = $this->rates->snapshot($branchId, $currency, $unit);
                PurchaseLine::query()->create([
                    'purchase_order_id' => $order->id,
                    'fuel_product_id' => $product->id,
                    'quantity_milli' => Volume::toMilli($line['litres']),
                    'unit_cost_minor' => $unit,
                    'currency' => $snapshot['currency'],
                    'fx_base' => $snapshot['fx_base'],
                    'fx_quote' => $snapshot['fx_quote'],
                    'fx_rate_minor' => $snapshot['fx_rate_minor'],
                    'reporting_unit_cost_minor' => $snapshot['reporting_minor'],
                ]);
            }

            $this->audit->record($by, 'purchase.ordered', $order, null, ['number' => $order->number], $branchId);

            return $order;
        });
    }

    public function pay(string $branchId, Supplier $supplier, ?Shift $shift, int $amount, string $paidFrom, ?string $receiptId, ?string $reference, User $by, ?string $key, ?string $currency = null): SupplierPayment
    {
        return DB::transaction(function () use ($branchId, $supplier, $shift, $amount, $paidFrom, $receiptId, $reference, $by, $key, $currency) {
            if ($key !== null) {
                $existing = SupplierPayment::query()->where('idempotency_key', $key)->first();
                if ($existing !== null) {
                    return $existing;
                }
            }

            if ($amount < 1) {
                throw ValidationException::withMessages(['amount' => 'Enter an amount.']);
            }

            $currency = strtoupper($currency ?? Money::currency());
            $snapshot = $this->rates->snapshot($branchId, $currency, $amount);
            $outstanding = $this->outstanding($supplier->id, $branchId);
            if ($snapshot['reporting_minor'] > $outstanding) {
                throw ValidationException::withMessages(['amount' => 'That is more than this station owes the supplier.']);
            }
            if ($currency !== Money::currency() && $paidFrom === Expense::CASH) {
                throw ValidationException::withMessages(['paid_from' => 'A foreign-currency payment is paid from the bank, not the drawer.']);
            }

            if ($paidFrom === Expense::CASH && ($shift === null || ! $shift->isOpen())) {
                throw ValidationException::withMessages(['paid_from' => 'Open a shift before paying from the drawer.']);
            }

            $payment = SupplierPayment::query()->create([
                'branch_id' => $branchId,
                'supplier_id' => $supplier->id,
                'fuel_receipt_id' => $receiptId,
                'amount_minor' => $amount,
                'currency' => $snapshot['currency'],
                'fx_base' => $snapshot['fx_base'],
                'fx_quote' => $snapshot['fx_quote'],
                'fx_rate_minor' => $snapshot['fx_rate_minor'],
                'reporting_amount_minor' => $snapshot['reporting_minor'],
                'paid_from' => $paidFrom,
                'reference' => $reference,
                'idempotency_key' => $key,
                'paid_by' => $by->id,
                'paid_at' => now(),
            ]);

            if ($paidFrom === Expense::CASH) {
                $this->cash->move($branchId, $shift->id, CashMovement::SUPPLIER_PAYMENT, -$amount, $by, $key === null ? null : $key.':cash', $reference, ['supplier_payment_id' => $payment->id]);
            }

            $this->audit->record($by, 'supplier.paid', $payment, null, ['amount_minor' => $amount], $branchId);

            return $payment;
        });
    }

    public function outstanding(string $supplierId, string $branchId): int
    {
        $billed = (int) FuelReceipt::query()->where('supplier_id', $supplierId)->where('branch_id', $branchId)->sum(DB::raw('coalesce(reporting_total_minor, total_minor)'));
        $paid = (int) SupplierPayment::query()->where('supplier_id', $supplierId)->where('branch_id', $branchId)->sum(DB::raw('coalesce(reporting_amount_minor, amount_minor)'));

        return $billed - $paid;
    }
}
