<?php

namespace App\Http\Controllers;

use App\Enums\AccountType;
use App\Enums\BankKind;
use App\Enums\CashFlowActivity;
use App\Finance\Audit;
use App\Finance\Balances;
use App\Finance\Currencies;
use App\Finance\Money;
use App\Models\Account;
use App\Models\DimensionValue;
use App\Models\JournalLine;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The chart of accounts, and each account's ledger.
 */
class AccountController extends Controller
{
    public function index(Balances $balances): Response
    {
        $totals = $balances->totals();

        return Inertia::render('accounts/index', [
            'dimensionKinds' => array_map(fn (string $kind) => ['kind' => $kind, 'label' => DimensionValue::kindLabel($kind)], DimensionValue::enabledKinds()),
            'accounts' => Account::query()->orderBy('code')->get()->map(fn (Account $account) => [
                'id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'type' => $account->type->value,
                'bankKind' => $account->bank_kind?->value,
                'bankName' => $account->bank_name,
                'bankAccountNumber' => $account->bank_account_number,
                'currency' => $account->currency,
                'description' => $account->description,
                'cashFlow' => $account->cash_flow?->value,
                'cashFlowLabel' => $account->cashFlowActivity()?->label(),
                'costNature' => $account->cost_nature,
                'requires' => array_values(array_filter(DimensionValue::KINDS, $account->requires(...))),
                'system' => $account->system_key !== null,
                'active' => $account->active,
                'balanceMinor' => $account->type->balance($totals[$account->id]['debits'] ?? 0, $totals[$account->id]['credits'] ?? 0),
            ]),
            'types' => array_map(fn (AccountType $type) => ['value' => $type->value, 'label' => $type->label()], AccountType::cases()),
            'bankKinds' => array_map(fn (BankKind $kind) => ['value' => $kind->value, 'label' => $kind->label()], BankKind::cases()),
            'cashFlows' => array_map(fn (CashFlowActivity $activity) => ['value' => $activity->value, 'label' => $activity->label()], CashFlowActivity::cases()),
        ]);
    }

    /**
     * The account's ledger for a period: every line, with the running balance.
     */
    public function show(Request $request, Account $account): Response
    {
        [$from, $to] = $this->period($request, CarbonImmutable::today()->startOfYear());

        $before = JournalLine::query()
            ->where('account_id', $account->id)
            ->whereHas('journal', fn ($query) => $query->whereDate('entry_date', '<', $from))
            ->selectRaw('COALESCE(SUM(debit_minor), 0) AS debits, COALESCE(SUM(credit_minor), 0) AS credits')
            ->toBase()
            ->first();
        $opening = $account->type->balance((int) ($before->debits ?? 0), (int) ($before->credits ?? 0));

        $lines = JournalLine::query()
            ->where('journal_lines.account_id', $account->id)
            ->join('journals', 'journals.id', '=', 'journal_lines.journal_id')
            ->whereDate('journals.entry_date', '>=', $from)
            ->whereDate('journals.entry_date', '<=', $to)
            ->orderBy('journals.entry_date')
            ->orderBy('journals.number')
            ->orderBy('journal_lines.position')
            ->select('journal_lines.*', 'journals.number', 'journals.entry_date', 'journals.memo', 'journals.source_app', 'journals.source_type')
            ->get();

        $balance = $opening;
        $entries = [];
        foreach ($lines as $line) {
            $balance += $account->type->balance($line->debit_minor, $line->credit_minor);
            $entries[] = [
                'id' => $line->id,
                'journalId' => $line->journal_id,
                'number' => (string) $line->getAttribute('number'),
                'date' => substr((string) $line->getAttribute('entry_date'), 0, 10),
                'memo' => (string) $line->getAttribute('memo'),
                'description' => $line->description,
                'source' => (string) $line->getAttribute('source_app'),
                'debitMinor' => $line->debit_minor,
                'creditMinor' => $line->credit_minor,
                'balanceMinor' => $balance,
            ];
        }

        return Inertia::render('accounts/show', [
            'account' => [
                'id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'type' => $account->type->value,
                'typeLabel' => $account->type->label(),
                'bankKind' => $account->bank_kind?->label(),
                'currency' => $account->currency,
                'active' => $account->active,
            ],
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'openingMinor' => $opening,
            'closingMinor' => $balance,
            'entries' => $entries,
        ]);
    }

