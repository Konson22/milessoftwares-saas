<?php

namespace App\Http\Controllers;

use App\Finance\Attachments;
use App\Finance\BillApprovals;
use App\Finance\Currencies;
use App\Finance\Money;
use App\Finance\Payables;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillDraft;
use App\Models\BillPayment;
use App\Models\DimensionValue;
use App\Models\Supplier;
use App\Models\SupplierCredit;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Supplier bills: entered here, or received from products.
 */
class BillController extends Controller
{
    public const STATUSES = ['unpaid', 'overdue', 'paid', 'all'];

    /**
     * @return array<string, mixed>
     */
    public static function row(Bill $bill): array
    {
        return [
            'id' => $bill->id,
            'number' => $bill->number,
            'supplier' => $bill->relationLoaded('supplier') ? $bill->supplier->name : null,
            'supplierReference' => $bill->supplier_reference,
            'source' => $bill->source_app,
            'billDate' => $bill->bill_date->toDateString(),
            'dueOn' => $bill->due_on?->toDateString(),
            'totalMinor' => $bill->total_minor,
            'currency' => $bill->currency,
            'exchangeRate' => $bill->exchange_rate === null ? null : Currencies::normalize((string) $bill->exchange_rate),
            'currencyTotalMinor' => $bill->currency_total_minor,
            'currencyOutstandingMinor' => $bill->currency === null ? null : $bill->currencyOutstanding(),
            'paidMinor' => $bill->paid_minor,
            'outstandingMinor' => $bill->outstanding(),
            'status' => $bill->status(),
        ];
    }

