<?php

namespace App\Http\Controllers;

use App\Models\Bill;
use App\Models\PurchaseOrderCommitment;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Purchase orders issued in Procurement, as Finance holds them: committed
 * against budgets until billed (read only; orders are managed in Procurement).
 */
class PurchaseOrderController extends Controller
{
    public function index(Request $request): Response
    {
        $data = $request->validate(['status' => ['nullable', Rule::in([PurchaseOrderCommitment::OPEN, PurchaseOrderCommitment::RELEASED])]]);
        $status = $data['status'] ?? PurchaseOrderCommitment::OPEN;
        $orders = PurchaseOrderCommitment::query()->with('account')->where('status', $status)->orderByDesc('issued_on')->limit(200)->get();
        $bills = Bill::query()->whereIn('purchase_order_commitment_id', $orders->modelKeys())->orderBy('bill_date')->get(['id', 'number', 'purchase_order_commitment_id'])
            ->groupBy('purchase_order_commitment_id');

        return Inertia::render('purchase-orders/index', [
            'status' => $status,
            'orders' => $orders->map(fn (PurchaseOrderCommitment $order) => [
                'id' => $order->id,
                'number' => $order->number,
                'source' => $order->source_app,
                'supplier' => $order->supplier_name,
                'account' => $order->account?->label(),
                'issuedOn' => $order->issued_on->toDateString(),
                'totalMinor' => $order->total_minor,
                'billedMinor' => $order->billed_minor,
                'remainingMinor' => $order->remainingMinor(),
                'releasedReason' => $order->released_reason,
                'releasedOn' => $order->released_on?->toDateString(),
                'bills' => ($bills->get($order->id) ?? collect())->map(fn (Bill $bill) => ['id' => $bill->id, 'number' => $bill->number])->values(),
            ]),
            'remainingMinor' => (int) PurchaseOrderCommitment::query()->where('status', PurchaseOrderCommitment::OPEN)
                ->whereColumn('billed_minor', '<', 'total_minor')->selectRaw('coalesce(sum(total_minor - billed_minor), 0) as remaining')->value('remaining'),
        ]);
    }
}
