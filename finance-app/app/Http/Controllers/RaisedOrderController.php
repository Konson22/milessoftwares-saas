<?php

namespace App\Http\Controllers;

use App\Finance\Money;
use App\Finance\PurchaseOrders;
use App\Models\Account;
use App\Models\Bill;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Purchase orders raised in Finance: prepared, approved by someone else, received and matched to
 * bills (App\Finance\PurchaseOrders). Those issued in Procurement are on PurchaseOrderController.
 */
class RaisedOrderController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $this->user($request);
        $orders = PurchaseOrder::query()->with(['supplier', 'account', 'commitment'])->orderByDesc('created_at')->limit(200)->get();
        $open = Bill::query()->whereNull('purchase_order_commitment_id')->whereNull('currency')->where('source_app', 'finance')->orderBy('bill_date')->get(['id', 'number', 'supplier_id', 'total_minor']);

        return Inertia::render('purchase-orders/raised', [
            'orders' => $orders->map(fn (PurchaseOrder $order) => [
                'id' => $order->id,
                'number' => $order->number,
                'supplier' => $order->supplier->name,
                'account' => $order->account->label(),
                'orderDate' => $order->order_date->toDateString(),
                'description' => $order->description,
                'totalMinor' => $order->total_minor,
                'receivedMinor' => $order->received_minor,
                'billedMinor' => $order->commitment?->billed_minor ?? 0,
                'threeWay' => $order->three_way,
                'status' => $order->status,
                'cancelledReason' => $order->cancelled_reason,
                'mine' => $order->prepared_by === $user->id,
                'bills' => $order->status === PurchaseOrder::APPROVED
                    ? $open->where('supplier_id', $order->supplier_id)->map(fn (Bill $bill) => ['id' => $bill->id, 'number' => $bill->number, 'totalMinor' => $bill->total_minor])->values()
                    : [],
            ]),
            'suppliers' => Supplier::query()->orderBy('name')->get(['id', 'name']),
            'accounts' => $this->accountOptions(bank: false),
            'today' => CarbonImmutable::today()->toDateString(),
        ]);
    }

    public function store(Request $request, PurchaseOrders $orders): RedirectResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'uuid'],
            'account_id' => ['required', 'uuid'],
            'order_date' => ['required', 'date_format:Y-m-d'],
            'description' => ['required', 'string', 'max:1000'],
            'total' => ['required', 'string', Money::rule()],
            'three_way' => ['nullable', 'boolean'],
        ]);

        $order = $orders->create(
            Supplier::query()->findOrFail((string) $data['supplier_id']),
            Account::query()->where('active', true)->findOrFail((string) $data['account_id']),
            CarbonImmutable::parse($data['order_date']),
            Money::toMinor((string) $data['total']),
            (string) $data['description'],
            (bool) ($data['three_way'] ?? false),
            $this->user($request),
        );

        return back()->with('success', "Order {$order->number} is waiting for approval.");
    }

    public function approve(Request $request, PurchaseOrder $order, PurchaseOrders $orders): RedirectResponse
    {
        $orders->approve($order, $this->user($request));

        return back()->with('success', "Order {$order->number} approved.");
    }

    public function cancel(Request $request, PurchaseOrder $order, PurchaseOrders $orders): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $orders->cancel($order, (string) $data['reason'], $this->user($request));

        return back()->with('success', "Order {$order->number} cancelled.");
    }

    public function receive(Request $request, PurchaseOrder $order, PurchaseOrders $orders): RedirectResponse
    {
        $data = $request->validate(['amount' => ['required', 'string', Money::rule()]]);
        $orders->receive($order, Money::toMinor((string) $data['amount']), $this->user($request));

        return back()->with('success', "Receipt recorded on {$order->number}.");
    }

    public function match(Request $request, PurchaseOrder $order, PurchaseOrders $orders): RedirectResponse
    {
        $data = $request->validate(['bill_id' => ['required', 'uuid']]);
        $orders->match($order, Bill::query()->findOrFail((string) $data['bill_id']), $this->user($request));

        return back()->with('success', "Bill matched to {$order->number}.");
    }
}
