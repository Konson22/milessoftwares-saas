<?php

namespace App\Http\Controllers;

use App\Finance\Attachments;
use App\Finance\Currencies;
use App\Finance\GrantEligibility;
use App\Finance\Grants;
use App\Finance\Money;
use App\Finance\UnsupportedSpending;
use App\Models\Account;
use App\Models\DimensionValue;
use App\Models\Donor;
use App\Models\Grant;
use App\Models\GrantEligibilityRule;
use App\Models\GrantReceipt;
use App\Models\GrantRecognition;
use App\Support\XlsxExport;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Donors and grants: agreements, money received, income recognised as it
 * is spent, and where each grant stands (App\Finance\Grants).
 */
class GrantController extends Controller
{
    public function index(Grants $grants): Response
    {
        return Inertia::render('grants/index', [
            'grants' => Grant::query()->with(['dimension', 'donor'])->orderBy('created_at')->get()->map(fn (Grant $grant) => $this->row($grant) + $grants->position($grant)),
            'donors' => Donor::query()->orderBy('name')->get(['id', 'name']),
            'enabled' => in_array(DimensionValue::GRANT, DimensionValue::enabledKinds(), true),
            'currencies' => $this->currencyOptions(),
            'books' => Money::currency(),
            'today' => CarbonImmutable::today()->toDateString(),
        ]);
    }

    /**
     * The donor's report for a period (?export=1: XLSX).
     */
    public function report(Request $request, Grant $grant, Grants $grants, UnsupportedSpending $unsupported, GrantEligibility $eligibility): Response|StreamedResponse
    {
        [$from, $to] = $this->period($request, $grant->starts_on ?? CarbonImmutable::today()->startOfYear());
        $export = $request->boolean('export');
        $grant->load(['dimension', 'donor']);
        $report = $grants->donorReport($grant, $from, $to);

        if ($export) {
            $columns = ['Account' => 'code', 'Name' => 'name', 'Period' => 'periodMinor', 'To date' => 'toDateMinor'];
            if ($grant->currency !== null) {
                $columns += ["Period ({$grant->currency})" => 'periodInGrantMinor', "To date ({$grant->currency})" => 'toDateInGrantMinor'];
            }

            return XlsxExport::download("grant-{$grant->dimension->code}-{$from->toDateString()}-{$to->toDateString()}", $columns, $report['rows']);
        }

        return Inertia::render('grants/report', [
            'grant' => $this->row($grant),
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'books' => Money::currency(),
            'unsupported' => $unsupported->forGrant($grant->dimension_value_id, $from, $to),
            'ineligible' => $eligibility->review($grant, $from, $to),
            'rules' => GrantEligibilityRule::query()->where('grant_id', $grant->id)->with('account')->orderBy('created_at')->get()->map(fn (GrantEligibilityRule $rule) => ['id' => $rule->id, 'kind' => $rule->kind, 'account' => $rule->account === null ? null : "{$rule->account->code} {$rule->account->name}", 'amountMinor' => $rule->amount_minor, 'note' => $rule->note]),
            'expenseAccounts' => Account::query()->where('type', 'expense')->where('active', true)->orderBy('code')->get()->map(fn (Account $account) => ['id' => $account->id, 'label' => $account->label()]),
            'canManage' => $request->user()->can(Grants::PERMISSION),
        ] + $report);
    }

