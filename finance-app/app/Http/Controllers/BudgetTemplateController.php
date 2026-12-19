<?php

namespace App\Http\Controllers;

use App\Enums\AccountType;
use App\Finance\BudgetTemplates;
use App\Finance\Money;
use App\Models\Account;
use App\Models\BudgetTemplate;
use App\Models\DimensionValue;
use App\Models\Donor;
use App\Models\FiscalYear;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Donor budget layouts, reusable; using one makes a draft budget.
 */
class BudgetTemplateController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('budget-templates/index', [
            'templates' => BudgetTemplate::query()->with(['donor', 'lines.account'])->orderBy('name')->orderByDesc('version')->get()->map(fn (BudgetTemplate $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'version' => $t->version,
                'active' => $t->active,
                'donor' => $t->donor?->name,
                'donorId' => $t->donor_id,
                'indirectLimit' => $t->indirect_limit_bp === null ? null : $t->indirect_limit_bp / 100,
                'notes' => $t->notes,
                'lines' => $t->lines->map(fn ($line) => [
                    'accountId' => $line->account_id, 'account' => $line->account->label(), 'category' => $line->category,
                    'share' => $line->share_bp / 100, 'indirect' => $line->indirect,
                ])->values(),
            ]),
            'accounts' => Account::query()->where('active', true)->where('type', AccountType::Expense)->orderBy('code')->get()->map(fn (Account $a) => ['id' => $a->id, 'label' => $a->label()])->values(),
            'donors' => Donor::query()->orderBy('name')->get(['id', 'name']),
            'years' => FiscalYear::query()->orderByDesc('starts_on')->get()->map(fn (FiscalYear $y) => ['id' => $y->id, 'label' => $y->name]),
            'scopes' => $this->dimensionOptions(),
        ]);
    }

    public function store(Request $request, BudgetTemplates $templates): RedirectResponse
    {
        [$data, $lines] = $this->validated($request);
        $template = $templates->create($data, $lines, $this->user($request));

        return back()->with('success', "Template {$template->name} added.");
    }

    public function version(Request $request, BudgetTemplate $template, BudgetTemplates $templates): RedirectResponse
    {
        [$data, $lines] = $this->validated($request);
        $new = $templates->newVersion($template, $data, $lines, $this->user($request));

        return back()->with('success', "{$new->name} is now version {$new->version}.");
    }

    public function apply(Request $request, BudgetTemplate $template, BudgetTemplates $templates): RedirectResponse
    {
        $data = $request->validate([
            'fiscal_year_id' => ['required', 'uuid', $this->ours('fiscal_years')],
            'name' => ['required', 'string', 'max:100'],
            'scope_id' => ['nullable', 'uuid', $this->ours('dimension_values')->whereIn('kind', DimensionValue::enabledKinds())],
            'total' => ['required', 'string', Money::rule()],
        ]);

        $budget = $templates->apply(
            $template,
            FiscalYear::query()->findOrFail((string) $data['fiscal_year_id']),
            trim((string) $data['name']),
            ($data['scope_id'] ?? null) === null ? null : DimensionValue::query()->findOrFail((string) $data['scope_id']),
            Money::toMinor((string) $data['total']),
            $this->user($request),
        );

        return redirect()->route('budgets.show', $budget)->with('success', "Budget {$budget->name} made from {$template->name}.");
    }

    /**
     * @return array{0: array{name: string, donor_id: string|null, indirect_limit_bp: int|null, notes: string|null}, 1: list<array{account_id: string, category: string, share_bp: int, indirect: bool}>}
     */
    private function validated(Request $request): array
    {
        $percent = ['required', 'string', 'regex:/^\d{1,3}(\.\d{1,2})?$/'];
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'donor_id' => ['nullable', 'uuid', $this->ours('donors')],
            'indirect_limit' => ['nullable', 'string', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:60'],
            'lines.*.account_id' => ['required', 'uuid', $this->ours('accounts')],
            'lines.*.category' => ['required', 'string', 'max:100'],
            'lines.*.share' => $percent,
            'lines.*.indirect' => ['nullable', 'boolean'],
        ]);

        $lines = array_map(fn (array $line) => [
            'account_id' => (string) $line['account_id'],
            'category' => trim((string) $line['category']),
            'share_bp' => (int) round((float) $line['share'] * 100),
            'indirect' => (bool) ($line['indirect'] ?? false),
        ], array_values($data['lines']));

        return [[
            'name' => trim((string) $data['name']),
            'donor_id' => $data['donor_id'] ?? null,
            'indirect_limit_bp' => ($data['indirect_limit'] ?? '') === '' ? null : (int) round((float) $data['indirect_limit'] * 100),
            'notes' => $data['notes'] ?? null,
        ], $lines];
    }
}
