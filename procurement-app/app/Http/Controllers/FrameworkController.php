<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Procurement\Categories;
use App\Procurement\Frameworks;
use App\Procurement\Models\Award;
use App\Procurement\Models\FrameworkAgreement;
use App\Procurement\Models\FrameworkItem;
use App\Procurement\Models\ProcurementCategory;
use App\Procurement\Models\PurchaseOrder;
use App\Procurement\Models\Requisition;
use App\Procurement\Models\Supplier;
use App\Procurement\Money;
use App\Procurement\Orders;
use App\Procurement\Sourcing;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Miles\PlatformClient\Money\EntryCurrencies;

/** Framework agreements / LTAs, call-offs and demand signals (ADR-0044 Phase 6). */
class FrameworkController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('frameworks/index', [
            'agreements' => FrameworkAgreement::query()->with('supplier')->orderByDesc('number')->get()->map(fn (FrameworkAgreement $a) => [
                'id' => $a->id, 'number' => $a->number, 'title' => $a->title, 'supplier' => $a->supplier->name, 'status' => $a->status,
                'startsOn' => self::date($a->starts_on), 'endsOn' => self::date($a->ends_on),
                'ceiling' => $a->ceiling_minor !== null ? Money::format($a->ceiling_minor, $a->currency) : null,
                'used' => Money::format(Frameworks::used($a), $a->currency),
            ])->all(),
            // Recurring demand worth buying together or under an agreement.
            'demand' => Sourcing::demandSignals(),
            ...$this->options(),
            'canManage' => Gate::allows('procurement.sourcing.manage'),
        ]);
    }

    public function show(FrameworkAgreement $agreement): Response
    {
        $agreement->load(['supplier', 'items']);

        return Inertia::render('frameworks/show', [
            'agreement' => [
                'id' => $agreement->id, 'number' => $agreement->number, 'title' => $agreement->title, 'status' => $agreement->status,
                'statusReason' => $agreement->status_reason, 'supplierId' => $agreement->supplier_id, 'supplier' => $agreement->supplier->name,
                'categoryId' => $agreement->category_id, 'currency' => $agreement->currency, 'terms' => $agreement->terms,
                'startsOn' => self::date($agreement->starts_on), 'endsOn' => self::date($agreement->ends_on),
                'ceiling' => self::major($agreement->ceiling_minor, $agreement->currency),
                'used' => Money::format(Frameworks::used($agreement), $agreement->currency),
                'createdBy' => User::query()->whereKey($agreement->created_by)->value('name'),
                'activatedBy' => $agreement->activated_by !== null ? User::query()->whereKey($agreement->activated_by)->value('name') : null,
                'mayActivate' => $agreement->status === 'draft' && $agreement->created_by !== $this->user()->id,
            ],
            'items' => $agreement->items->map(fn (FrameworkItem $i) => [
                'id' => $i->id, 'lineNo' => $i->line_no, 'kind' => $i->kind, 'itemType' => $i->item_type, 'description' => $i->description,
                'specification' => $i->specification, 'unit' => $i->unit, 'unitPrice' => Money::major($i->unit_price_minor, $agreement->currency),
                'attributes' => $i->getAttribute('attributes') ?? [], 'parentItemId' => $i->parent_item_id, 'recommended' => $i->recommended,
            ])->all(),
            'orders' => PurchaseOrder::query()->where('framework_agreement_id', $agreement->id)->latest()->get()->map(fn (PurchaseOrder $o) => [
                'id' => $o->id, 'number' => $o->number, 'status' => $o->status, 'total' => Money::format($o->total_minor, $o->currency), 'date' => self::date($o->created_at),
            ])->all(),
            'requisitions' => Requisition::query()->where('status', 'approved')->orderByDesc('number')->limit(100)->get()
                ->map(fn (Requisition $r) => ['value' => $r->id, 'label' => "{$r->number} · {$r->title}"])->all(),
            ...$this->options(),
            'can' => ['manage' => Gate::allows('procurement.sourcing.manage'), 'order' => Gate::allows('procurement.orders.manage')],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $agreement = Frameworks::save(null, $this->validated($request), $this->user());

        return redirect()->route('frameworks.show', $agreement)->with('success', "{$agreement->number} drafted. Someone else activates it.");
    }

    public function update(Request $request, FrameworkAgreement $agreement): RedirectResponse
    {
        Frameworks::save($agreement, $this->validated($request), $this->user());

        return back()->with('success', 'Saved.');
    }

    public function fromAward(Request $request, Award $award): RedirectResponse
    {
        $data = $request->validate(['title' => ['nullable', 'string', 'max:255'], 'starts_on' => ['required', 'date'], 'ends_on' => ['required', 'date'], 'ceiling' => ['nullable'], 'terms' => ['nullable', 'string', 'max:10000']]);
        $agreement = Frameworks::fromAward($award, $data, $this->user());

        return redirect()->route('frameworks.show', $agreement)->with('success', "{$agreement->number} drafted from the award.");
    }

    public function activate(FrameworkAgreement $agreement): RedirectResponse
    {
        Frameworks::activate($agreement, $this->user());

        return back()->with('success', 'Active: orders may now be called off.');
    }

    public function terminate(Request $request, FrameworkAgreement $agreement): RedirectResponse
    {
        Frameworks::terminate($agreement, (string) $request->validate(['reason' => ['required', 'string', 'max:1000']])['reason'], $this->user());

        return back()->with('success', 'Ended.');
    }

    public function callOff(Request $request, FrameworkAgreement $agreement): RedirectResponse
    {
        $data = $request->validate([
            'requisition_id' => ['required', 'uuid'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.framework_item_id' => ['required', 'uuid'],
            'lines.*.quantity' => ['required'],
            'delivery_date' => ['nullable', 'date'], 'delivery_address' => ['nullable', 'string', 'max:1000'], 'notes' => ['nullable', 'string', 'max:5000'],
            'tax' => ['nullable'], 'delivery' => ['nullable'],
        ]);
        $order = Orders::callOff($agreement, Requisition::query()->whereKey($data['requisition_id'])->firstOrFail(), $data, $this->user());

        return redirect()->route('orders.show', $order)->with('success', "{$order->number} drafted under {$agreement->number}.");
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'supplier_id' => ['required', 'uuid'],
            'category_id' => ['nullable', 'uuid'],
            'currency' => ['required', 'string', 'size:3'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date'],
            'ceiling' => ['nullable'],
            'terms' => ['nullable', 'string', 'max:10000'],
            'items' => ['sometimes', 'array', 'max:500'],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.item_type' => ['required', 'string'],
            'items.*.unit_price' => ['required'],
            'items.*.unit' => ['nullable', 'string', 'max:32'],
            'items.*.specification' => ['nullable', 'string', 'max:5000'],
            'items.*.recommended' => ['boolean'],
            'items.*.parent_line' => ['nullable', 'integer', 'min:1'],
            'items.*.attributes' => ['nullable', 'array', 'max:20'],
        ]);
    }

    /** @return array<string, mixed> */
    private function options(): array
    {
        return [
            'suppliers' => Supplier::query()->where('status', 'active')->orderBy('name')->get(['id', 'name'])->map(fn ($s) => ['value' => $s->id, 'label' => $s->name])->all(),
            'categories' => Categories::all(true)->map(fn (ProcurementCategory $c) => ['value' => $c->id, 'label' => $c->path()])->all(),
            'currencies' => array_column(app(EntryCurrencies::class)->forPage()['currencies'], 'code'),
            'itemTypes' => FrameworkItem::ITEM_TYPES,
        ];
    }
}