    public function index(Request $request): Response
    {
        $status = in_array($request->query('status'), self::STATUSES, true) ? (string) $request->query('status') : 'unpaid';
        $search = trim((string) $request->query('search', ''));

        $bills = Bill::query()
            ->with('supplier')
            ->when($status === 'unpaid', fn ($query) => $query->whereColumn('paid_minor', '<', 'total_minor'))
            ->when($status === 'overdue', fn ($query) => $query->whereColumn('paid_minor', '<', 'total_minor')->whereDate('due_on', '<', CarbonImmutable::today()))
            ->when($status === 'paid', fn ($query) => $query->whereColumn('paid_minor', '>=', 'total_minor'))
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->whereLike('number', "%{$search}%")
                ->orWhereLike('supplier_reference', "%{$search}%")
                ->orWhereHas('supplier', fn ($query) => $query->whereLike('name', "%{$search}%"))))
            ->orderByDesc('bill_date')
            ->orderByDesc('number')
            ->limit(500)
            ->get();

        return Inertia::render('bills/index', [
            'status' => $status,
            'search' => $search,
            'bills' => $bills->map(fn (Bill $bill) => self::row($bill)),
            'outstandingMinor' => (int) Bill::query()->selectRaw('COALESCE(SUM(total_minor - paid_minor), 0) AS owed')->value('owed'),
        ]);
    }

    public function show(Bill $bill): Response
    {
        $bill->load('supplier');
        $payments = BillPayment::query()
            ->where('bill_id', $bill->id)
            ->join('supplier_payments', 'supplier_payments.id', '=', 'bill_payments.supplier_payment_id')
            ->orderBy('supplier_payments.paid_on')
            ->get(['bill_payments.amount_minor', 'supplier_payments.number', 'supplier_payments.paid_on', 'supplier_payments.journal_id']);

        return Inertia::render('bills/show', [
            'attachments' => app(Attachments::class)->listFor($bill),
            'canAttach' => Attachments::canAdd(request()->user(), 'bills'),
            'bill' => self::row($bill) + [
                'supplierId' => $bill->supplier_id,
                'taxMinor' => $bill->tax_minor,
                'memo' => $bill->memo,
                'journalId' => $bill->journal_id,
                'lines' => $bill->lines,
            ],
            'credits' => SupplierCredit::query()->where('bill_id', $bill->id)->orderBy('credited_on')->get()->map(fn (SupplierCredit $credit) => [
                'number' => $credit->number,
                'creditedOn' => $credit->credited_on->toDateString(),
                'amountMinor' => $credit->applied_minor,
                'reason' => $credit->reason,
                'journalId' => $credit->journal_id,
            ]),
            'payments' => $payments->map(fn (BillPayment $payment) => [
                'number' => (string) $payment->getAttribute('number'),
                'paidOn' => substr((string) $payment->getAttribute('paid_on'), 0, 10),
                'amountMinor' => $payment->amount_minor,
                'currencyAmountMinor' => $payment->currency_amount_minor,
                'journalId' => (string) $payment->getAttribute('journal_id'),
            ]),
        ]);
    }

    public function create(Request $request, BillApprovals $approvals): Response
    {
        // Correcting a bill returned to whoever entered it: the form starts from it.
        $corrects = is_string($request->query('corrects')) && Str::isUuid($request->query('corrects')) ? BillDraft::query()->find($request->query('corrects')) : null;
        if ($corrects !== null) {
            $approvals->correctable($corrects, $this->user($request));
        }
        $workspace = Workspace::current();

        return Inertia::render('bills/create', [
            // Whether it will wait for approval (the server decides again).
            'approval' => $workspace?->bill_approval === true ? ['thresholdMinor' => $workspace->bill_approval_threshold_minor] : null,
            'corrects' => $corrects === null ? null : [
                'id' => $corrects->id,
                'number' => $corrects->number,
                'note' => $corrects->review_note,
                'billDate' => $corrects->bill_date->toDateString(),
                'dueOn' => $corrects->due_on?->toDateString(),
                'supplierReference' => $corrects->supplier_reference,
                'memo' => $corrects->memo,
                'currency' => $corrects->currency,
                'rate' => $corrects->exchange_rate === null ? null : Currencies::normalize((string) $corrects->exchange_rate),
                'tax' => $corrects->tax_minor === 0 ? '' : Money::toMajor($corrects->tax_minor),
                'lines' => array_map(fn (array $line) => [
                    'accountId' => $line['account_id'],
                    'description' => $line['description'],
                    'amount' => Money::toMajor((int) $line['amount_minor']),
                    'taxCodeId' => $line['tax_code_id'] ?? '',
                    // kind => value id; an object even when empty.
                    'dims' => (object) array_filter(array_combine(DimensionValue::KINDS, array_map(fn (string $kind) => $line[DimensionValue::column($kind)] ?? null, DimensionValue::KINDS))),
                ], $corrects->lines),
            ],
            'suppliers' => Supplier::query()->orderBy('name')->get(['id', 'name']),
            'supplierId' => $corrects->supplier_id ?? $request->query('supplier'),
            'accounts' => $this->accountOptions(bank: false),
            'taxCodes' => $this->taxCodeOptions('purchases'),
            'dimensions' => $this->dimensionOptions(),
            'currencies' => $this->currencyOptions(),
            'today' => CarbonImmutable::today()->toDateString(),
        ]);
    }

    public function store(Request $request, Payables $payables, BillApprovals $approvals): RedirectResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'uuid', $this->ours('suppliers')],
            'bill_date' => ['required', 'date_format:Y-m-d'],
            'due_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:bill_date'],
            'supplier_reference' => ['nullable', 'string', 'max:64'],
            'memo' => ['nullable', 'string', 'max:255'],
            'budget_override' => ['nullable', 'string', 'max:500'],
            'tax' => ['nullable', 'string', Money::rule()],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.account_id' => ['required', 'uuid', $this->openAccount(bank: false)],
            'lines.*.description' => ['required', 'string', 'max:255'],
            'lines.*.amount' => ['required', 'string', Money::rule(), 'not_regex:/^0+(\.0+)?$/'],
            'lines.*.tax_code_id' => ['nullable', 'uuid', $this->taxCodeRule('purchases')],
            ...$this->lineDimensionRules(),
            ...$this->currencyRules(),
            'corrects' => ['nullable', 'uuid', $this->ours('bill_drafts')],
        ]);
        $billDate = CarbonImmutable::parse($data['bill_date']);
        $foreign = $this->foreignTerms($data, $billDate);
        $currency = $foreign['currency'] ?? null;
        $user = $this->user($request);
        $corrects = isset($data['corrects']) ? BillDraft::query()->findOrFail((string) $data['corrects']) : null;

        $accounts = Account::query()->whereIn('id', array_column($data['lines'], 'account_id'))->get()->keyBy('id');
        $taxCodes = $this->chosenTaxCodes($data['lines']);
        $dimensions = $this->chosenDimensions($data['lines']);
        $supplier = Supplier::query()->findOrFail((string) $data['supplier_id']);
        // Without a due date, the supplier's payment terms set it.
        $dueOn = match (true) {
            isset($data['due_on']) => CarbonImmutable::parse($data['due_on']),
            $supplier->payment_terms_days !== null => $billDate->addDays($supplier->payment_terms_days),
            default => null,
        };
        $lines = array_map(fn (array $line, int|string $i) => [
            'account' => $accounts->get($line['account_id']) ?? abort(422),
            'description' => $line['description'],
            'amount_minor' => $this->amountIn($line['amount'], $currency, "lines.{$i}.amount"),
            'tax_code' => isset($line['tax_code_id']) ? $taxCodes->get($line['tax_code_id']) : null,
        ] + $this->lineDimensions($line, $dimensions), $data['lines'], array_keys($data['lines']));
        $tax = ($data['tax'] ?? '') === '' ? 0 : $this->amountIn($data['tax'], $currency, 'tax');

        // Waits for someone else's approval first, outside the books (BillApprovals); a correction always does.
        if ($corrects !== null || $approvals->required(BillApprovals::booksTotal($lines, $tax, $foreign))) {
            $draft = $approvals->submit($supplier, $billDate, $dueOn, $data['supplier_reference'] ?? null, $lines, $tax, $data['memo'] ?? null, $user, $foreign, $corrects);

            return redirect()->route('bill-approvals.index')->with('success', "{$draft->number} is waiting for approval; it is recorded once someone else approves it.");
        }

        $bill = $payables->recordBill($supplier, $billDate, $dueOn, $data['supplier_reference'] ?? null, $lines, $tax, $data['memo'] ?? null, $user, $foreign, $data['budget_override'] ?? null);

        return redirect()->route('bills.show', $bill)->with('success', "Bill {$bill->number} recorded.");
    }
}