    /**
     * Grant funds over a period: deferred income and restricted funds
     * (?export=deferred|restricted: XLSX).
     */
    public function funds(Request $request, Grants $grants): Response|StreamedResponse
    {
        $request->validate(['export' => ['nullable', Rule::in(['deferred', 'restricted'])]]);
        [$from, $to] = $this->period($request, CarbonImmutable::today()->startOfYear());
        $funds = $grants->funds($from, $to);
        $range = "{$from->toDateString()}-{$to->toDateString()}";
        $label = ['Grant' => 'code', 'Title' => 'title', 'Donor' => 'donor'];

        return match ($request->query('export')) {
            'deferred' => XlsxExport::download("grant-deferred-income-{$range}", $label + [
                'Opening' => 'openingMinor', 'Received' => 'receivedMinor', 'Refunded' => 'refundedMinor', 'Recognised' => 'recognisedMinor', 'Closing' => 'closingMinor',
            ], $funds['deferred']),
            'restricted' => XlsxExport::download("grant-restricted-funds-{$range}", $label + [
                'Opening' => 'openingMinor', 'Contributions' => 'contributionsMinor', 'Released' => 'releasedMinor', 'Closing' => 'closingMinor',
            ], $funds['restricted']),
            default => Inertia::render('grants/funds', ['from' => $from->toDateString(), 'to' => $to->toDateString()] + $funds),
        };
    }

    public function show(Grant $grant, Grants $grants): Response
    {
        $grant->load(['dimension', 'donor']);

        return Inertia::render('grants/show', [
            'attachments' => app(Attachments::class)->listFor($grant),
            'canAttach' => Attachments::canAdd(request()->user(), 'grants'),
            'grant' => $this->row($grant) + $grants->position($grant),
            'receipts' => GrantReceipt::query()->where('grant_id', $grant->id)->orderBy('received_on')->get()->map(fn (GrantReceipt $receipt) => [
                'id' => $receipt->id,
                'receivedOn' => $receipt->received_on->toDateString(),
                'amountMinor' => $receipt->amount_minor,
                'currency' => $receipt->currency,
                'currencyAmountMinor' => $receipt->currency_amount_minor,
                'rate' => $receipt->exchange_rate === null ? null : Currencies::normalize((string) $receipt->exchange_rate),
                'grantAmountMinor' => $receipt->grant_amount_minor,
                'reference' => $receipt->reference,
                'journalId' => $receipt->journal_id,
            ]),
            'instalments' => $grants->instalments($grant, CarbonImmutable::today()),
            'recognitions' => GrantRecognition::query()->where('grant_id', $grant->id)->orderBy('as_of')->get()->map(fn (GrantRecognition $recognition) => [
                'id' => $recognition->id,
                'asOf' => $recognition->as_of->toDateString(),
                'amountMinor' => $recognition->amount_minor,
                'journalId' => $recognition->journal_id,
            ]),
            'banks' => Account::query()->banks()->where('active', true)
                ->when(! Currencies::enabled(), fn ($query) => $query->whereNull('currency'))
                ->orderBy('code')->get()->map(fn (Account $account) => ['id' => $account->id, 'label' => $account->label(), 'currency' => $account->currency]),
            'today' => CarbonImmutable::today()->toDateString(),
        ]);
    }