    public function store(Request $request, Audit $audit): RedirectResponse
    {
        $account = new Account($this->validated($request));
        DB::transaction(function () use ($account, $audit) {
            $account->save();
            $audit->record('account.added', $account, null, Arr::except($account->attributesToArray(), ['id', 'organization_id', 'created_at', 'updated_at']));
        });

        return back()->with('success', "Account {$account->label()} added.");
    }

    public function update(Request $request, Account $account, Audit $audit): RedirectResponse
    {
        $data = $this->validated($request, $account);

        $used = $account->lines()->exists();
        if ($used && $data['type'] !== $account->type->value) {
            throw ValidationException::withMessages(['type' => 'An account with postings keeps its type.']);
        }
        if ($used && $data['currency'] !== $account->currency) {
            throw ValidationException::withMessages(['currency' => 'An account with postings keeps its currency.']);
        }
        if ($account->system_key !== null && ($data['type'] !== $account->type->value || ! $data['active'] || ($data['bank_kind'] ?? null) !== $account->bank_kind?->value)) {
            throw ValidationException::withMessages(['active' => 'Finance posts to this account automatically: it stays open, with its type.']);
        }

        // Bank details among them: what changed, before and after.
        $account->fill($data);
        $changed = array_keys(Arr::except($account->getDirty(), ['updated_at']));
        DB::transaction(function () use ($account, $audit, $changed) {
            $before = Arr::only($account->getRawOriginal(), $changed);
            $account->save();
            if ($changed !== []) {
                $audit->record('account.changed', $account, $before, Arr::only($account->getAttributes(), $changed));
            }
        });

        return back()->with('success', "Account {$account->label()} saved.");
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Account $account = null): array
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:16', 'regex:/^[A-Za-z0-9.-]+$/', Rule::unique('accounts', 'code')->where('organization_id', $this->organizationId())->ignore($account?->id)],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::enum(AccountType::class)],
            'bank_kind' => ['nullable', Rule::enum(BankKind::class)],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'bank_account_number' => ['nullable', 'string', 'max:64'],
            'currency' => ['nullable', 'string', 'size:3', 'alpha'],
            'description' => ['nullable', 'string', 'max:255'],
            'cash_flow' => ['nullable', Rule::enum(CashFlowActivity::class)],
            'cost_nature' => ['nullable', Rule::in(['direct', 'indirect'])],
            ...array_fill_keys(array_map(fn (string $kind) => "requires_{$kind}", DimensionValue::KINDS), ['sometimes', 'boolean']),
            'active' => ['sometimes', 'boolean'],
        ]);
        $balanceSheet = ! in_array($data['type'], [AccountType::Revenue->value, AccountType::Expense->value], true) && ($data['bank_kind'] ?? null) === null;

        if (($data['bank_kind'] ?? null) !== null && $data['type'] !== AccountType::Asset->value) {
            throw ValidationException::withMessages(['bank_kind' => 'Bank and cash accounts are assets.']);
        }

        // Only bank and cash accounts are held in another currency, and only
        // with the plan feature (without it, an account keeps its currency).
        $currency = $account?->currency;
        if (Currencies::enabled()) {
            $currency = ($data['bank_kind'] ?? null) === null || ($data['currency'] ?? null) === null ? null : strtoupper((string) $data['currency']);
            if ($currency === Money::currency()) {
                $currency = null;
            }
            if ($currency !== null) {
                Currencies::check($currency);
            }
        }

        // Only the kinds in use are on the form: a kind switched off keeps what it had.
        $requires = [];
        foreach (DimensionValue::enabledKinds() as $kind) {
            $requires["requires_{$kind}"] = (bool) ($data["requires_{$kind}"] ?? false);
        }

        return [
            'code' => $data['code'],
            'name' => $data['name'],
            'type' => $data['type'],
            'bank_kind' => $data['bank_kind'] ?? null,
            'bank_name' => ($data['bank_kind'] ?? null) === null ? null : ($data['bank_name'] ?? null),
            'bank_account_number' => ($data['bank_kind'] ?? null) === null ? null : ($data['bank_account_number'] ?? null),
            'currency' => $currency,
            'description' => $data['description'] ?? null,
            // Only balance sheet accounts other than banks are classified.
            'cash_flow' => $balanceSheet ? ($data['cash_flow'] ?? null) : null,
            // Only expense accounts are direct or indirect (RFQ 5.2.11).
            'cost_nature' => $data['type'] === AccountType::Expense->value ? ($data['cost_nature'] ?? null) : null,
            'active' => (bool) ($data['active'] ?? true),
        ] + $requires;
    }
}
