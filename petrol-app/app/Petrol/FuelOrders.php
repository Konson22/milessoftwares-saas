<?php

namespace App\Petrol;

use App\Models\Attendant;
use App\Models\AttendantStation;
use App\Models\Customer;
use App\Models\DeliveryVehicle;
use App\Models\FuelOrder;
use App\Models\FuelPrice;
use App\Models\FuelProduct;
use App\Models\Nozzle;
use App\Models\PaymentMethod;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\Station;
use App\Models\User;
use App\Support\DocumentNumbers;
use App\Support\Money;
use App\Support\Volume;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Customers' fuel orders, from taking the order to the money.
 *
 * Loading the vehicle at a pump is the sale: it is recorded on that nozzle,
 * under the attendant on it, and billed to the customer's account, so the
 * meters, the tank and the customer's balance stay right. A cash-on-delivery
 * order may go past the customer's credit limit (the cash comes back with
 * the driver); the cashier then records the cash as a customer payment,
 * which lands in the drawer.
 */
class FuelOrders
{
    public function __construct(
        private readonly DocumentNumbers $numbers,
        private readonly Sales $sales,
        private readonly Credit $credit,
        private readonly Audit $audit,
    ) {}

    /**
     * @param  array{customer_id: string, fuel_product_id: string, litres: string, address: string, contact_phone?: ?string, wanted_at?: ?string, payment: string, notes?: ?string}  $input
     */
    public function take(string $branchId, array $input, User $by): FuelOrder
    {
        $customer = Customer::query()->whereKey($input['customer_id'])->first();
        if ($customer === null || ! $customer->active) {
            throw ValidationException::withMessages(['customer_id' => 'Choose an active customer.']);
        }
        $product = FuelProduct::query()->whereKey($input['fuel_product_id'])->first();
        if ($product === null) {
            throw ValidationException::withMessages(['fuel_product_id' => 'Choose a fuel.']);
        }
        $milli = Volume::toMilli($input['litres']);
        if ($milli < 1000) {
            throw ValidationException::withMessages(['litres' => 'Order at least one litre.']);
        }

        return DB::transaction(function () use ($branchId, $input, $by, $customer, $product, $milli) {
            $order = FuelOrder::query()->create([
                'branch_id' => $branchId,
                'number' => $this->numbers->next('fuel_order', 'ORD'),
                'customer_id' => $customer->id,
                'fuel_product_id' => $product->id,
                'ordered_milli' => $milli,
                'address' => $input['address'],
                'contact_phone' => $input['contact_phone'] ?? null,
                'wanted_at' => isset($input['wanted_at']) && $input['wanted_at'] !== '' ? CarbonImmutable::parse($input['wanted_at']) : null,
                'payment' => $input['payment'],
                'status' => FuelOrder::REQUESTED,
                'notes' => $input['notes'] ?? null,
                'created_by' => $by->id,
            ]);
            $this->audit->record($by, 'order.taken', $order, null, ['litres' => Volume::toLitres($milli), 'customer' => $customer->name], $branchId);

            return $order;
        });
    }

    /** Give the order a vehicle, a driver and a time. Can be changed until it is loaded. */
    public function schedule(FuelOrder $order, string $vehicleId, string $driverId, ?string $when, User $by): FuelOrder
    {
        $this->expect($order, [FuelOrder::REQUESTED, FuelOrder::SCHEDULED], 'Only an order not yet loaded can be scheduled.');
        $vehicle = DeliveryVehicle::query()->whereKey($vehicleId)->where('branch_id', $order->branch_id)->where('active', true)->first();
        if ($vehicle === null) {
            throw ValidationException::withMessages(['vehicle_id' => 'Choose an active vehicle of this station.']);
        }
        if ($vehicle->capacity_milli !== null && $order->ordered_milli > $vehicle->capacity_milli) {
            throw ValidationException::withMessages(['vehicle_id' => $vehicle->name.' carries '.Volume::toLitres($vehicle->capacity_milli).' L, less than the order.']);
        }
        $this->driverHere($driverId, $order->branch_id);

        $before = $order->only(['status', 'vehicle_id', 'driver_id', 'scheduled_for']);
        $order->update([
            'status' => FuelOrder::SCHEDULED,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driverId,
            'scheduled_for' => $when !== null && $when !== '' ? CarbonImmutable::parse($when) : $order->scheduled_for,
        ]);
        $this->audit->record($by, 'order.scheduled', $order, $before, $order->only(['status', 'vehicle_id', 'driver_id', 'scheduled_for']), $order->branch_id);

        return $order->refresh();
    }