    public function storeDonor(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160', Rule::unique('donors', 'name')->where('organization_id', $this->organizationId())],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
        ]);
        $donor = Donor::query()->create($data);

        return back()->with('success', "Donor {$donor->name} added.");
    }

    public function store(Request $request, Grants $grants): RedirectResponse
    {
        $data = $request->validate([
            'donor_id' => ['required', 'uuid', $this->ours('donors')],
            'code' => ['required', 'string', 'max:32'],
            'title' => ['required', 'string', 'max:120'],
            'currency' => ['nullable', 'string', 'size:3', 'alpha'],
            'agreement' => ['required', 'string'],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'recognition' => ['required', Rule::in(Grant::RECOGNITIONS)],
        ]);
        $currency = ($data['currency'] ?? '') === '' || strtoupper((string) $data['currency']) === Money::currency() ? null : strtoupper((string) $data['currency']);

        $grant = $grants->create(
            Donor::query()->findOrFail((string) $data['donor_id']),
            trim((string) $data['code']),
            trim((string) $data['title']),
            $this->amountIn((string) $data['agreement'], $currency, 'agreement'),
            isset($data['starts_on']) ? CarbonImmutable::parse($data['starts_on']) : null,
            isset($data['ends_on']) ? CarbonImmutable::parse($data['ends_on']) : null,
            (string) $data['recognition'],
            $this->user($request),
            $currency,
        );

        return redirect()->route('grants.show', $grant)->with('success', "Grant {$data['code']} added.");
    }

    public function receive(Request $request, Grant $grant, Grants $grants): RedirectResponse
    {
        [$on, $account, $amount, $reference, $rate] = $this->money($request, $grant);
        $grants->receive($grant, $on, $account, $amount, $reference, $this->user($request), $rate);

        return back()->with('success', 'Grant money recorded.');
    }

    public function refund(Request $request, Grant $grant, Grants $grants): RedirectResponse
    {
        [$on, $account, $amount, $reference, $rate] = $this->money($request, $grant);
        $grants->refund($grant, $on, $account, $amount, $reference, $this->user($request), $rate);

        return back()->with('success', 'Refund to the donor recorded.');
    }

    public function schedule(Request $request, Grant $grant, Grants $grants): RedirectResponse
    {
        $data = $request->validate([
            'instalments' => ['nullable', 'array', 'max:60'],
            'instalments.*.due_on' => ['required', 'date_format:Y-m-d'],
            'instalments.*.amount' => ['required', 'string', 'not_regex:/^0+(\.0+)?$/'],
            'instalments.*.note' => ['nullable', 'string', 'max:200'],
        ]);
        $grants->schedule($grant, array_values(array_map(fn (array $row) => [
            'due_on' => CarbonImmutable::parse($row['due_on']),
            'amount_minor' => $this->amountIn((string) $row['amount'], $grant->currency, 'instalments'),
            'note' => $row['note'] ?? null,
        ], $data['instalments'] ?? [])), $this->user($request));

        return back()->with('success', 'Payment schedule saved.');
    }

    public function close(Request $request, Grant $grant, Grants $grants): RedirectResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']]);
        $grants->close($grant, $data['note'], $this->user($request));

        return back()->with('success', 'Grant closed.');
    }

    /**
     * A receipt or refund as typed: the day, the account, the amount in the
     * grant's currency (else the account's), a reference and, for another
     * currency, a rate.
     *
     * @return array{0: CarbonImmutable, 1: Account, 2: int, 3: string|null, 4: string|null}
     */
    private function money(Request $request, Grant $grant): array
    {
        $data = $request->validate([
            'received_on' => ['required', 'date_format:Y-m-d'],
            'account_id' => ['required', 'uuid', $this->ours('accounts')],
            'amount' => ['required', 'string', 'not_regex:/^0+(\.0+)?$/'],
            'reference' => ['nullable', 'string', 'max:64'],
            'rate' => ['nullable', 'string', Currencies::RATE_RULE],
        ]);
        $account = Account::query()->findOrFail((string) $data['account_id']);

        return [
            CarbonImmutable::parse($data['received_on']),
            $account,
            $this->amountIn((string) $data['amount'], $grant->currency ?? $account->currency, 'amount'),
            $data['reference'] ?? null,
            ($data['rate'] ?? '') === '' ? null : (string) $data['rate'],
        ];
    }

    public function recognise(Request $request, Grants $grants): RedirectResponse
    {
        $data = $request->validate(['as_of' => ['required', 'date_format:Y-m-d']]);
        $done = $grants->recognise(CarbonImmutable::parse($data['as_of']), $this->user($request));

        return back()->with('success', $done === []
            ? 'Nothing to recognise: grant income is up to date.'
            : 'Grant income recognised for '.count($done).' '.(count($done) === 1 ? 'grant' : 'grants').'.');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Grant $grant): array
    {
        return [
            'id' => $grant->id,
            'code' => $grant->dimension->code,
            'title' => $grant->dimension->name,
            'donor' => $grant->donor->name,
            'startsOn' => $grant->starts_on?->toDateString(),
            'endsOn' => $grant->ends_on?->toDateString(),
            'recognition' => $grant->recognition,
            'closedAt' => $grant->closed_at?->toIso8601String(),
            'closeNote' => $grant->close_note,
            'blockIneligible' => $grant->block_ineligible,
        ];
    }
}
