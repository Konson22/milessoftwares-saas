<?php

namespace App\Http\Controllers;

use App\Finance\Attachments;
use App\Finance\Money;
use App\Finance\PurchaseOrders;
use App\Models\Account;
use App\Models\Bill;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Workspace;
use App\Support\PdfExport;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Purchase orders raised in Finance: prepared, approved by someone else, received and matched to
 * bills (App\Finance\PurchaseOrders). Those issued in Procurement are on PurchaseOrderController.
 */
class RaisedOrderController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $this->user($request);
        $orders = PurchaseOrder::query()->with(['supplier', 'account', 'commitment', 'lines', 'receipts'])->orderByDesc('created_at')->limit(200)->get();
        $documents = app(Attachments::class)->listForMany('purchase_order_receipt', $orders->flatMap(fn (PurchaseOrder $order) => $order->receipts->pluck('id'))->all());
        $receivers = User::query()->whereIn('id', $orders->flatMap(fn (PurchaseOrder $order) => $order->receipts->pluck('received_by'))->unique())->pluck('name', 'id');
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
                'lines' => $order->lines->map(fn (PurchaseOrderLine $line) => ['id' => $line->id, 'description' => $line->description, 'quantityMilli' => $line->quantity_milli, 'unitMinor' => $line->unit_minor, 'amountMinor' => $line->amount_minor, 'receivedMilli' => $line->received_milli])->values(),
                'threeWay' => $order->three_way,
                'status' => $order->status,
                'cancelledReason' => $order->cancelled_reason,
                'mine' => $order->prepared_by === $user->id,
                'receipts' => $order->receipts->map(fn ($receipt) => [
                    'id' => $receipt->id,
                    'reference' => $receipt->reference,
                    'receivedOn' => $receipt->received_on->toDateString(),
                    'amountMinor' => $receipt->amount_minor,
                    'receivedBy' => (string) ($receivers[$receipt->received_by] ?? ''),
                    'attachments' => $documents[$receipt->id] ?? [],
                ])->values(),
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
            'total' => ['required_without:lines', 'nullable', 'string', Money::rule()],
            'three_way' => ['nullable', 'boolean'],
            'lines' => ['nullable', 'array', 'max:100'],
            'lines.*.description' => ['required', 'string', 'max:255'],
            'lines.*.quantity' => ['required', 'string'],
            'lines.*.unit_price' => ['required', 'string', Money::rule()],
        ]);
        $lines = [];
        foreach ($data['lines'] ?? [] as $index => $line) {
            $quantity = PurchaseOrders::quantityMilli((string) $line['quantity']);
            if ($quantity === null) {
                throw ValidationException::withMessages(["lines.{$index}.quantity" => 'A quantity with up to three decimals.']);
            }
            $lines[] = ['description' => (string) $line['description'], 'quantity_milli' => $quantity, 'unit_minor' => Money::toMinor((string) $line['unit_price'])];
        }

        $order = $orders->create(
            Supplier::query()->findOrFail((string) $data['supplier_id']),
            Account::query()->where('active', true)->findOrFail((string) $data['account_id']),
            CarbonImmutable::parse($data['order_date']),
            $lines === [] ? Money::toMinor((string) $data['total']) : 0,
            (string) $data['description'],
            (bool) ($data['three_way'] ?? false),
            $this->user($request),
            $lines,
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
        if ($order->lines()->exists()) {
            $data = $request->validate(['quantities' => ['required', 'array'], 'quantities.*' => ['nullable', 'string'], ...$this->noteRules()]);
            $received = [];
            foreach ($data['quantities'] as $lineId => $quantity) {
                if (($quantity ?? '') === '') {
                    continue;
                }
                $received[(string) $lineId] = PurchaseOrders::quantityMilli((string) $quantity) ?? throw ValidationException::withMessages(['quantities' => 'Quantities have up to three decimals.']);
            }
            $orders->receiveLines($order, $received, $this->user($request), $data['reference'] ?? null, $this->receivedOn($data));
        } else {
            $data = $request->validate(['amount' => ['required', 'string', Money::rule()], ...$this->noteRules()]);
            $orders->receive($order, Money::toMinor((string) $data['amount']), $this->user($request), $data['reference'] ?? null, $this->receivedOn($data));
        }

        return back()->with('success', "Receipt recorded on {$order->number}.");
    }

    /** @return array<string, list<string>> */
    private function noteRules(): array
    {
        return ['reference' => ['nullable', 'string', 'max:100'], 'received_on' => ['nullable', 'date', 'before_or_equal:today']];
    }

    /** @param  array<string, mixed>  $data */
    private function receivedOn(array $data): ?CarbonImmutable
    {
        return empty($data['received_on']) ? null : CarbonImmutable::parse((string) $data['received_on']);
    }

    /** The order as a PDF to send to the supplier (RFQ 5.13.05). */
    public function print(Request $request, PurchaseOrder $order): SymfonyResponse
    {
        $order->load(['supplier', 'lines']);
        $name = fn (?string $id) => $id === null ? '' : (string) User::query()->whereKey($id)->value('name');
        $format = fn (int $minor) => number_format($minor / (10 ** Money::decimals()), Money::decimals());

        return Pdf::loadView('pdf.purchase-order', [
            'order' => $order,
            'organization' => (string) Workspace::query()->value('display_name'),
            'currency' => Money::currency(),
            'logo' => PdfExport::logo(),
            'lines' => $order->lines->map(fn (PurchaseOrderLine $line) => [
                'description' => $line->description,
                'quantity' => rtrim(rtrim(number_format($line->quantity_milli / 1000, 3, '.', ''), '0'), '.'),
                'unit' => $format($line->unit_minor),
                'amount' => $format($line->amount_minor),
            ])->all(),
            'total' => $format($order->total_minor),
            'preparedBy' => $name($order->prepared_by),
            'approvedBy' => $name($order->approved_by),
        ])->setPaper('a4')->download("{$order->number}.pdf");
    }

    public function match(Request $request, PurchaseOrder $order, PurchaseOrders $orders): RedirectResponse
    {
        $data = $request->validate(['bill_id' => ['required', 'uuid']]);
        $orders->match($order, Bill::query()->findOrFail((string) $data['bill_id']), $this->user($request));

        return back()->with('success', "Bill matched to {$order->number}.");
    }
}
