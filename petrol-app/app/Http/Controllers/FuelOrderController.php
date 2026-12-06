<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\WorksInBranch;
use App\Models\AttendantStation;
use App\Models\Customer;
use App\Models\DeliveryVehicle;
use App\Models\FuelOrder;
use App\Models\FuelPrice;
use App\Models\FuelProduct;
use App\Models\Nozzle;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Petrol\Credit;
use App\Petrol\FuelOrders;
use App\Petrol\Permissions;
use App\Support\Money;
use App\Support\Volume;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Customers' fuel orders: taking them, sending a vehicle and a driver,
 * loading at a pump, delivering, and the cash paid on delivery.
 */
class FuelOrderController extends Controller
{
    use WorksInBranch;

    public function index(Request $request, Credit $credit): Response
    {
        $branchId = $this->branchId();
        $status = $request->string('status')->toString();
        $tabs = ['open', FuelOrder::REQUESTED, FuelOrder::SCHEDULED, FuelOrder::LOADED, FuelOrder::DELIVERED, FuelOrder::CANCELLED, 'all'];
        if (! in_array($status, $tabs, true)) {
            $status = 'open';
        }
        $base = FuelOrder::query()->where('branch_id', $branchId);
        $counts = (clone $base)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n);
        $rows = (clone $base)
            ->when($status === 'open', fn ($q) => $q->whereIn('status', [FuelOrder::REQUESTED, FuelOrder::SCHEDULED, FuelOrder::LOADED]))
            ->when(! in_array($status, ['open', 'all'], true), fn ($q) => $q->where('status', $status))
            ->with(['customer', 'product', 'vehicle', 'driver', 'sale'])
            ->orderByRaw("case status when 'loaded' then 0 when 'scheduled' then 1 when 'requested' then 2 else 3 end")
            ->latest()
            ->limit(100)
            ->get();
        $books = Money::currency();

        $shift = Shift::query()->where('branch_id', $branchId)->where('status', Shift::OPEN)->first();
        $onNozzle = $shift === null ? collect() : ShiftAssignment::query()->with('attendant')->where('shift_id', $shift->id)
            ->where('status', ShiftAssignment::ACTIVE)->whereNull('ended_at')->get()->keyBy('nozzle_id');
        $canDispatch = $this->canHere(Permissions::ORDERS_DISPATCH);
        $canCreate = $this->canHere(Permissions::ORDERS_CREATE);

