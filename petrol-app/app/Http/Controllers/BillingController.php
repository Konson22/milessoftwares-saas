<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\WorksInBranch;
use App\Models\BillingDocument;
use App\Models\BillingDocumentLine;
use App\Models\BillingItem;
use App\Models\CreditEntry;
use App\Models\Customer;
use App\Models\FuelPrice;
use App\Models\FuelSale;
use App\Models\PaymentMethod;
use App\Models\ServiceOffering;
use App\Models\Shift;
use App\Models\User;
use App\Petrol\Billing;
use App\Petrol\Currencies;
use App\Petrol\Permissions;
use App\Petrol\PrintedDocuments;
use App\Support\Money;
use App\Support\Volume;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Miles\PlatformClient\Access\CurrentAccess;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Quotations, invoices and receipts at the current station. Viewing needs
 * petrol.customers.view; preparing, issuing, voiding and taking payments
 * need petrol.customers.manage (checked on the routes).
 */
class BillingController extends Controller
{
    use WorksInBranch;

    public function index(Request $request, string $type): Response
    {
        $status = $request->string('status')->toString();
        $search = trim($request->string('q')->toString());

        $documents = BillingDocument::query()
            ->with('customer:id,name')
            ->where('branch_id', $this->branchId())
            ->where('type', $type)
            ->when($status !== '', fn ($query) => $query->where('status', $status))
            ->when($search !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->whereRaw('lower(number) like ?', ['%'.mb_strtolower($search).'%'])
                ->orWhereHas('customer', fn ($customer) => $customer->whereRaw('lower(name) like ?', ['%'.mb_strtolower($search).'%']))))
            ->latest('issue_date')
            ->latest('created_at')
            ->paginate(25)
            ->withQueryString();

