<?php

namespace App\Http\Controllers;

use App\Enums\AccountType;
use App\Finance\DonorLayouts;
use App\Finance\Money;
use App\Models\Account;
use App\Models\DonorLayout;
use App\Models\Grant;
use App\Support\PdfExport;
use App\Support\XlsxExport;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A donor's own report layouts for a grant (RFQ 5.3.09): viewed and exported with
 * finance.reports.view, built and edited with the grants permission.
 */
class DonorLayoutController extends Controller
{
    public function index(Grant $grant): Response
    {
        $grant->load(['dimension', 'donor']);

        return Inertia::render('grants/layouts', [
            'grant' => ['id' => $grant->id, 'code' => $grant->dimension->code, 'title' => $grant->dimension->name, 'donor' => $grant->donor->name, 'currency' => $grant->currency ?? Money::currency()],
            'layouts' => DonorLayout::query()->where('grant_id', $grant->id)->orderBy('name')->get(['id', 'name', 'template'])->map(fn (DonorLayout $layout) => $layout->only(['id', 'name', 'template'])),
            'templates' => collect(DonorLayouts::TEMPLATES)->map(fn (array $template, string $key) => ['key' => $key, 'name' => $template['name']])->values(),
        ]);
    }

    public function storeTemplate(Request $request, Grant $grant, DonorLayouts $layouts): RedirectResponse
    {
        $data = $request->validate(['template' => ['required', Rule::in(array_keys(DonorLayouts::TEMPLATES))]]);
        $layout = $layouts->fromTemplate($grant, $data['template'], $this->user($request));

        return to_route('grants.layouts.show', $layout)->with('success', 'Layout added: map accounts and enter the budgets.');
    }

    /**
     * The layout for a period (?export=xlsx or pdf).
     */
    public function show(Request $request, DonorLayout $layout, DonorLayouts $layouts): Response|StreamedResponse
    {
        $request->validate(['export' => ['nullable', Rule::in(['xlsx', 'pdf'])]]);
        $grant = $layout->grant()->with(['dimension', 'donor'])->firstOrFail();
        [$from, $to] = $this->period($request, $grant->starts_on ?? CarbonImmutable::today()->startOfYear());
        $report = $layouts->report($layout, $from, $to);
        $currency = $grant->currency ?? Money::currency();

        if ($export = $request->query('export')) {
            $columns = ['Category' => 'category', "Budget ({$currency})" => 'budgetMinor', "Period ({$currency})" => 'periodMinor', "Cumulative ({$currency})" => 'toDateMinor', "Variance ({$currency})" => 'varianceMinor', '% spent' => 'spent'];
            if ($grant->currency !== null) {
                $books = Money::currency();
                $columns += ["Budget ({$books})" => 'budgetBooksMinor', "Period ({$books})" => 'periodBooksMinor', "Cumulative ({$books})" => 'toDateBooksMinor', "Variance ({$books})" => 'varianceBooksMinor'];
            }
            $rows = [...$report['rows'], $report['total']];
            $name = "donor-layout-{$grant->dimension->code}-{$from->toDateString()}-{$to->toDateString()}";

            return $export === 'pdf'
                ? PdfExport::download($name, $columns, $rows, Money::decimals($currency))
                : XlsxExport::download($name, $columns, $rows, Money::decimals($currency));
        }

        return Inertia::render('grants/layout', [
            'grant' => ['id' => $grant->id, 'code' => $grant->dimension->code, 'title' => $grant->dimension->name, 'donor' => $grant->donor->name, 'currency' => $currency],
            'layout' => ['id' => $layout->id, 'name' => $layout->name, 'rows' => $layout->rows->map(fn ($row) => ['category' => $row->category, 'accountIds' => $row->account_ids, 'budget' => Money::toMajor($row->budget_minor, $grant->currency)])->values()],
            'accounts' => Account::query()->where('type', AccountType::Expense)->orderBy('code')->get(['id', 'code', 'name'])->map(fn (Account $account) => ['id' => $account->id, 'label' => "{$account->code} {$account->name}"]),
            'books' => Money::currency(),
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
        ] + $report);
    }

    public function update(Request $request, DonorLayout $layout, DonorLayouts $layouts): RedirectResponse
    {
        $grant = $layout->grant()->firstOrFail();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'rows' => ['required', 'array', 'max:40'],
            'rows.*.category' => ['nullable', 'string', 'max:255'],
            'rows.*.account_ids' => ['nullable', 'array'],
            'rows.*.account_ids.*' => ['uuid'],
            'rows.*.budget' => ['nullable', 'string', Money::rule($grant->currency)],
        ]);
        $layouts->update($layout, $data['name'], array_map(fn (array $row) => [
            'category' => (string) ($row['category'] ?? ''),
            'account_ids' => $row['account_ids'] ?? [],
            'budget_minor' => ($row['budget'] ?? '') === '' ? 0 : Money::toMinor($row['budget'], $grant->currency),
        ], array_values($data['rows'])), $this->user($request));

        return back()->with('success', 'Layout saved.');
    }

    public function destroy(Request $request, DonorLayout $layout, DonorLayouts $layouts): RedirectResponse
    {
        $grant = $layout->grant()->firstOrFail();
        $layouts->delete($layout, $this->user($request));

        return to_route('grants.layouts.index', $grant)->with('success', 'Layout removed.');
    }
}