        return Inertia::render('orders/index', [
            'status' => $status,
            'counts' => [
                'open' => ($counts[FuelOrder::REQUESTED] ?? 0) + ($counts[FuelOrder::SCHEDULED] ?? 0) + ($counts[FuelOrder::LOADED] ?? 0),
                ...collect([FuelOrder::REQUESTED, FuelOrder::SCHEDULED, FuelOrder::LOADED, FuelOrder::DELIVERED, FuelOrder::CANCELLED])
                    ->mapWithKeys(fn (string $s) => [$s => $counts[$s] ?? 0])->all(),
                'all' => (int) $counts->sum(),
            ],
            'orders' => $rows->map(fn (FuelOrder $o) => [
                'id' => $o->id,
                'number' => $o->number,
                'status' => $o->status,
                'customer' => ['id' => $o->customer_id, 'name' => $o->customer?->name ?? 'Customer', 'phone' => $o->customer?->phone],
                'product' => $o->product?->name,
                'productId' => $o->fuel_product_id,
                'litres' => Volume::toLitres($o->ordered_milli),
                'loadedLitres' => $o->loaded_milli === null ? null : Volume::toLitres($o->loaded_milli),
                'address' => $o->address,
                'contactPhone' => $o->contact_phone,
                'wantedAt' => $o->wanted_at?->toIso8601String(),
                'scheduledFor' => $o->scheduled_for?->toIso8601String(),
                'payment' => $o->payment,
                'vehicle' => $o->vehicle === null ? null : ['id' => $o->vehicle->id, 'name' => $o->vehicle->name, 'plate' => $o->vehicle->plate],
                'driver' => $o->driver === null ? null : ['id' => $o->driver->id, 'name' => $o->driver->name],
                'sale' => $o->sale === null ? null : ['id' => $o->sale->id, 'number' => $o->sale->number, 'status' => $o->sale->status],
                'totalMinor' => $o->total_minor,
                'currency' => $o->currency ?: $books,
                'paidMinor' => $o->paid_minor,
                'dueMinor' => $o->dueMinor(),
                'deliveredAt' => $o->delivered_at?->toIso8601String(),
                'receivedBy' => $o->received_by,
                'deliveryNote' => $o->delivery_note,
                'notes' => $o->notes,
                'cancelReason' => $o->cancel_reason,
                'createdAt' => $o->created_at?->toIso8601String(),
            ])->values(),
            'customers' => $canCreate
                ? Customer::query()->where('active', true)->orderBy('name')->get(['id', 'name', 'phone'])
                    ->map(fn (Customer $c) => ['id' => $c->id, 'name' => $c->name, 'phone' => $c->phone])->values()
                : [],
            'products' => FuelProduct::query()->orderBy('name')->get(['id', 'name'])->map(fn (FuelProduct $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'price' => ($price = FuelPrice::at($branchId, $p->id, now())) === null ? null : ['minor' => $price->selling_price_minor, 'currency' => $price->currency ?: $books],
            ])->values(),
            'vehicles' => $canDispatch
                ? DeliveryVehicle::query()->where('branch_id', $branchId)->where('active', true)->with('driver')->orderBy('name')->get()
                    ->map(fn (DeliveryVehicle $v) => [
                        'id' => $v->id, 'name' => $v->name, 'plate' => $v->plate,
                        'capacity' => $v->capacity_milli === null ? null : Volume::toLitres($v->capacity_milli),
                        'driverId' => $v->driver_id,
                    ])->values()
                : [],
            'drivers' => $canDispatch
                ? AttendantStation::query()->where('branch_id', $branchId)->where('active', true)->with('attendant')->get()
                    ->filter(fn (AttendantStation $row) => $row->attendant?->active)
                    ->map(fn (AttendantStation $row) => ['id' => $row->attendant->id, 'name' => $row->attendant->name, 'driver' => $row->attendant->position === 'driver'])
                    ->sortBy([['driver', 'desc'], ['name', 'asc']])->values()
                : [],
            'nozzles' => $canDispatch
                ? Nozzle::query()->where('branch_id', $branchId)->where('status', Nozzle::ACTIVE)->orderBy('code')->get(['id', 'code', 'fuel_product_id'])
                    ->map(fn (Nozzle $n) => [
                        'id' => $n->id, 'code' => $n->code, 'productId' => $n->fuel_product_id,
                        'attendant' => $onNozzle->get($n->id)?->attendant?->name,
                    ])->values()
                : [],
            'shiftOpen' => $shift !== null,
            'canCreate' => $canCreate,
            'canDispatch' => $canDispatch,
            'canCollect' => $this->canHere(Permissions::ORDERS_COLLECT),
            'canFleet' => $this->canHere(Permissions::FLEET_MANAGE),
        ]);
    }

    public function store(Request $request, FuelOrders $orders): RedirectResponse
    {
        $validated = $request->validate([
            'customer_id' => ['required', 'uuid'],
            'fuel_product_id' => ['required', 'uuid'],
            'litres' => ['required', Volume::rule()],
            'address' => ['required', 'string', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:40'],
            'wanted_at' => ['nullable', 'date'],
            'payment' => ['required', Rule::in([FuelOrder::ACCOUNT, FuelOrder::ON_DELIVERY])],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);
        $order = $orders->take($this->branchId(), [
            ...$validated,
            'contact_phone' => $this->text($validated['contact_phone'] ?? null),
            'notes' => $this->text($validated['notes'] ?? null),
        ], $this->member($request));

        return back()->with('success', "Order {$order->number} taken.");
    }

    public function schedule(Request $request, FuelOrder $order, FuelOrders $orders): RedirectResponse
    {
        $this->ensureHere($order->branch_id);
        $validated = $request->validate([
            'vehicle_id' => ['required', 'uuid'],
            'driver_id' => ['required', 'uuid'],
            'scheduled_for' => ['nullable', 'date'],
        ]);
        $orders->schedule($order, $validated['vehicle_id'], $validated['driver_id'], $validated['scheduled_for'] ?? null, $this->member($request));

        return back()->with('success', "Order {$order->number} scheduled.");
    }

    public function load(Request $request, FuelOrder $order, FuelOrders $orders): RedirectResponse
    {
        $this->ensureHere($order->branch_id);
        $validated = $request->validate([
            'nozzle_id' => ['required', 'uuid'],
            'litres' => ['required', Volume::rule()],
        ]);
        $order = $orders->load($order, $this->station(), $validated['nozzle_id'], $validated['litres'], $this->member($request));

        return back()->with('success', "Order {$order->number} loaded and billed to the customer.");
    }

    public function deliver(Request $request, FuelOrder $order, FuelOrders $orders): RedirectResponse
    {
        $this->ensureHere($order->branch_id);
        abort_unless($this->canHere(Permissions::ORDERS_DISPATCH) || $this->canHere(Permissions::ORDERS_COLLECT), 403);
        $validated = $request->validate([
            'received_by' => ['nullable', 'string', 'max:120'],
            'delivery_note' => ['nullable', 'string', 'max:255'],
        ]);
        $orders->deliver($order, $this->text($validated['received_by'] ?? null), $this->text($validated['delivery_note'] ?? null), $this->member($request));

        return back()->with('success', "Order {$order->number} delivered.");
    }

    public function collect(Request $request, FuelOrder $order, FuelOrders $orders): RedirectResponse
    {
        $this->ensureHere($order->branch_id);
        $validated = $request->validate(['amount' => ['required', Money::anyRule()]]);
        $orders->collect($order, Money::input($validated['amount'], $order->currency), $this->member($request));

        return back()->with('success', "Cash for {$order->number} is in the drawer.");
    }

    public function cancel(Request $request, FuelOrder $order, FuelOrders $orders): RedirectResponse
    {
        $this->ensureHere($order->branch_id);
        $validated = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $orders->cancel($order, $validated['reason'], $this->member($request));

        return back()->with('success', "Order {$order->number} cancelled.");
    }
}