        return Inertia::render('billing/index', [
            'type' => $type,
            'filters' => ['status' => $status, 'q' => $search],
            'documents' => $documents->through(fn (BillingDocument $document) => $this->row($document)),
            'totals' => $type === BillingDocument::INVOICE ? $this->invoiceTotals() : null,
            'canManage' => $this->canHere(Permissions::CUSTOMERS_MANAGE),
        ]);
    }

    public function create(Request $request, string $type): Response
    {
        $customerId = $request->string('customer')->toString();

        return Inertia::render('billing/form', [
            'type' => $type,
            'document' => null,
            'defaults' => [
                'customer_id' => Str::isUuid($customerId) && Customer::query()->whereKey($customerId)->where('active', true)->exists() ? $customerId : '',
                'currency' => Money::currency(),
                'issue_date' => CarbonImmutable::today()->toDateString(),
                'due_date' => $type === BillingDocument::INVOICE ? CarbonImmutable::today()->addDays(30)->toDateString() : null,
                'valid_until' => $type === BillingDocument::QUOTATION ? CarbonImmutable::today()->addDays(14)->toDateString() : null,
            ],
            ...$this->formOptions(),
        ]);
    }

    public function store(Request $request, string $type, Billing $billing): RedirectResponse
    {
        $document = $billing->create($type, $this->branchId(), $this->validated($request, $type), $this->member($request));

        return to_route('billing.show', ['document' => $document->id])->with('success', ucfirst($type).' '.$document->number.' saved as a draft.');
    }

    public function show(BillingDocument $document, PrintedDocuments $printed): Response
    {
        $this->ensureHere($document->branch_id);
        $document->load(['lines', 'customer']);
        $canManage = $this->canHere(Permissions::CUSTOMERS_MANAGE);
        $branchId = $this->branchId();

        return Inertia::render('billing/show', [
            'document' => [
                ...$this->row($document),
                'subtotalMinor' => $document->subtotal_minor,
                'taxMinor' => $document->tax_minor,
                'taxPercent' => $document->tax_bps / 100,
                'notes' => $document->notes,
                'reference' => $document->reference,
                'validUntil' => $document->valid_until?->toDateString(),
                'voidReason' => $document->void_reason,
                'customer' => [
                    'id' => $document->customer->id,
                    'name' => $document->customer->name,
                    'phone' => $document->customer->phone,
                ],
                'lines' => $document->lines->map(fn (BillingDocumentLine $line) => [
                    'id' => $line->id,
                    'description' => $line->description,
                    'unit' => $line->unit,
                    'quantity' => rtrim(rtrim(Volume::toLitres($line->quantity_milli), '0'), '.'),
                    'unitPriceMinor' => $line->unit_price_minor,
                    'amountMinor' => $line->amount_minor,
                ]),
                'payments' => $document->payments()->with('recorder:id,name')->latest('occurred_at')->get()->map(fn (CreditEntry $payment) => $this->receiptRow($payment)),
                'quotation' => $document->quotation_id === null ? null : BillingDocument::query()->whereKey($document->quotation_id)->first(['id', 'number']),
                'invoice' => $document->isQuotation() ? BillingDocument::query()->where('quotation_id', $document->id)->where('status', '!=', BillingDocument::VOID)->first(['id', 'number']) : null,
            ],
            'methods' => $canManage ? PaymentMethod::query()->where('branch_id', $branchId)->where('active', true)->where('kind', '!=', PaymentMethod::CREDIT)->orderBy('name')->get(['id', 'name', 'kind']) : [],
            'openShift' => Shift::query()->where('branch_id', $branchId)->where('status', Shift::OPEN)->exists(),
            'canManage' => $canManage,
            'letterhead' => $printed->letterhead(forWeb: true),
            'canBrand' => $this->canBrand(),
        ]);
    }

    public function edit(BillingDocument $document): Response
    {
        $this->ensureHere($document->branch_id);
        abort_unless($document->editable(), 404);
        $document->load('lines');

        return Inertia::render('billing/form', [
            'type' => $document->type,
            'document' => ['id' => $document->id, 'number' => $document->number],
            'defaults' => [
                'customer_id' => $document->customer_id,
                'currency' => $document->currency,
                'issue_date' => $document->issue_date->toDateString(),
                'due_date' => $document->due_date?->toDateString(),
                'valid_until' => $document->valid_until?->toDateString(),
                'tax_percent' => $document->tax_bps === 0 ? '' : rtrim(rtrim(number_format($document->tax_bps / 100, 2, '.', ''), '0'), '.'),
                'reference' => $document->reference ?? '',
                'notes' => $document->notes ?? '',
                'lines' => $document->lines->map(fn (BillingDocumentLine $line) => [
                    'description' => $line->description,
                    'unit' => $line->unit ?? '',
                    'quantity' => rtrim(rtrim(Volume::toLitres($line->quantity_milli), '0'), '.'),
                    'unit_price' => Money::toMajor($line->unit_price_minor, $document->currency),
                ]),
            ],
            ...$this->formOptions(),
        ]);
    }

    public function update(Request $request, BillingDocument $document, Billing $billing): RedirectResponse
    {
        $this->ensureHere($document->branch_id);
        $billing->update($document, $this->validated($request, $document->type), $this->member($request));

        return to_route('billing.show', ['document' => $document->id])->with('success', 'Saved.');
    }

    public function send(Request $request, BillingDocument $document, Billing $billing): RedirectResponse
    {
        $this->ensureHere($document->branch_id);
        $billing->send($document, $this->member($request));

        return back()->with('success', 'Marked as sent to the customer.');
    }

    public function decline(Request $request, BillingDocument $document, Billing $billing): RedirectResponse
    {
        $this->ensureHere($document->branch_id);
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);
        $billing->decline($document, $this->member($request), $this->text($validated['reason'] ?? null));

        return back()->with('success', 'Quotation declined.');
    }

    public function convert(Request $request, BillingDocument $document, Billing $billing): RedirectResponse
    {
        $this->ensureHere($document->branch_id);
        $invoice = $billing->convert($document, $this->member($request));

        return to_route('billing.show', ['document' => $invoice->id])->with('success', 'Invoice '.$invoice->number.' drafted from the quotation. Check it and issue it.');
    }

    public function issue(Request $request, BillingDocument $document, Billing $billing): RedirectResponse
    {
        $this->ensureHere($document->branch_id);
        $billing->issue($document, $this->member($request));

        return back()->with('success', 'Invoice issued: it is now on the customer\'s account.');
    }

    public function void(Request $request, BillingDocument $document, Billing $billing): RedirectResponse
    {
        $this->ensureHere($document->branch_id);
        $validated = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $billing->void($document, $this->member($request), trim($validated['reason']));

        return back()->with('success', 'Invoice voided.');
    }

    public function pay(Request $request, BillingDocument $document, Billing $billing): RedirectResponse
    {
        $this->ensureHere($document->branch_id);
        $validated = $request->validate([
            'amount' => ['required', Money::anyRule()],
            'method_id' => ['required', 'uuid'],
            'reference' => ['nullable', 'string', 'max:128'],
        ]);
        $method = PaymentMethod::query()->whereKey($validated['method_id'])->where('branch_id', $this->branchId())->where('active', true)->first();
        abort_if($method === null || $method->financeMethod() === null, 422);
        $shift = Shift::query()->where('branch_id', $this->branchId())->where('status', Shift::OPEN)->first();

        $payment = $billing->pay(
            $document,
            Money::input($validated['amount'], $document->currency),
            (string) $method->financeMethod(),
            $shift,
            $this->member($request),
            $this->text($validated['reference'] ?? null),
        );

        return back()->with('success', 'Payment recorded. Receipt '.$payment->number.'.')->with('receipt', $payment->id);
    }

    public function receipts(Request $request): Response
    {
        $search = trim($request->string('q')->toString());
        $receipts = CreditEntry::query()
            ->with(['customer:id,name', 'document:id,number', 'recorder:id,name'])
            ->where('branch_id', $this->branchId())
            ->where('kind', CreditEntry::PAYMENT)
            ->when($search !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->whereRaw('lower(number) like ?', ['%'.mb_strtolower($search).'%'])
                ->orWhereHas('customer', fn ($customer) => $customer->whereRaw('lower(name) like ?', ['%'.mb_strtolower($search).'%']))))
            ->latest('occurred_at')
            ->paginate(25)
            ->withQueryString();

        return Inertia::render('billing/receipts', [
            'filters' => ['q' => $search],
            'receipts' => $receipts->through(fn (CreditEntry $payment) => $this->receiptRow($payment)),
        ]);
    }

    public function documentPdf(BillingDocument $document, PrintedDocuments $printed): HttpResponse
    {
        $this->ensureHere($document->branch_id);

        return $printed->pdf($printed->forDocument($document));
    }

    public function documentPrint(BillingDocument $document, PrintedDocuments $printed): HttpResponse
    {
        $this->ensureHere($document->branch_id);

        return $printed->printable($printed->forDocument($document) + [
            'pdfUrl' => route('billing.pdf', ['document' => $document->id]),
            'backUrl' => route('billing.show', ['document' => $document->id]),
        ]);
    }

    public function receiptPdf(CreditEntry $payment, PrintedDocuments $printed): HttpResponse
    {
        $this->ensurePayment($payment);

        return $printed->pdf($printed->forPayment($payment));
    }

    public function receiptPrint(CreditEntry $payment, PrintedDocuments $printed): HttpResponse
    {
        $this->ensurePayment($payment);

        return $printed->printable($printed->forPayment($payment) + [
            'pdfUrl' => route('payment-receipts.pdf', ['payment' => $payment->id]),
            'backUrl' => route('payment-receipts.index'),
        ]);
    }

    public function salePdf(FuelSale $sale, PrintedDocuments $printed): HttpResponse
    {
        $this->ensureHere($sale->branch_id);

        return $printed->pdf($printed->forSale($sale));
    }

    public function salePrint(FuelSale $sale, PrintedDocuments $printed): HttpResponse
    {
        $this->ensureHere($sale->branch_id);

        return $printed->printable($printed->forSale($sale) + [
            'pdfUrl' => route('sales.receipt.pdf', ['sale' => $sale->id]),
            'backUrl' => route('sales.show', ['sale' => $sale->id]),
        ]);
    }

    /**
     * Who may change the logo and letterhead (Settings → Logo & letterhead):
     * the owner or a company-wide station manager, as SettingsController.
     */
    private function canBrand(): bool
    {
        $access = app(CurrentAccess::class)->get();

        return $access !== null && ($access->isOwner || $access->allowsIn(Permissions::STATIONS_MANAGE));
    }

    private function ensurePayment(CreditEntry $payment): void
    {
        $this->ensureHere($payment->branch_id);
        abort_unless($payment->kind === CreditEntry::PAYMENT, 404);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, string $type): array
    {
        $currencies = app(Currencies::class)->acceptedCodes($this->branchId());
        $validated = $request->validate([
            'customer_id' => ['nullable', 'uuid', 'required_without:customer_name'],
            'customer_name' => ['nullable', 'string', 'max:255', 'required_without:customer_id'],
            'currency' => ['required', Rule::in($currencies)],
            'issue_date' => ['required', 'date'],
            'due_date' => [$type === BillingDocument::INVOICE ? 'nullable' : 'prohibited', 'date', 'after_or_equal:issue_date'],
            'valid_until' => [$type === BillingDocument::QUOTATION ? 'nullable' : 'prohibited', 'date', 'after_or_equal:issue_date'],
            'tax_percent' => ['nullable', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
            'reference' => ['nullable', 'string', 'max:128'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:'.Billing::MAX_LINES],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
            'lines.*.unit' => ['nullable', 'string', 'max:16'],
            'lines.*.quantity' => ['required_with:lines.*.description', 'nullable', Volume::rule()],
            'lines.*.unit_price' => ['required_with:lines.*.description', 'nullable', Money::anyRule()],
        ], [
            'customer_id.required_without' => 'Choose a customer or type a new name.',
            'customer_name.required_without' => 'Choose a customer or type a new name.',
            'lines.*.quantity.regex' => 'Enter a quantity with at most 3 decimals.',
            'lines.*.unit_price.regex' => 'Enter a price.',
        ]);

        return [
            ...$validated,
            'tax_percent' => $validated['tax_percent'] ?? '0',
            'reference' => $this->text($validated['reference'] ?? null),
            'notes' => $this->text($validated['notes'] ?? null),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(): array
    {
        $branchId = $this->branchId();

        return [
            'customers' => Customer::query()->where('active', true)->orderBy('name')->get(['id', 'name', 'phone']),
            'currencies' => app(Currencies::class)->accepted($branchId),
            'items' => [
                ...FuelPrice::query()->with('product:id,name')->where('branch_id', $branchId)->whereNull('effective_to')->get()
                    ->map(fn (FuelPrice $price) => [
                        'label' => $price->product->name,
                        'unit' => 'L',
                        'priceMinor' => $price->selling_price_minor,
                        'currency' => $price->currency ?? Money::currency(),
                        'kind' => 'fuel',
                    ]),
                ...ServiceOffering::query()->where('active', true)->orderBy('name')->get()
                    ->map(fn (ServiceOffering $service) => [
                        'label' => $service->name,
                        'unit' => 'job',
                        'priceMinor' => $service->price_minor,
                        'currency' => Money::currency(),
                        'kind' => 'service',
                    ]),
                ...BillingItem::query()->where('active', true)->orderBy('name')->get()
                    ->map(fn (BillingItem $item) => [
                        'label' => $item->name,
                        'unit' => $item->unit ?? '',
                        'priceMinor' => $item->price_minor,
                        'currency' => $item->currency,
                        'kind' => 'item',
                    ]),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(BillingDocument $document): array
    {
        return [
            'id' => $document->id,
            'type' => $document->type,
            'number' => $document->number,
            'status' => $document->status,
            'customerName' => $document->customer?->name,
            'currency' => $document->currency,
            'issueDate' => $document->issue_date->toDateString(),
            'dueDate' => $document->due_date?->toDateString(),
            'totalMinor' => $document->total_minor,
            'paidMinor' => $document->isInvoice() ? $document->paidMinor() : 0,
            'balanceMinor' => $document->balanceMinor(),
            'overdue' => $document->posted() && $document->status !== BillingDocument::PAID && $document->due_date !== null && $document->due_date->isPast() && ! $document->due_date->isToday(),
            'editable' => $document->editable(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function receiptRow(CreditEntry $payment): array
    {
        return [
            'id' => $payment->id,
            'number' => $payment->number,
            'customerId' => $payment->customer_id,
            'customerName' => $payment->customer?->name,
            'invoice' => $payment->document === null ? null : ['id' => $payment->document->id, 'number' => $payment->document->number],
            'amountMinor' => -$payment->amount_minor,
            'currency' => $payment->currency ?? Money::currency(),
            'method' => $payment->method,
            'reference' => $payment->note,
            'receivedBy' => $payment->recorder instanceof User ? $payment->recorder->name : null,
            'at' => $payment->occurred_at->toIso8601String(),
        ];
    }

    /**
     * Outstanding on issued invoices at this station, per currency.
     *
     * @return list<array{currency: string, outstandingMinor: int, overdueMinor: int}>
     */
    private function invoiceTotals(): array
    {
        $open = BillingDocument::query()
            ->where('branch_id', $this->branchId())
            ->where('type', BillingDocument::INVOICE)
            ->whereIn('status', [BillingDocument::ISSUED, BillingDocument::PARTLY_PAID])
            ->get();

        return $open->groupBy('currency')->map(fn ($rows, $currency) => [
            'currency' => (string) $currency,
            'outstandingMinor' => (int) $rows->sum(fn (BillingDocument $row) => $row->balanceMinor()),
            'overdueMinor' => (int) $rows->filter(fn (BillingDocument $row) => $row->due_date !== null && $row->due_date->isBefore(CarbonImmutable::today()))
                ->sum(fn (BillingDocument $row) => $row->balanceMinor()),
        ])->values()->all();
    }
}
