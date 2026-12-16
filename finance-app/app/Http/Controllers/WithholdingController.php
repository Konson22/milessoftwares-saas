<?php

namespace App\Http\Controllers;

use App\Finance\Withholding;
use App\Models\WithholdingRate;
use App\Support\XlsxExport;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Withholding tax: the rates the organization deducts from supplier
 * payments, and what was withheld over a period (App\Finance\Withholding).
 */
class WithholdingController extends Controller
{
    public function index(Request $request, Withholding $withholding): Response|StreamedResponse
    {
        [$from, $to] = $this->period($request, CarbonImmutable::today()->startOfMonth());
        $report = $withholding->report($from, $to);
        if ($request->boolean('export')) {
            return XlsxExport::download("withholding-{$from->toDateString()}-{$to->toDateString()}", [
                'Paid' => 'paidOn', 'Payment' => 'number', 'Supplier' => 'supplier', 'Rate' => 'rate', 'Gross' => 'grossMinor', 'Withheld' => 'withheldMinor', 'Paid to supplier' => 'netMinor',
            ], $report['rows']);
        }

        return Inertia::render('withholding/index', $report + [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'rates' => WithholdingRate::query()->orderBy('code')->get()->map(fn (WithholdingRate $rate) => [
                'id' => $rate->id,
                'code' => $rate->code,
                'name' => $rate->name,
                'label' => $rate->label(),
                'rate' => rtrim(rtrim(number_format($rate->rate_bp / 100, 2, '.', ''), '0'), '.'),
                'startsOn' => $rate->starts_on?->toDateString(),
                'endsOn' => $rate->ends_on?->toDateString(),
                'active' => $rate->active,
            ]),
        ]);
    }

    public function store(Request $request, Withholding $withholding): RedirectResponse
    {
        $rate = $withholding->save(null, $this->validated($request, null), $this->user($request));

        return back()->with('success', "Withholding rate {$rate->label()} added.");
    }

    public function update(Request $request, WithholdingRate $rate, Withholding $withholding): RedirectResponse
    {
        $withholding->save($rate, $this->validated($request, $rate), $this->user($request));

        return back()->with('success', "Withholding rate {$rate->label()} saved.");
    }

    /**
     * @return array{code: string, name: string, rate_bp?: int, starts_on: string|null, ends_on: string|null, active: bool}
     */
    private function validated(Request $request, ?WithholdingRate $rate): array
    {
        $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:16', 'regex:/^[A-Za-z0-9_-]+$/', Rule::unique('withholding_rates', 'code')->where('organization_id', $this->organizationId())->ignore($rate?->id)],
            'name' => ['required', 'string', 'max:255'],
            'rate' => [$rate === null ? 'required' : 'nullable', 'numeric', 'min:0', 'max:100', 'regex:/^\d+(\.\d{1,2})?$/'],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'active' => ['boolean'],
        ]);

        return [
            'code' => (string) $data['code'],
            'name' => (string) $data['name'],
            'starts_on' => $data['starts_on'] ?? null,
            'ends_on' => $data['ends_on'] ?? null,
            'active' => (bool) ($data['active'] ?? true),
        ] + ($rate === null ? ['rate_bp' => (int) round((float) $data['rate'] * 100)] : []);
    }
}
