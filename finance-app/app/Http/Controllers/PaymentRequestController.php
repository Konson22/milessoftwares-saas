<?php

namespace App\Http\Controllers;

use App\Finance\ApprovalLevels;
use App\Finance\Attachments;
use App\Finance\Currencies;
use App\Finance\Delegations;
use App\Finance\Money;
use App\Finance\PaymentPolicy;
use App\Finance\PaymentRequests;
use App\Models\Account;
use App\Models\ApprovalDelegation;
use App\Models\Bill;
use App\Models\DimensionValue;
use App\Models\PaymentRequest;
use App\Models\ProjectSpendingRequest;
use App\Models\StaffMember;
use App\Models\Supplier;
use App\Models\User;
use App\Models\WithholdingRate;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Payment requests: supplier payments, expenses, employee advances and
 * transfers on their way through review, approval and disbursement.
 */
class PaymentRequestController extends Controller
{
    /** @var list<string> returned requests already raised again (set by index) */
    private array $corrected = [];

    /** @var list<string> open requests Projects raised, which are rejected rather than returned (set by index) */
    private array $fromProjects = [];

    public function index(Request $request): Response
    {
        $user = $this->user($request);
        $with = ['account', 'otherAccount', 'costCentre', 'preparer', 'reviewer', 'approver', 'disburser', 'closer', 'journal', 'corrects', 'approvalSteps.decider', 'approvalSteps.delegator'];
        $open = PaymentRequest::query()->with($with)->whereIn('status', PaymentRequest::OPEN)->orderBy('created_at')->get();
        $closed = PaymentRequest::query()->with($with)->whereNotIn('status', PaymentRequest::OPEN)->orderByDesc('updated_at')->limit(50)->get();
        $this->corrected = array_values(array_filter(PaymentRequest::query()->whereIn('corrects_id', $closed->where('status', PaymentRequest::RETURNED)->modelKeys())
            ->get(['corrects_id'])->map(fn (PaymentRequest $correction) => $correction->corrects_id)->all()));
        $this->fromProjects = array_values(array_filter(ProjectSpendingRequest::query()->whereIn('payment_request_id', $open->modelKeys())
            ->get(['payment_request_id'])->map(fn (ProjectSpendingRequest $spending) => $spending->payment_request_id)->all()));
        $documents = app(Attachments::class)->listForMany('payment_request', [...$open->modelKeys(), ...$closed->modelKeys()]);
        $row = fn (PaymentRequest $payment) => $this->row($payment, $user) + [
            'attachments' => $documents[$payment->id] ?? [],
            // The preparer adds the evidence, also after payment (the receipt).
            'canAttach' => $payment->prepared_by === $user->id && Attachments::canAdd($user, 'payment-requests'),
        ];

        return Inertia::render('payment-requests/index', [
            'open' => $open->map($row)->values(),
            'closed' => $closed->map($row)->values(),
            'today' => CarbonImmutable::today()->toDateString(),
            'delegations' => app(Delegations::class)->listFor($user, Delegations::PAYMENT),
            'canDelegate' => $user->can(Delegations::PERMISSION),
        ]);
    }

    public function create(Request $request, PaymentRequests $requests): Response
    {
        // Correcting a request returned to its preparer: the form starts from it.
        $corrects = is_string($request->query('corrects')) && Str::isUuid($request->query('corrects')) ? PaymentRequest::query()->find($request->query('corrects')) : null;
        if ($corrects !== null) {
            $requests->correctable($corrects, $this->user($request));
        }
        $supplierId = $corrects->supplier_id ?? $request->query('supplier');
        $supplier = is_string($supplierId) ? Supplier::query()->find($supplierId) : null;
        $kind = $corrects->kind ?? $request->query('kind');

        return Inertia::render('payment-requests/create', [
            'corrects' => $corrects === null ? null : [
                'id' => $corrects->id,
                'number' => $corrects->number,
                'note' => $corrects->close_note,
                'accountId' => $corrects->account_id,
                'otherAccountId' => $corrects->kind === PaymentRequest::EXPENSE ? $corrects->other_account_id : null,
                'toAccountId' => $corrects->kind === PaymentRequest::TRANSFER ? $corrects->other_account_id : null,
                'amount' => Money::toMajor($corrects->amount_minor),
                'description' => $corrects->description,
                'payee' => $corrects->payee,
                'costCentreId' => $corrects->cost_centre_id,
                'reference' => $corrects->details['reference'] ?? null,
                'staffMemberId' => $corrects->staff_member_id,
                'liquidateBy' => $corrects->details['liquidate_by'] ?? null,
                'withholdingRateId' => $corrects->details['withholding_rate_id'] ?? null,
            ],
            'withholdingRates' => WithholdingRate::query()->where('active', true)->orderBy('code')->get()->map(fn (WithholdingRate $rate) => ['id' => $rate->id, 'label' => "{$rate->label()} {$rate->name}", 'rateBp' => $rate->rate_bp]),
            'supplierWithholdingId' => $supplier?->withholding_rate_id,
            'staff' => StaffMember::query()->where('active', true)->orderBy('name')->get(['id', 'name', 'staff_number']),
            'kind' => in_array($kind, PaymentRequest::KINDS, true) ? $kind : PaymentRequest::EXPENSE,
            'suppliers' => Supplier::query()->orderBy('name')->get(['id', 'name']),
            'supplierId' => $supplier?->id,
            'bills' => $supplier === null ? [] : $supplier->bills()
                ->whereColumn('paid_minor', '<', 'total_minor')
                ->orderBy('bill_date')
                ->get()
                ->map(fn (Bill $bill) => BillController::row($bill)),
            'banks' => $this->accountOptions(bank: true),
            'accounts' => $this->accountOptions(bank: false),
            'dimensions' => $this->dimensionOptions(),
            'today' => CarbonImmutable::today()->toDateString(),
        ]);
    }