    /**
     * Fill the vehicle at a pump: the sale on that nozzle, under the
     * attendant on it, billed to the customer.
     */
    public function load(FuelOrder $order, Station $station, string $nozzleId, string $litres, User $by): FuelOrder
    {
        $this->expect($order, [FuelOrder::SCHEDULED], 'Schedule the order (vehicle and driver) before loading.');
        $nozzle = Nozzle::query()->whereKey($nozzleId)->where('branch_id', $order->branch_id)->first();
        if ($nozzle === null || $nozzle->fuel_product_id !== $order->fuel_product_id) {
            throw ValidationException::withMessages(['nozzle_id' => 'Choose a nozzle with the ordered fuel.']);
        }
        $shift = Shift::query()->where('branch_id', $order->branch_id)->where('status', Shift::OPEN)->first();
        $on = $shift === null ? null : ShiftAssignment::query()->where('shift_id', $shift->id)->where('nozzle_id', $nozzle->id)
            ->where('status', ShiftAssignment::ACTIVE)->whereNull('ended_at')->latest('started_at')->first();
        if ($on === null) {
            throw ValidationException::withMessages(['nozzle_id' => 'Nobody is on this nozzle on the open shift: put an attendant on it first.']);
        }
        $credit = PaymentMethod::query()->where('branch_id', $order->branch_id)->where('kind', PaymentMethod::CREDIT)->where('active', true)->first();
        if ($credit === null) {
            throw ValidationException::withMessages(['nozzle_id' => 'This station has no account (credit) payment method. Add one in Settings.']);
        }
        $milli = Volume::toMilli($litres);
        if ($milli < 1000) {
            throw ValidationException::withMessages(['litres' => 'Enter the litres loaded.']);
        }
        $vehicle = $order->vehicle;
        if ($vehicle?->capacity_milli !== null && $milli > $vehicle->capacity_milli) {
            throw ValidationException::withMessages(['litres' => $vehicle->name.' carries '.Volume::toLitres($vehicle->capacity_milli).' L.']);
        }
        $price = FuelPrice::at($order->branch_id, $nozzle->fuel_product_id, now());
        if ($price === null || $price->selling_price_minor < 1) {
            throw ValidationException::withMessages(['nozzle_id' => 'This fuel has no selling price yet.']);
        }
        $currency = $price->currency ?: Money::currency();
        $total = Volume::amount($milli, $price->selling_price_minor);

        return DB::transaction(function () use ($order, $station, $nozzle, $on, $credit, $milli, $total, $currency, $by) {
            $sale = $this->sales->record($station, $by, [
                'nozzle_id' => $nozzle->id,
                'litres' => Volume::toLitres($milli),
                'amount' => null,
                'attendant_id' => $on->attendant_id,
                'collected_by' => $station->collection_mode === Station::CASHIER ? 'cashier' : 'attendant',
                'idempotency_key' => null,
                'payments' => [[
                    'method_id' => $credit->id,
                    'amount' => Money::toMajor($total, $currency),
                    'reference' => $order->number,
                    'customer_id' => $order->customer_id,
                    'customer_name' => null,
                ]],
                // Cash on delivery: the cash comes back with the driver.
                'over_limit' => $order->payment === FuelOrder::ON_DELIVERY,
            ], true);

            $order->update([
                'status' => FuelOrder::LOADED,
                'fuel_sale_id' => $sale->id,
                'loaded_milli' => (int) $sale->quantity_milli,
                'total_minor' => (int) $sale->total_minor,
                'currency' => $sale->currency ?: $currency,
                'loaded_at' => now(),
            ]);
            $this->audit->record($by, 'order.loaded', $order, null, ['sale' => $sale->number, 'litres' => Volume::toLitres((int) $sale->quantity_milli)], $order->branch_id);

            return $order->refresh();
        });
    }

