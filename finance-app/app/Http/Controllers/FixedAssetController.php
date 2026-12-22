<?php

namespace App\Http\Controllers;

use App\Finance\AssetLog;
use App\Finance\FixedAssets;
use App\Finance\Money;
use App\Models\Account;
use App\Models\AssetAdjustment;
use App\Models\AssetCategory;
use App\Models\AssetEvent;
use App\Models\Bill;
use App\Models\DimensionValue;
use App\Models\FixedAsset;
use App\Models\Journal;
use App\Models\JournalLine;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The fixed asset register: adding assets, their schedules, impairment,
 * revaluation, transfer and disposal.
 */
class FixedAssetController extends Controller
{
    /** The dimensions an asset's depreciation is charged to. */
    private const DIMENSIONS = [DimensionValue::COST_CENTRE, DimensionValue::PROJECT, DimensionValue::GRANT];

    private const ASSIGNMENT = ['tag', 'serial_number', 'location', 'custodian', 'cost_centre_id', 'project_id', 'grant_id'];

    public function index(): Response
    {
        $assets = FixedAsset::query()->with(['category', 'adjustments'])->withSum('depreciation', 'amount_minor')->orderBy('number')->get();
        $categories = AssetCategory::query()->with(['assetAccount', 'accumulatedAccount'])->orderBy('name')->get();
        $depreciation = fn (FixedAsset $asset) => $asset->opening_depreciation_minor + (int) $asset->getAttribute('depreciation_sum_amount_minor');
        // Depreciation and impairment, as the accumulated account holds them.
        $accumulated = fn (FixedAsset $asset) => $depreciation($asset) + $asset->impairedMinor();

        return Inertia::render('fixed-assets/index', [
            'assets' => $assets->map(fn (FixedAsset $asset) => [
                'id' => $asset->id,
                'number' => $asset->number,
                'name' => $asset->name,
                'category' => $asset->category->name,
                'acquiredOn' => $asset->acquired_on->toDateString(),
                'costMinor' => $asset->cost_minor + $asset->revaluedMinor(),
                'accumulatedMinor' => $accumulated($asset),
                'valueMinor' => $asset->carryingMinor($depreciation($asset)),
                'disposedOn' => $asset->disposed_on?->toDateString(),
            ]),
            'reconciliation' => $this->reconciliation($categories, $assets->reject(fn (FixedAsset $asset) => $asset->disposed()), $accumulated),
            'categories' => $categories->where('active', true)->map(fn (AssetCategory $category) => [
                'id' => $category->id,
                'label' => $category->name,
                'method' => $category->method,
                'lifeMonths' => $category->life_months,
                'rate' => $category->rate_bp === null ? null : AssetCategoryController::percent($category->rate_bp),
                'assetAccountId' => $category->asset_account_id,
            ])->values(),
            'sources' => $this->sources(array_values(array_map('strval', $categories->pluck('asset_account_id')->unique()->all()))),
            'today' => CarbonImmutable::today()->toDateString(),
        ]);
    }

    /** Services due and assets to verify (RFQ 5.10.14, 5.10.15). */
    public function followUp(Request $request, AssetLog $log): Response
    {
        $months = $request->validate(['months' => ['nullable', 'integer', 'min:1', 'max:60']])['months'] ?? 12;

        return Inertia::render('fixed-assets/follow-up', ['months' => (int) $months] + $log->followUp(CarbonImmutable::today(), (int) $months));
    }