    public function store(Request $request, PaymentRequests $requests): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(PaymentRequest::KINDS)],
            'account_id' => ['required', 'uuid', $this->openAccount(bank: true)],
            'amount' => ['required', 'string', Money::rule()],
            'pay_on' => ['required', 'date_format:Y-m-d'],
            'description' => ['nullable', 'required_unless:kind,supplier', 'string', 'max:200'],
            'rate' => ['nullable', 'string', Currencies::RATE_RULE],
            'reference' => ['nullable', 'string', 'max:64'],
            'supplier_id' => ['required_if:kind,supplier', 'nullable', 'uuid', $this->ours('suppliers')],
            'withholding_rate_id' => ['nullable', 'uuid', $this->ours('withholding_rates')],
            'allocations' => ['nullable', 'array', 'max:200'],
            'allocations.*' => ['nullable', 'string', Money::rule()],
            'payee' => ['nullable', 'string', 'max:255'],
            'staff_member_id' => ['required_if:kind,advance', 'nullable', 'uuid', $this->ours('staff_members')],
            'liquidate_by' => ['required_if:kind,advance', 'nullable', 'date_format:Y-m-d', 'after_or_equal:pay_on'],
            'other_account_id' => ['required_if:kind,expense', 'nullable', 'uuid', $this->openAccount(bank: false)],
            'to_account_id' => ['required_if:kind,transfer', 'nullable', 'uuid', 'different:account_id', $this->openAccount(bank: true)],
            'received' => ['nullable', 'string', Money::rule()],
            'cost_centre_id' => ['nullable', 'uuid', $this->ours('dimension_values')->where('kind', DimensionValue::COST_CENTRE)],
            'project_id' => ['nullable', 'uuid', $this->ours('dimension_values')->where('kind', DimensionValue::PROJECT)],
            'confirm_duplicate' => ['nullable', 'boolean'],
            'corrects' => ['nullable', 'uuid', $this->ours('payment_requests')],
        ]);

        $from = Account::query()->findOrFail((string) $data['account_id']);
        $kind = (string) $data['kind'];
        $extra = [
            'corrects' => isset($data['corrects']) ? PaymentRequest::query()->findOrFail((string) $data['corrects']) : null,
            'confirm_duplicate' => (bool) ($data['confirm_duplicate'] ?? false),
            'reference' => $data['reference'] ?? null,
            'rate' => ($data['rate'] ?? '') === '' ? null : Currencies::normalize((string) $data['rate']),
        ];
        $currency = $from->currency;
        $description = (string) ($data['description'] ?? '');

        if ($kind === PaymentRequest::SUPPLIER) {
            $extra['supplier'] = Supplier::query()->findOrFail((string) $data['supplier_id']);
            [$extra['allocations'], $currency] = $this->billAllocations($data['allocations'] ?? [], $from);
            $extra['currency'] = $currency;
            $description = $description === '' ? "Payment to {$extra['supplier']->name}" : $description;
            $extra['withholding'] = isset($data['withholding_rate_id']) ? WithholdingRate::query()->findOrFail((string) $data['withholding_rate_id']) : null;
        }
        if ($kind === PaymentRequest::EXPENSE) {
            $extra['other_account'] = Account::query()->findOrFail((string) $data['other_account_id']);
            $extra['payee'] = $data['payee'] ?? null;
        }
        if ($kind === PaymentRequest::ADVANCE) {
            $extra['staff'] = StaffMember::query()->findOrFail((string) $data['staff_member_id']);
            $extra['payee'] = $extra['staff']->name;
            $extra['liquidate_by'] = $data['liquidate_by'];
        }
        if ($kind === PaymentRequest::EXPENSE || $kind === PaymentRequest::ADVANCE) {
            $extra['cost_centre'] = isset($data['cost_centre_id']) ? DimensionValue::query()->findOrFail((string) $data['cost_centre_id']) : null;
            $extra['project'] = isset($data['project_id']) ? DimensionValue::query()->findOrFail((string) $data['project_id']) : null;
        }
        if ($kind === PaymentRequest::TRANSFER) {
            $to = Account::query()->findOrFail((string) $data['to_account_id']);
            $extra['other_account'] = $to;
            $extra['received_minor'] = ($data['received'] ?? '') === '' ? null : $this->amountIn((string) $data['received'], $to->currency, 'received');
        }

        $payment = $requests->submit($kind, $from, $this->amountIn((string) $data['amount'], $currency), CarbonImmutable::parse((string) $data['pay_on']), $description, $this->user($request), $extra);

        return redirect()->route('payment-requests.index')->with('success', $payment->status === PaymentRequest::APPROVED
            ? "{$payment->number} is below the approval limit and ready to disburse."
            : "{$payment->number} is waiting for ".($payment->status === PaymentRequest::PENDING_REVIEW ? 'review.' : 'approval.'));
    }

    public function review(Request $request, PaymentRequest $paymentRequest, PaymentRequests $requests): RedirectResponse
    {
        $requests->review($paymentRequest, $this->user($request));

        return back()->with('success', "{$paymentRequest->number} reviewed; it now waits for approval.");
    }

    public function approve(Request $request, PaymentRequest $paymentRequest, PaymentRequests $requests): RedirectResponse
    {
        $data = $request->validate(['budget_override' => ['nullable', 'string', 'max:500'], 'comment' => ['nullable', 'string', 'max:500']]);
        $user = $this->user($request);
        $delegation = $this->delegation($user, $paymentRequest);
        $approved = $requests->approve($paymentRequest, $user, $data['budget_override'] ?? null, $delegation, $data['comment'] ?? null);

        if ($approved->status === PaymentRequest::PENDING_APPROVAL) {
            $progress = ApprovalLevels::progress($approved);

            return back()->with('success', "Your approval of {$approved->number} is recorded ({$progress['given']} of {$progress['required']}); it waits for the next approver.");
        }

        return back()->with('success', "{$paymentRequest->number} approved; it now waits to be disbursed.");
    }

    public function reject(Request $request, PaymentRequest $paymentRequest, PaymentRequests $requests): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']]);
        // A reviewer stops a request at review; past it, the decision is an approver's.
        $user = $this->user($request);
        if ($paymentRequest->status === PaymentRequest::PENDING_REVIEW && $user->can('finance.payments.review')) {
            // A reviewer's call.
        } else {
            $this->delegation($user, $paymentRequest);
        }

        $requests->reject($paymentRequest, $data['reason'], $user);

        return back()->with('success', "{$paymentRequest->number} rejected.");
    }

    /** Sent back to the preparer to correct: whoever may reject it may return it. */
    public function returnForCorrection(Request $request, PaymentRequest $paymentRequest, PaymentRequests $requests): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']]);
        $user = $this->user($request);
        if (! ($paymentRequest->status === PaymentRequest::PENDING_REVIEW && $user->can('finance.payments.review'))) {
            $this->delegation($user, $paymentRequest);
        }

        $requests->returnForCorrection($paymentRequest, $data['reason'], $user);

        return back()->with('success', "{$paymentRequest->number} returned to {$paymentRequest->preparer->name} to correct.");
    }

    public function withdraw(Request $request, PaymentRequest $paymentRequest, PaymentRequests $requests): RedirectResponse
    {
        $requests->withdraw($paymentRequest, $this->user($request));

        return back()->with('success', "{$paymentRequest->number} withdrawn.");
    }

    public function disburse(Request $request, PaymentRequest $paymentRequest, PaymentRequests $requests): RedirectResponse
    {
        $data = $request->validate([
            'paid_on' => ['required', 'date_format:Y-m-d'],
            'reference' => ['nullable', 'string', 'max:64'],
        ]);

        $paid = $requests->disburse($paymentRequest, CarbonImmutable::parse($data['paid_on']), ($data['reference'] ?? '') === '' ? null : $data['reference'], $this->user($request));

        return back()->with('success', "{$paid->number} disbursed and posted to the books.");
    }

    public function settings(Request $request, PaymentPolicy $policy): RedirectResponse
    {
        $data = $request->validate([
            'threshold' => ['nullable', 'string', Money::rule()],
            'payment_review' => ['required', 'boolean'],
        ]);

        $policy->configure(
            ($data['threshold'] ?? '') === '' ? null : Money::toMinor($data['threshold']),
            (bool) $data['payment_review'],
        );

        return back()->with('success', 'Payment approval rules saved.');
    }

    /**
     * Null for an approver acting in their own right; the delegation for one
     * acting in an approver's place; 403 for anyone else.
     */
    private function delegation(User $user, PaymentRequest $request): ?ApprovalDelegation
    {
        if ($user->can('finance.payments.approve')) {
            return null;
        }
        $delegation = app(Delegations::class)->covering($user, $request, verify: true);
        abort_if($delegation === null, 403);

        return $delegation;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(PaymentRequest $payment, User $user): array
    {
        $own = $payment->prepared_by === $user->id;
        $delegation = $user->can('finance.payments.approve') ? null : app(Delegations::class)->covering($user, $payment);
        $approves = $user->can('finance.payments.approve') || $delegation !== null;

        return [
            'id' => $payment->id,
            'number' => $payment->number,
            'kind' => $payment->kind,
            'status' => $payment->status,
            'description' => $payment->description,
            'payee' => $payment->payee,
            'from' => $payment->account->label(),
            'to' => $payment->otherAccount?->label(),
            'costCentre' => $payment->costCentre?->label(),
            'amountMinor' => $payment->amount_minor,
            'currency' => $payment->currency,
            'booksMinor' => $payment->books_minor,
            'payOn' => $payment->pay_on->toDateString(),
            'preparedBy' => $payment->preparer->name,
            'preparedAt' => $payment->created_at->toIso8601String(),
            'reviewedBy' => $payment->reviewer?->name,
            'approvedBy' => $payment->approver?->name,
            // Approvals given and needed, with every decision (App\Finance\ApprovalLevels).
            'approvals' => ApprovalLevels::progress($payment),
            'disbursedBy' => $payment->disburser?->name,
            'closedBy' => $payment->closer?->name,
            'closeNote' => $payment->close_note,
            'journal' => $payment->journal === null ? null : ['id' => $payment->journal->id, 'number' => $payment->journal->number],
            'own' => $own,
            // For showing and hiding buttons: App\Finance\PaymentRequests decides.
            'canReview' => $payment->status === PaymentRequest::PENDING_REVIEW && PaymentRequests::refusal($payment, 'review', $user->id) === null && $user->can('finance.payments.review'),
            'canApprove' => $payment->status === PaymentRequest::PENDING_APPROVAL && PaymentRequests::refusal($payment, 'approve', $user->id) === null && $approves,
            'canDisburse' => $payment->status === PaymentRequest::APPROVED
                && PaymentRequests::refusal($payment, 'disburse', $user->id) === null
                && $user->can('finance.payments.disburse'),
            'canReject' => in_array($payment->status, PaymentRequest::OPEN, true) && ! $own
                && ($approves || ($payment->status === PaymentRequest::PENDING_REVIEW && $user->can('finance.payments.review'))),
            // Approving in someone's place (App\Finance\Delegations), or approved so.
            'approvingFor' => $delegation?->delegator->name,
            'approvedFor' => $payment->details['approved_for'] ?? null,
            'canWithdraw' => in_array($payment->status, PaymentRequest::OPEN, true) && $own,
            // Returned for correction (only what was raised on the form), and corrected by raising it again.
            'canReturn' => in_array($payment->status, PaymentRequest::OPEN, true) && ! $own && in_array($payment->kind, PaymentRequest::KINDS, true)
                && ! in_array($payment->id, $this->fromProjects, true)
                && ($approves || ($payment->status === PaymentRequest::PENDING_REVIEW && $user->can('finance.payments.review'))),
            'canCorrect' => $payment->status === PaymentRequest::RETURNED && $own && ! in_array($payment->id, $this->corrected, true),
            'corrects' => $payment->corrects?->number,
            // Over budget when raised (BudgetControl): approval asks for a reason.
            'overBudget' => array_map(fn (array $row) => ['account' => $row['account'], 'overMinor' => $row['overMinor']], $payment->details['over_budget'] ?? []),
        ];
    }
}
