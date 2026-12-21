<?php

namespace App\Http\Controllers;

use App\Finance\ApprovalLevels;
use App\Finance\BillApprovals;
use App\Finance\Delegations;
use App\Finance\Money;
use App\Models\Account;
use App\Models\BillDraft;
use App\Models\TaxCode;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Bill approvals: bills entered by hand waiting for someone else's approval
 * before they are recorded (App\Finance\BillApprovals), and the latest
 * decisions.
 */
class BillApprovalController extends Controller
{
    public function index(Request $request, Delegations $delegations): Response
    {
        $user = $this->user($request);
        $me = $user->id;
        $approver = $user->can(BillApprovals::PERMISSION);
        $with = ['supplier', 'submitter', 'reviewer', 'bill', 'corrects', 'approvalSteps.decider', 'approvalSteps.delegator'];
        $pending = BillDraft::query()->with($with)->where('status', BillDraft::PENDING)->orderBy('created_at')->get();
        $decided = BillDraft::query()->with($with)->where('status', '!=', BillDraft::PENDING)->orderByDesc('reviewed_at')->limit(50)->get();
        $corrected = BillDraft::query()->whereIn('corrects_id', $decided->where('status', BillDraft::RETURNED)->modelKeys())->pluck('corrects_id')->all();

        $lines = collect([...$pending, ...$decided])->flatMap(fn (BillDraft $draft) => $draft->lines);
        $accounts = Account::query()->whereIn('id', $lines->pluck('account_id')->unique()->all())->get()->keyBy('id');
        $taxCodes = TaxCode::query()->whereIn('id', $lines->pluck('tax_code_id')->filter()->unique()->all())->get()->keyBy('id');

        $row = fn (BillDraft $draft) => [
            'id' => $draft->id,
            'number' => $draft->number,
            'status' => $draft->status,
            'supplier' => $draft->supplier->name,
            'supplierReference' => $draft->supplier_reference,
            'billDate' => $draft->bill_date->toDateString(),
            'dueOn' => $draft->due_on?->toDateString(),
            'memo' => $draft->memo,
            'currency' => $draft->currency,
            'totalMinor' => $draft->total_minor,
            'submittedBy' => $draft->submitter->name,
            'submittedAt' => $draft->created_at->toIso8601String(),
            'own' => $draft->submitted_by === $me,
            'reviewedBy' => $draft->reviewer?->name,
            'reviewedAt' => $draft->reviewed_at?->toIso8601String(),
            'reviewNote' => $draft->review_note,
            'approvals' => ApprovalLevels::progress($draft),
            'approvedByMe' => in_array($me, ApprovalLevels::approverIds($draft), true),
            // Delegates approve in an approver's place; BillApprovals decides.
            'approvingFor' => $draft->status === BillDraft::PENDING && ! $approver && $draft->submitted_by !== $me
                ? $delegations->covering($user, $draft)?->delegator->name : null,
            'canCorrect' => $draft->status === BillDraft::RETURNED && $draft->submitted_by === $me && ! in_array($draft->id, $corrected, true),
            'corrects' => $draft->corrects?->number,
            'bill' => $draft->bill === null ? null : ['id' => $draft->bill->id, 'number' => $draft->bill->number],
            'lines' => array_map(fn (array $line) => [
                'account' => $accounts->get($line['account_id'])?->label() ?? 'Account removed',
                'description' => $line['description'],
                'amountMinor' => (int) $line['amount_minor'],
                'taxCode' => $line['tax_code_id'] === null ? null : $taxCodes->get($line['tax_code_id'])?->code,
            ], $draft->lines),
        ];

        return Inertia::render('bill-approvals/index', [
            'pending' => $pending->map($row)->values(),
            'decided' => $decided->map($row)->values(),
            'delegations' => $delegations->listFor($user, Delegations::BILL),
            'canDelegate' => $approver,
            'today' => CarbonImmutable::today()->toDateString(),
        ]);
    }

    public function approve(Request $request, BillDraft $draft, BillApprovals $approvals, Delegations $delegations): RedirectResponse
    {
        $data = $request->validate([
            'comment' => ['nullable', 'string', 'max:500'],
            'budget_override' => ['nullable', 'string', 'max:500'],
        ]);
        $user = $this->user($request);
        // An approver in their own right, or someone approving in an approver's place.
        $delegation = $user->can(BillApprovals::PERMISSION) ? null : $delegations->covering($user, $draft, verify: true);
        abort_if(! $user->can(BillApprovals::PERMISSION) && $delegation === null, 403);
        $result = $approvals->approve($draft, $user, $data['comment'] ?? null, $data['budget_override'] ?? null, $delegation);

        return back()->with('success', $result instanceof BillDraft
            ? "Your approval of {$draft->number} is recorded (".ApprovalLevels::given($result)." of {$result->approvals_required}); it waits for the next approver."
            : "{$draft->number} approved and recorded as bill {$result->number}.");
    }

    public function reject(Request $request, BillDraft $draft, BillApprovals $approvals): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']]);
        $approvals->reject($draft, $data['reason'], $this->user($request));

        return back()->with('success', "{$draft->number} rejected.");
    }

    public function returnForCorrection(Request $request, BillDraft $draft, BillApprovals $approvals): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']]);
        $approvals->returnForCorrection($draft, $data['reason'], $this->user($request));

        return back()->with('success', "{$draft->number} returned to {$draft->submitter->name} to correct.");
    }

    public function withdraw(Request $request, BillDraft $draft, BillApprovals $approvals): RedirectResponse
    {
        $approvals->withdraw($draft, $this->user($request));

        return back()->with('success', "{$draft->number} withdrawn.");
    }

    public function settings(Request $request, BillApprovals $approvals): RedirectResponse
    {
        $data = $request->validate([
            'bill_approval' => ['required', 'boolean'],
            'threshold' => ['nullable', 'string', Money::rule()],
        ]);
        $enabled = (bool) $data['bill_approval'];
        $threshold = ($data['threshold'] ?? '') === '' ? null : Money::toMinor($data['threshold']);
        $approvals->configure($enabled, $threshold);

        return back()->with('success', match (true) {
            ! $enabled => 'Bills are recorded without approval.',
            $threshold === null => 'Every bill entered by hand now needs someone else\'s approval before it is recorded.',
            default => 'Bills of '.Money::toMajor($threshold).' or more now need someone else\'s approval before they are recorded.',
        });
    }
}
