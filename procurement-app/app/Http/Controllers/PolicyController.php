<?php

namespace App\Http\Controllers;

use App\Models\Workspace;
use App\Procurement\Models\PolicyProfile;
use App\Procurement\Money;
use App\Procurement\PolicyProfiles;
use App\Procurement\Sourcing;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The procurement policy (ADR-0041 D10): the organization's rules in one
 * place, read by everyone who works in Procurement, and the profiles that
 * change them for some funding, managed with the settings.
 */
class PolicyController extends Controller
{
    public function index(): Response
    {
        $base = Workspace::settings()->currency;
        $uses = DB::table('sourcing_events')->whereNotNull('policy_profile_id')->select('policy_profile_id')->selectRaw('count(*) as n')
            ->groupBy('policy_profile_id')->pluck('n', 'policy_profile_id');
        $show = fn (array $rules) => [
            'minQuotations' => $rules['min_quotations'],
            'methodLimits' => collect(Sourcing::LABELS)->map(fn ($label, $method) => [
                'method' => $method, 'label' => $label,
                'limit' => is_numeric($rules['method_limits'][$method] ?? null) ? Money::format((int) $rules['method_limits'][$method], $base) : null,
            ])->values()->all(),
            'latePolicy' => $rules['late_policy'],
            'committeeMethods' => $rules['committee_methods'],
            'conflictDeclaration' => $rules['conflict_declaration'],
            'sealedMethods' => $rules['sealed_methods'],
            'selfApproval' => $rules['allow_self_approval'],
        ];

        return Inertia::render('policy/index', [
            'organization' => $show(PolicyProfiles::effective(null)),
            'profiles' => PolicyProfiles::all()->map(fn (PolicyProfile $p) => [
                'id' => $p->id, 'name' => $p->name, 'description' => $p->description, 'fundingMatch' => $p->funding_match,
                'active' => $p->active, 'events' => (int) ($uses[$p->id] ?? 0),
                'changes' => array_keys($p->overrides),
                'effective' => $show(PolicyProfiles::effective($p)),
                // For the form: the profile's own values, empty where it follows the organization.
                'form' => [
                    'min_quotations' => isset($p->overrides['min_quotations']) ? (string) $p->overrides['min_quotations'] : '',
                    'method_limits' => collect(Sourcing::LABELS)->mapWithKeys(fn ($label, $method) => [
                        $method => isset($p->overrides['method_limits'][$method]) ? Money::major((int) $p->overrides['method_limits'][$method], $base) : '',
                    ])->all(),
                    'late_policy' => (string) ($p->overrides['late_policy'] ?? ''),
                    'committee_methods' => $p->overrides['committee_methods'] ?? null,
                    'sealed_methods' => $p->overrides['sealed_methods'] ?? null,
                    'require_conflict_declaration' => array_key_exists('require_conflict_declaration', $p->overrides) ? ($p->overrides['require_conflict_declaration'] ? '1' : '0') : '',
                ],
            ])->all(),
            'methods' => collect(Sourcing::LABELS)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values()->all(),
            'alwaysSealed' => PolicyProfiles::ALWAYS_SEALED,
            'currency' => $base,
            'canManage' => Gate::allows('procurement.settings.manage'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $profile = PolicyProfiles::save(null, $this->validated($request), $this->user());

        return back()->with('success', "{$profile->name} added. New events whose funding matches follow it.");
    }

    public function update(Request $request, PolicyProfile $profile): RedirectResponse
    {
        PolicyProfiles::save($profile, $this->validated($request), $this->user());

        return back()->with('success', 'Saved. Events already issued keep the rules they were issued with.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $methods = array_keys(Sourcing::LABELS);

        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'funding_match' => ['nullable', 'string', 'max:120'],
            'active' => ['boolean'],
            'min_quotations' => ['nullable', 'integer', 'min:1', 'max:20'],
            'method_limits' => ['nullable', 'array'],
            'method_limits.*' => ['nullable'],
            'late_policy' => ['nullable', Rule::in(['', 'strict', 'record_late', 'exception'])],
            'committee_methods' => ['nullable', 'array'],
            'committee_methods.*' => [Rule::in($methods)],
            'sealed_methods' => ['nullable', 'array'],
            'sealed_methods.*' => [Rule::in($methods)],
            'require_conflict_declaration' => ['nullable', Rule::in(['', '0', '1', 0, 1, true, false])],
        ]);
    }
}
