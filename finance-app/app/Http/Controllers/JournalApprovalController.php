<?php

namespace App\Http\Controllers;

use App\Finance\ApprovalLevels;
use App\Finance\Delegations;
use App\Finance\JournalApprovals;
use App\Finance\Money;
use App\Finance\PaymentPolicy;
use App\Finance\StoredLines;
use App\Models\Account;
use App\Models\DimensionValue;
use App\Models\JournalDraft;
use App\Models\PaymentRequest;
use App\Models\RecurringJournal;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Journal approvals: manual journals waiting for a second person, the
 * latest decisions.
 */
class JournalApprovalController extends Controller
{
    public function index(Request $request, JournalApprovals $approvals, PaymentPolicy $payments, Delegations $delegations): Response
    {
        $user = $this->user($request);
        $me = $user->id;
        $approver = $user->can(JournalApprovals::PERMISSION);
        $pending = JournalDraft::query()->with(['submitter', 'corrects', 'approvalSteps.decider', 'approvalSteps.delegator'])->where('status', JournalDraft::PENDING)->orderBy('created_at')->get();
        $decided = JournalDraft::query()->with(['submitter', 'reviewer', 'journal', 'corrects', 'approvalSteps.decider', 'approvalSteps.delegator'])->where('status', '!=', JournalDraft::PENDING)->orderByDesc('reviewed_at')->limit(50)->get();
        $corrected = JournalDraft::query()->whereIn('corrects_id', $decided->where('status', JournalDraft::RETURNED)->modelKeys())->pluck('corrects_id')->all();

        $lines = collect([...$pending, ...$decided])->flatMap(fn (JournalDraft $draft) => $draft->lines);
        $accounts = Account::query()->whereIn('id', $lines->pluck('account_id')->unique()->all())->get()->keyBy('id');
        $values = DimensionValue::query()->whereIn('id', StoredLines::dimensionIds($lines->all()))->get()->keyBy('id');

        $row = fn (JournalDraft $draft) => [
            'id' => $draft->id,
            'number' => $draft->number,
            'date' => $draft->entry_date->toDateString(),
            'memo' => $draft->memo,
            'totalMinor' => $draft->total_minor,
            'status' => $draft->status,
            'submittedBy' => $draft->submitter->name,
            'submittedAt' => $draft->created_at->toIso8601String(),
            'own' => $draft->submitted_by === $me,
            'reviewedBy' => $draft->reviewer?->name,
            'reviewedAt' => $draft->reviewed_at?->toIso8601String(),
            'reviewNote' => $draft->review_note,
            'approvals' => ApprovalLevels::progress($draft),
            // Already approved by me: the next approval is someone else's.
            'approvedByMe' => in_array($me, ApprovalLevels::approverIds($draft), true),
            // Returned to me and not corrected yet: I enter it again.
            'canCorrect' => $draft->status === JournalDraft::RETURNED && $draft->submitted_by === $me && ! in_array($draft->id, $corrected, true),
            'corrects' => $draft->corrects?->number,
            // For showing the buttons: JournalApprovals decides. Delegates approve in an approver's place.
            'approvingFor' => $draft->status === JournalDraft::PENDING && ! $approver && $draft->submitted_by !== $me
                ? $delegations->covering($user, $draft)?->delegator->name : null,
            'journal' => $draft->journal === null ? null : ['id' => $draft->journal->id, 'number' => $draft->journal->number],
            'lines' => array_map(fn (array $line) => [
                'account' => $accounts->get($line['account_id'])?->label() ?? 'Account removed',
                'description' => $line['description'] ?? null,
                'debitMinor' => (int) $line['debit_minor'],
                'creditMinor' => (int) $line['credit_minor'],
                'dimensions' => implode(' · ', array_filter(array_map(fn (string $id) => $values->get($id)?->label(), StoredLines::dimensionIds([$line])))),
            ], $draft->lines),
        ];

        $banks = $payments->bankIds();

        return Inertia::render('journal-approvals/index', [
            'pending' => $pending->map($row)->values(),
            'decided' => $decided->map($row)->values(),
            'delegations' => $delegations->listFor($user, Delegations::JOURNAL),
            'canDelegate' => $approver,
            'today' => CarbonImmutable::today()->toDateString(),
            'recurringAwaiting' => RecurringJournal::query()->where('active', true)->get()->reject(fn (RecurringJournal $template) => $approvals->recurringCleared($template, $banks))->count(),
        ]);
    }

    public function approve(Request $request, JournalDraft $draft, JournalApprovals $approvals, Delegations $delegations): RedirectResponse
    {
        $data = $request->validate(['comment' => ['nullable', 'string', 'max:500']]);
        $user = $this->user($request);
        // An approver in their own right, or someone approving in an approver's place.
        $delegation = $user->can(JournalApprovals::PERMISSION) ? null : $delegations->covering($user, $draft, verify: true);
        abort_if(! $user->can(JournalApprovals::PERMISSION) && $delegation === null, 403);
        $result = $approvals->approve($draft, $user, $data['comment'] ?? null, $delegation);

        return back()->with('success', match (true) {
            $result instanceof JournalDraft => "Your approval of {$draft->number} is recorded (".ApprovalLevels::given($result)." of {$result->approvals_required}); it waits for the next approver.",
            $result instanceof PaymentRequest => "{$draft->number} approved. It takes money out of a bank, so it now waits as payment request {$result->number}.",
            default => "{$draft->number} approved and posted as {$result->number}.",
        });
    }

    public function reject(Request $request, JournalDraft $draft, JournalApprovals $approvals): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']]);
        $approvals->reject($draft, $data['reason'], $this->user($request));

        return back()->with('success', "{$draft->number} rejected.");
    }

    public function returnForCorrection(Request $request, JournalDraft $draft, JournalApprovals $approvals): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']]);
        $approvals->returnForCorrection($draft, $data['reason'], $this->user($request));

        return back()->with('success', "{$draft->number} returned to {$draft->submitter->name} to correct.");
    }

    public function withdraw(Request $request, JournalDraft $draft, JournalApprovals $approvals): RedirectResponse
    {
        $approvals->withdraw($draft, $this->user($request));

        return back()->with('success', "{$draft->number} withdrawn.");
    }

    public function settings(Request $request, JournalApprovals $approvals): RedirectResponse
    {
        $data = $request->validate([
            'journal_approval' => ['required', 'boolean'],
            'threshold' => ['nullable', 'string', Money::rule()],
        ]);
        $enabled = (bool) $data['journal_approval'];
        $threshold = ($data['threshold'] ?? '') === '' ? null : Money::toMinor($data['threshold']);
        $approvals->configure($enabled, $threshold);

        return back()->with('success', match (true) {
            ! $enabled => 'Manual journals post without approval.',
            $threshold === null => 'Every manual journal now needs a second person\'s approval.',
            default => 'Manual journals of '.Money::toMajor($threshold).' or more now need a second person\'s approval.',
        });
    }
}
