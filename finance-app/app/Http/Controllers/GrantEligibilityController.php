<?php

namespace App\Http\Controllers;

use App\Finance\GrantEligibility;
use App\Finance\Money;
use App\Models\Grant;
use App\Models\GrantEligibilityRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The donor's eligibility rules on a grant (RFQ 5.3.12); the review itself sits on the grant report.
 */
class GrantEligibilityController extends Controller
{
    public function store(Request $request, Grant $grant, GrantEligibility $eligibility): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(GrantEligibilityRule::KINDS)],
            'account_id' => ['required_if:kind,account', 'nullable', 'uuid', $this->ours('accounts')],
            'amount' => ['required_unless:kind,account', 'nullable', 'string', Money::rule()],
            'note' => ['nullable', 'string', 'max:200'],
        ]);
        $eligibility->add($grant, $data['kind'], $data['account_id'] ?? null, ($data['amount'] ?? '') === '' ? null : Money::toMinor($data['amount']), $data['note'] ?? null, $this->user($request));

        return back()->with('success', 'Rule added.');
    }

    /** Whether the grant refuses hand-made spending that breaks its rules (RFQ 5.3.12). */
    public function blocking(Request $request, Grant $grant, GrantEligibility $eligibility): RedirectResponse
    {
        $eligibility->setBlocking($grant, $request->boolean('block'), $this->user($request));

        return back()->with('success', $grant->block_ineligible ? 'Ineligible spending is now refused.' : 'Ineligible spending is flagged only.');
    }

    public function destroy(Request $request, GrantEligibilityRule $rule, GrantEligibility $eligibility): RedirectResponse
    {
        $eligibility->remove($rule, $this->user($request));

        return back()->with('success', 'Rule removed.');
    }
}