    public function deliver(FuelOrder $order, ?string $receivedBy, ?string $note, User $by): FuelOrder
    {
        $this->expect($order, [FuelOrder::LOADED], 'Only a loaded order can be delivered.');
        $order->update([
            'status' => FuelOrder::DELIVERED,
            'delivered_at' => now(),
            'received_by' => $receivedBy,
            'delivery_note' => $note,
        ]);
        $this->audit->record($by, 'order.delivered', $order, null, ['received_by' => $receivedBy], $order->branch_id);

        return $order->refresh();
    }

    /**
     * The cash the driver brought back for a cash-on-delivery order: a
     * customer payment against the sale, into the cashier's drawer.
     */
    public function collect(FuelOrder $order, int $amount, User $by): FuelOrder
    {
        if ($order->payment !== FuelOrder::ON_DELIVERY || ! in_array($order->status, [FuelOrder::LOADED, FuelOrder::DELIVERED], true)) {
            throw ValidationException::withMessages(['amount' => 'Only a loaded cash-on-delivery order takes a payment here.']);
        }
        if ($amount < 1 || $amount > $order->dueMinor()) {
            throw ValidationException::withMessages(['amount' => 'Enter up to '.Money::format($order->dueMinor(), $order->currency).'.']);
        }
        $shift = Shift::query()->where('branch_id', $order->branch_id)->where('status', Shift::OPEN)->first();
        if ($shift === null) {
            throw ValidationException::withMessages(['amount' => 'Open a shift: the cash goes into its drawer.']);
        }

        return DB::transaction(function () use ($order, $amount, $by, $shift) {
            $locked = FuelOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($amount > $locked->dueMinor()) {
                throw ValidationException::withMessages(['amount' => 'That is more than is still due.']);
            }
            $this->credit->receive(
                $locked->customer,
                $locked->branch_id,
                $shift,
                $amount,
                PaymentMethod::CASH,
                $by,
                'order:'.$locked->id.':paid:'.($locked->paid_minor + $amount),
                'Order '.$locked->number.', cash on delivery',
                $locked->currency,
            );
            $locked->update(['paid_minor' => $locked->paid_minor + $amount, 'paid_at' => now()]);
            $this->audit->record($by, 'order.paid', $locked, null, ['amount' => Money::format($amount, $locked->currency)], $locked->branch_id);

            return $locked->refresh();
        });
    }

    /** Cancel before loading. A loaded order is undone by voiding its sale. */
    public function cancel(FuelOrder $order, string $reason, User $by): FuelOrder
    {
        $this->expect($order, [FuelOrder::REQUESTED, FuelOrder::SCHEDULED], 'A loaded order is undone by voiding its sale, not cancelled here.');
        $order->update(['status' => FuelOrder::CANCELLED, 'cancel_reason' => $reason]);
        $this->audit->record($by, 'order.cancelled', $order, null, ['reason' => $reason], $order->branch_id);

        return $order->refresh();
    }

    /** @param  list<string>  $statuses */
    private function expect(FuelOrder $order, array $statuses, string $message): void
    {
        if (! in_array($order->status, $statuses, true)) {
            throw ValidationException::withMessages(['order' => $message]);
        }
    }

    private function driverHere(string $driverId, string $branchId): void
    {
        $here = Attendant::query()->whereKey($driverId)->where('active', true)->exists()
            && AttendantStation::query()->where('attendant_id', $driverId)->where('branch_id', $branchId)->where('active', true)->exists();
        if (! $here) {
            throw ValidationException::withMessages(['driver_id' => 'Choose a driver placed at this station.']);
        }
    }
}