    public function store(Request $request, FixedAssets $assets): RedirectResponse
    {
        $data = $request->validate([
            'asset_category_id' => ['required', 'uuid', $this->ours('asset_categories')->where('active', true)],
            'name' => ['required', 'string', 'max:255'],
            'acquired_on' => ['required', 'date_format:Y-m-d'],
            'cost' => ['required', 'string', Money::rule()],
            'residual' => ['nullable', 'string', Money::rule()],
            'opening_depreciation' => ['nullable', 'string', Money::rule()],
            'life_months' => ['nullable', 'integer', 'min:1', 'max:1200'],
            'rate' => ['nullable', 'string', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
            'source' => ['required', Rule::in(['bill', 'journal', 'existing'])],
            'bill_id' => ['nullable', 'required_if:source,bill', 'uuid', $this->ours('bills')],
            'journal_id' => ['nullable', 'required_if:source,journal', 'uuid', $this->ours('journals')],
        ]);

        $category = AssetCategory::query()->with('assetAccount')->findOrFail((string) $data['asset_category_id']);
        $asset = $assets->register(
            $category,
            trim((string) $data['name']),
            CarbonImmutable::parse($data['acquired_on']),
            Money::toMinor($data['cost']),
            [
                'residual' => ($data['residual'] ?? '') === '' ? 0 : Money::toMinor($data['residual']),
                // Only assets already in the books bring depreciation with them.
                'opening_depreciation' => $data['source'] !== 'existing' || ($data['opening_depreciation'] ?? '') === '' ? 0 : Money::toMinor($data['opening_depreciation']),
                'life_months' => isset($data['life_months']) ? (int) $data['life_months'] : null,
                'rate_bp' => ($data['rate'] ?? '') === '' ? null : AssetCategoryController::basisPoints((string) $data['rate']),
            ],
            $data['source'] === 'journal' ? Journal::query()->findOrFail((string) $data['journal_id']) : null,
            $data['source'] === 'bill' ? Bill::query()->findOrFail((string) $data['bill_id']) : null,
            $this->user($request),
        );

        return redirect()->route('fixed-assets.show', $asset)->with('success', "Asset {$asset->number} registered.");
    }

    public function show(FixedAsset $asset, FixedAssets $assets): Response
    {
        $asset->load(['category.assetAccount', 'category.accumulatedAccount', 'category.expenseAccount', 'acquisitionJournal', 'bill', 'adjustments.journal', 'events', 'costCentre', 'project', 'grant']);
        $accumulated = $asset->accumulated();
        $names = DimensionValue::query()->whereIn('id', $asset->adjustments->flatMap(fn (AssetAdjustment $adjustment) => [...array_values($adjustment->before ?? []), ...array_values($adjustment->after ?? [])])->filter()->all())
            ->get()->mapWithKeys(fn (DimensionValue $value) => [$value->id => $value->label()]);
        $assignment = fn (?array $values) => $values === null ? null : collect(self::ASSIGNMENT)
            ->mapWithKeys(fn (string $field) => [$field => isset($values[$field]) ? ($names[$values[$field]] ?? $values[$field]) : null])->all();

        return Inertia::render('fixed-assets/show', [
            'asset' => [
                'id' => $asset->id,
                'number' => $asset->number,
                'name' => $asset->name,
                'category' => $asset->category->name,
                'accounts' => [
                    'asset' => $asset->category->assetAccount->label(),
                    'accumulated' => $asset->category->accumulatedAccount->label(),
                    'expense' => $asset->category->expenseAccount->label(),
                ],
                'acquiredOn' => $asset->acquired_on->toDateString(),
                'costMinor' => $asset->cost_minor,
                'residualMinor' => $asset->residual_minor,
                'openingDepreciationMinor' => $asset->opening_depreciation_minor,
                'revaluedMinor' => $asset->revaluedMinor(),
                'impairedMinor' => $asset->impairedMinor(),
                'surplusMinor' => (int) $asset->adjustments->sum('surplus_minor'),
                'accumulatedMinor' => $accumulated,
                'valueMinor' => $asset->carryingMinor($accumulated),
                'assignment' => [
                    'tag' => $asset->tag,
                    'serial_number' => $asset->serial_number,
                    'location' => $asset->location,
                    'custodian' => $asset->custodian,
                    'cost_centre_id' => $asset->cost_centre_id,
                    'project_id' => $asset->project_id,
                    'grant_id' => $asset->grant_id,
                    'labels' => array_filter([
                        'cost_centre' => $asset->costCentre?->label(),
                        'project' => $asset->project?->label(),
                        'grant' => $asset->grant?->label(),
                    ]),
                ],
                'method' => AssetCategory::methodLabel($asset->method),
                'lifeMonths' => $asset->life_months,
                'rate' => $asset->rate_bp === null ? null : AssetCategoryController::percent($asset->rate_bp),
                'acquisition' => $asset->acquisitionJournal === null ? null : ['id' => $asset->acquisitionJournal->id, 'number' => $asset->acquisitionJournal->number],
                'bill' => $asset->bill === null ? null : ['id' => $asset->bill->id, 'number' => $asset->bill->number],
                'disposedOn' => $asset->disposed_on?->toDateString(),
                'disposalProceedsMinor' => $asset->disposal_proceeds_minor,
                'disposalJournalId' => $asset->disposal_journal_id,
            ],
            'schedule' => $assets->schedule($asset),
            'adjustments' => $asset->adjustments->reverse()->values()->map(fn (AssetAdjustment $adjustment) => [
                'id' => $adjustment->id,
                'kind' => $adjustment->kind,
                'adjustedOn' => $adjustment->adjusted_on->toDateString(),
                'changeMinor' => $adjustment->change_minor,
                'surplusMinor' => $adjustment->surplus_minor,
                'lossMinor' => $adjustment->loss_minor,
                'valueAfterMinor' => $adjustment->value_after_minor,
                'before' => $assignment($adjustment->before),
                'after' => $assignment($adjustment->after),
                'reason' => $adjustment->reason,
                'journal' => $adjustment->journal === null ? null : ['id' => $adjustment->journal->id, 'number' => $adjustment->journal->number],
            ]),
            'events' => $asset->events->reverse()->values()->map(fn (AssetEvent $event) => [
                'id' => $event->id,
                'kind' => $event->kind,
                'on' => $event->event_on->toDateString(),
                'summary' => $event->summary,
                'byWhom' => $event->by_whom,
                'costMinor' => $event->cost_minor,
                'nextDueOn' => $event->next_due_on?->toDateString(),
                'outcome' => $event->outcome,
                'foundLocation' => $event->found_location,
            ]),
            'dimensions' => array_values(array_filter($this->dimensionOptions(), fn (array $kind) => in_array($kind['kind'], self::DIMENSIONS, true))),
            'banks' => $this->accountOptions(bank: true),
            'today' => CarbonImmutable::today()->toDateString(),
        ]);
    }

    /** A maintenance job or a physical verification, added to the asset's log. */
    public function log(Request $request, FixedAsset $asset, AssetLog $log): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(AssetEvent::KINDS)],
            'event_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'summary' => ['required', 'string', 'max:1000'],
            'by_whom' => ['nullable', 'string', 'max:255'],
            'cost' => ['nullable', 'string', Money::rule()],
            'next_due_on' => ['nullable', 'date_format:Y-m-d'],
            'outcome' => ['nullable', Rule::in(AssetEvent::OUTCOMES)],
            'found_location' => ['nullable', 'string', 'max:255'],
        ]);
        $blank = fn (string $field) => ((string) ($data[$field] ?? '')) === '' ? null : trim((string) $data[$field]);

        $log->record($asset, [
            'kind' => $data['kind'],
            'event_on' => CarbonImmutable::parse($data['event_on']),
            'summary' => (string) $data['summary'],
            'by_whom' => $blank('by_whom'),
            'cost_minor' => $blank('cost') === null ? null : Money::toMinor((string) $data['cost']),
            'next_due_on' => $blank('next_due_on') === null ? null : CarbonImmutable::parse($data['next_due_on']),
            'outcome' => $blank('outcome'),
            'found_location' => $blank('found_location'),
        ], $this->user($request));

        return back()->with('success', $data['kind'] === AssetEvent::MAINTENANCE ? "Maintenance on {$asset->number} recorded." : "Verification of {$asset->number} recorded.");
    }

    public function revalue(Request $request, FixedAsset $asset, FixedAssets $assets): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(AssetAdjustment::VALUATIONS)],
            'adjusted_on' => ['required', 'date_format:Y-m-d'],
            'value' => ['required', 'string', Money::rule()],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $assets->revalue($asset, (string) $data['kind'], CarbonImmutable::parse($data['adjusted_on']), Money::toMinor($data['value']), trim((string) $data['reason']), $this->user($request));

        return back()->with('success', $data['kind'] === AssetAdjustment::IMPAIRMENT ? "Asset {$asset->number} impaired." : "Asset {$asset->number} revalued.");
    }

    public function transfer(Request $request, FixedAsset $asset, FixedAssets $assets): RedirectResponse
    {
        $rules = [
            'transferred_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'tag' => ['nullable', 'string', 'max:64'],
            'serial_number' => ['nullable', 'string', 'max:128'],
            'location' => ['nullable', 'string', 'max:255'],
            'custodian' => ['nullable', 'string', 'max:255'],
            'reason' => ['required', 'string', 'max:1000'],
        ];
        $enabled = DimensionValue::enabledKinds();
        foreach (self::DIMENSIONS as $kind) {
            if (in_array($kind, $enabled, true)) {
                $rules[DimensionValue::column($kind)] = ['nullable', 'uuid', $this->dimensionRule($kind)];
            }
        }
        $data = $request->validate($rules);

        $text = fn (string $field) => ($value = trim((string) ($data[$field] ?? ''))) === '' ? null : $value;
        // A kind the organization has switched off keeps what it had.
        $dimension = function (string $kind) use ($data, $enabled, $asset): ?string {
            $value = in_array($kind, $enabled, true) ? ($data[DimensionValue::column($kind)] ?? null) : $asset->getAttribute(DimensionValue::column($kind));

            return is_string($value) && $value !== '' ? $value : null;
        };
        $assignment = [
            'tag' => $text('tag'),
            'serial_number' => $text('serial_number'),
            'location' => $text('location'),
            'custodian' => $text('custodian'),
            'cost_centre_id' => $dimension(DimensionValue::COST_CENTRE),
            'project_id' => $dimension(DimensionValue::PROJECT),
            'grant_id' => $dimension(DimensionValue::GRANT),
        ];

        $assets->transfer($asset, $assignment, CarbonImmutable::parse($data['transferred_on']), trim((string) $data['reason']), $this->user($request));

        return back()->with('success', "Asset {$asset->number} moved.");
    }

    public function dispose(Request $request, FixedAsset $asset, FixedAssets $assets): RedirectResponse
    {
        $data = $request->validate([
            'disposed_on' => ['required', 'date_format:Y-m-d'],
            'proceeds' => ['nullable', 'string', Money::rule()],
            'account_id' => ['nullable', 'uuid', $this->openAccount(bank: true)],
        ]);

        $assets->dispose(
            $asset,
            CarbonImmutable::parse($data['disposed_on']),
            ($data['proceeds'] ?? '') === '' ? 0 : Money::toMinor($data['proceeds']),
            isset($data['account_id']) ? Account::query()->findOrFail((string) $data['account_id']) : null,
            $this->user($request),
        );

        return back()->with('success', "Asset {$asset->number} disposed of.");
    }

    /**
     * The register against the ledger: per asset account, the cost of the
     * assets in it; per accumulated depreciation account, their depreciation.
     *
     * @param  Collection<int, AssetCategory>  $categories
     * @param  Collection<int, FixedAsset>  $held
     * @param  callable(FixedAsset): int  $accumulated
     * @return list<array{account: string, kind: string, ledgerMinor: int, registerMinor: int}>
     */
    private function reconciliation($categories, $held, callable $accumulated): array
    {
        $rows = [];
        foreach (['asset' => 'asset_account_id', 'accumulated' => 'accumulated_account_id'] as $kind => $column) {
            foreach ($categories->groupBy($column) as $accountId => $group) {
                $account = $kind === 'asset' ? $group->first()->assetAccount : $group->first()->accumulatedAccount;
                $ids = $group->pluck('id')->all();
                $assets = $held->whereIn('asset_category_id', $ids);
                $balance = (int) JournalLine::query()->where('account_id', $accountId)->selectRaw('COALESCE(SUM(debit_minor - credit_minor), 0) AS balance')->value('balance');
                $rows[] = [
                    'account' => $account->label(),
                    'kind' => $kind,
                    // Accumulated depreciation is a credit balance: shown positive.
                    'ledgerMinor' => $kind === 'asset' ? $balance : -$balance,
                    'registerMinor' => $kind === 'asset' ? (int) $assets->sum(fn (FixedAsset $asset) => $asset->cost_minor + $asset->revaluedMinor()) : (int) $assets->sum(fn (FixedAsset $asset) => $accumulated($asset)),
                ];
            }
        }

        return $rows;
    }

    /**
     * Recent bills and journals that put money in an asset account, to
     * register assets against.
     *
     * @param  list<string>  $assetAccounts
     * @return array{bills: list<array{id: string, label: string}>, journals: list<array{id: string, label: string}>}
     */
    private function sources(array $assetAccounts): array
    {
        $journalIds = JournalLine::query()->whereIn('account_id', $assetAccounts)->where('debit_minor', '>', 0)->distinct()->pluck('journal_id');
        $journals = Journal::query()->whereIn('id', $journalIds)->orderByDesc('entry_date')->orderByDesc('number')->limit(200)->get();
        $bills = Bill::query()->with('supplier')->whereIn('journal_id', $journalIds)->orderByDesc('bill_date')->limit(200)->get();

        return [
            'bills' => array_values($bills->map(fn (Bill $bill) => ['id' => $bill->id, 'label' => "{$bill->number} · {$bill->bill_date->toDateString()} · {$bill->supplier->name}"])->all()),
            'journals' => array_values($journals->where('source_type', '!=', 'bill')->map(fn (Journal $journal) => ['id' => $journal->id, 'label' => "{$journal->number} · {$journal->entry_date->toDateString()} · {$journal->memo}"])->all()),
        ];
    }
}
