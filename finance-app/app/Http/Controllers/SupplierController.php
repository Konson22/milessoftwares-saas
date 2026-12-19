<?php

namespace App\Http\Controllers;

use App\Finance\Audit;
use App\Finance\Money;
use App\Finance\SupplierAccounts;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Supplier;
use App\Models\SupplierCredit;
use App\Models\SupplierPayment;
use App\Models\WithholdingRate;
use App\Support\XlsxExport;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Suppliers and what is owed to each.
 */
class SupplierController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));

        $suppliers = Supplier::query()
            ->when($search !== '', fn ($query) => $query->whereLike('name', "%{$search}%"))
            ->withSum('bills', 'total_minor')
            ->withSum('bills', 'paid_minor')
            ->withCount('bills')
            ->orderBy('name')
            ->get();

        return Inertia::render('suppliers/index', [
            'search' => $search,
            'suppliers' => $suppliers->map(fn (Supplier $supplier) => [
                'id' => $supplier->id,
                'name' => $supplier->name,
                'email' => $supplier->email,
                'phone' => $supplier->phone,
                'source' => $supplier->source_app,
                'bills' => (int) $supplier->getAttribute('bills_count'),
                'outstandingMinor' => (int) $supplier->getAttribute('bills_sum_total_minor') - (int) $supplier->getAttribute('bills_sum_paid_minor'),
            ]),
        ]);
    }

    public function show(Supplier $supplier): Response
    {
        $bills = $supplier->bills()->orderByDesc('bill_date')->orderByDesc('number')->get();
        $payments = $supplier->payments()->with('account')->orderByDesc('paid_on')->orderByDesc('number')->get();

        return Inertia::render('suppliers/show', [
            'supplier' => [
                'id' => $supplier->id,
                'name' => $supplier->name,
                'email' => $supplier->email,
                'phone' => $supplier->phone,
                'paymentTermsDays' => $supplier->payment_terms_days,
                'bank' => $supplier->bank_details['bank'] ?? null,
                'accountName' => $supplier->bank_details['account_name'] ?? null,
                'accountNumber' => $supplier->maskedAccountNumber(),
                'withholdingRateId' => $supplier->withholding_rate_id,
                'source' => $supplier->source_app,
                'outstandingMinor' => (int) $bills->sum(fn (Bill $bill) => $bill->outstanding()),
            ],
            'bills' => $bills->map(fn (Bill $bill) => BillController::row($bill)),
            'payments' => $payments->map(fn (SupplierPayment $payment) => SupplierPaymentController::row($payment) + ['onAccountMinor' => SupplierAccounts::onAccount($payment)]),
            // Bills amounts on account can be set against (books' currency).
            'openBills' => $bills->filter(fn (Bill $bill) => $bill->currency === null && $bill->outstanding() > 0)->map(fn (Bill $bill) => ['id' => $bill->id, 'number' => $bill->number, 'outstandingMinor' => $bill->outstanding()])->values(),
            'accounts' => $this->accountOptions(bank: false),
            'dimensions' => $this->dimensionOptions(),
            'today' => CarbonImmutable::today()->toDateString(),
            'withholdingRates' => WithholdingRate::query()->where('active', true)->orderBy('code')->get()->map(fn (WithholdingRate $rate) => ['id' => $rate->id, 'label' => "{$rate->label()} {$rate->name}"]),
            'credits' => SupplierCredit::query()->where('supplier_id', $supplier->id)->with('bill:id,number')->orderByDesc('credited_on')->get()->map(fn (SupplierCredit $credit) => [
                'id' => $credit->id,
                'number' => $credit->number,
                'creditedOn' => $credit->credited_on->toDateString(),
                'billId' => $credit->bill_id,
                'billNumber' => $credit->bill?->number,
                'totalMinor' => $credit->total_minor,
                'unappliedMinor' => $credit->unapplied(),
                'reason' => $credit->reason,
                'journalId' => $credit->journal_id,
            ]),
        ]);
    }

    /**
     * The supplier's statement over a period (?export=1: XLSX).
     */
    public function statement(Request $request, Supplier $supplier, SupplierAccounts $accounts): Response|StreamedResponse
    {
        [$from, $to] = $this->period($request, CarbonImmutable::today()->startOfYear());
        $statement = $accounts->statement($supplier, $from, $to);
        if ($request->boolean('export')) {
            return XlsxExport::download("statement-{$supplier->name}-{$from->toDateString()}-{$to->toDateString()}", [
                'Date' => 'date', 'Type' => 'type', 'Number' => 'number', 'Details' => 'description', 'Charged' => 'chargeMinor', 'Paid or credited' => 'paymentMinor', 'Balance' => 'balanceMinor',
            ], [['date' => $from->toDateString(), 'type' => 'Opening balance', 'number' => '', 'description' => null, 'chargeMinor' => 0, 'paymentMinor' => 0, 'balanceMinor' => $statement['openingMinor']], ...$statement['rows']]);
        }

        return Inertia::render('suppliers/statement', [
            'supplier' => ['id' => $supplier->id, 'name' => $supplier->name, 'email' => $supplier->email, 'phone' => $supplier->phone],
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
        ] + $statement);
    }

    public function debitNote(Request $request, Supplier $supplier, SupplierAccounts $accounts): RedirectResponse
    {
        $data = $request->validate([
            'credited_on' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:255'],
            'bill_id' => ['nullable', 'uuid', $this->ours('bills')],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.account_id' => ['required', 'uuid', $this->openAccount(bank: false)],
            'lines.*.description' => ['required', 'string', 'max:255'],
            'lines.*.amount' => ['required', 'string', Money::rule(), 'not_regex:/^0+(\.0+)?$/'],
            ...$this->lineDimensionRules(),
        ]);
        $chosen = Account::query()->whereIn('id', array_column($data['lines'], 'account_id'))->get()->keyBy('id');
        $dimensions = $this->chosenDimensions($data['lines']);
        $lines = array_map(fn (array $line, int|string $i) => [
            'account' => $chosen->get($line['account_id']) ?? abort(422),
            'description' => (string) $line['description'],
            'amount_minor' => $this->amountIn((string) $line['amount'], null, "lines.{$i}.amount"),
        ] + $this->lineDimensions($line, $dimensions), $data['lines'], array_keys($data['lines']));
        $bill = isset($data['bill_id']) ? Bill::query()->findOrFail((string) $data['bill_id']) : null;

        $note = $accounts->debitNote($supplier, CarbonImmutable::parse((string) $data['credited_on']), $lines, (string) $data['reason'], $bill, $this->user($request));

        return back()->with('success', "Debit note {$note->number} recorded.");
    }

    public function applyCredit(Request $request, SupplierCredit $credit, SupplierAccounts $accounts): RedirectResponse
    {
        [$bill, $amount] = $this->application($request);
        $accounts->applyCredit($credit, $bill, $amount, $this->user($request));

        return back()->with('success', "{$credit->number} set against bill {$bill->number}.");
    }

    public function applyPayment(Request $request, SupplierPayment $payment, SupplierAccounts $accounts): RedirectResponse
    {
        [$bill, $amount] = $this->application($request);
        $accounts->applyPayment($payment, $bill, $amount, $this->user($request));

        return back()->with('success', "{$payment->number} set against bill {$bill->number}.");
    }

    /**
     * @return array{0: Bill, 1: int}
     */
    private function application(Request $request): array
    {
        $data = $request->validate([
            'bill_id' => ['required', 'uuid', $this->ours('bills')],
            'amount' => ['required', 'string', Money::rule()],
        ]);

        return [Bill::query()->findOrFail((string) $data['bill_id']), $this->amountIn((string) $data['amount'], null)];
    }

    public function store(Request $request, Audit $audit): RedirectResponse
    {
        $supplier = Supplier::query()->create($this->validated($request));
        $this->saveBankDetails($request, $supplier, $audit);

        return redirect()->route('suppliers.show', $supplier)->with('success', "Supplier {$supplier->name} added.");
    }

    public function update(Request $request, Supplier $supplier, Audit $audit): RedirectResponse
    {
        $supplier->update($this->validated($request));
        $this->saveBankDetails($request, $supplier, $audit);

        return back()->with('success', "Supplier {$supplier->name} saved.");
    }

    /**
     * Bank, account name and number (encrypted). A blank field is left as it was, so the
     * hidden number is not lost by saving the rest; the audit trail records that
     * the details changed, never what they are.
     */
    private function saveBankDetails(Request $request, Supplier $supplier, Audit $audit): void
    {
        $data = $request->validate([
            'bank' => ['nullable', 'string', 'max:120'],
            'account_name' => ['nullable', 'string', 'max:120'],
            'account_number' => ['nullable', 'string', 'max:64'],
        ]);
        $given = array_filter(array_map(fn ($value) => is_string($value) ? trim($value) : null, $data), fn ($value) => $value !== null && $value !== '');
        $details = [...($supplier->bank_details ?? []), ...$given];
        if ($details === ($supplier->bank_details ?? [])) {
            return;
        }

        $supplier->update(['bank_details' => $details]);
        $audit->record('supplier.bank_details_changed', $supplier, null, null, $this->user($request));
    }

    /**
     * @return array{name: string, email: string|null, phone: string|null, payment_terms_days: int|null, withholding_rate_id: string|null}
     */
    private function validated(Request $request): array
    {
        /** @var array{name: string, email?: string|null, phone?: string|null, payment_terms_days?: int|string|null, withholding_rate_id?: string|null} $data */
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'withholding_rate_id' => ['nullable', 'uuid', $this->ours('withholding_rates')],
        ]);

        return ['name' => $data['name'], 'email' => $data['email'] ?? null, 'phone' => $data['phone'] ?? null, 'payment_terms_days' => isset($data['payment_terms_days']) ? (int) $data['payment_terms_days'] : null, 'withholding_rate_id' => $data['withholding_rate_id'] ?? null];
    }
}
