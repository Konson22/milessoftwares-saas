<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\WorksInBranch;
use App\Models\Expense;
use App\Models\ExpenseApproval;
use App\Models\ExpenseCategory;
use App\Models\ExpensePolicy;
use App\Models\ExpenseSchedule;
use App\Models\PaymentMethod;
use App\Models\Shift;
use App\Models\User;
use App\Petrol\Audit;
use App\Petrol\Cashbook;
use App\Petrol\Currencies;
use App\Petrol\ExpenseAuthority;
use App\Petrol\ExpenseCycles;
use App\Petrol\Permissions;
use App\Petrol\Rates;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Miles\PlatformClient\Access\CurrentAccess;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExpenseController extends Controller
{
    use WorksInBranch;

    public function index(): Response
    {
        $branchId = $this->branchId();
        $me = auth()->id();
        $users = fn (array $ids) => User::query()->whereIn('id', array_filter($ids))->pluck('name', 'id');
        $rows = Expense::query()->where('branch_id', $branchId)->latest('created_at')->limit(80)->get();
        $names = $users($rows->flatMap(fn (Expense $e) => [$e->recorded_by, $e->approved_by, $e->paid_by])->unique()->values()->all());
        $history = ExpenseApproval::query()->whereIn('expense_id', $rows->pluck('id'))->orderBy('acted_at')->get()->groupBy('expense_id');
        $historyNames = $users($history->flatten()->pluck('acted_by')->unique()->values()->all());
        $authority = app(ExpenseAuthority::class);
        $canApprove = $this->canHere(Permissions::EXPENSES_APPROVE);

        return Inertia::render('expenses/index', [
            'expenses' => $rows->map(fn (Expense $expense) => [
                'id' => $expense->id,
                'reference' => $expense->reference,
                'category' => $expense->category,
                'description' => $expense->description,
                'payee' => $expense->payee,
                'amountMinor' => $expense->amount_minor,
                'requestedMinor' => $expense->requested_minor ?? $expense->amount_minor,
                'approvedMinor' => $expense->approved_minor,
                'paidMinor' => $expense->paid_minor,
                'currency' => $expense->currency ?: Money::currency(),
                'paidFrom' => $expense->paid_from,
                'incurredOn' => $expense->incurred_on->toDateString(),
                'status' => $expense->approval_status,
                'paymentStatus' => $expense->payment_status,
                'level' => $expense->required_level,
                'selfAuthorised' => (bool) $expense->self_authorised,
                'mine' => $expense->recorded_by === $me,
                'paidByMe' => $expense->paid_by === $me,
                'recordedBy' => $names[$expense->recorded_by] ?? null,
                'approvedBy' => $expense->approved_by === null ? null : ($names[$expense->approved_by] ?? null),
                'paidBy' => $expense->paid_by === null ? null : ($names[$expense->paid_by] ?? null),
                'decisionNote' => $expense->decision_note,
                'hasReceipt' => $expense->receipt_path !== null,
                'noReceiptReason' => $expense->no_receipt_reason,
                'history' => ($history[$expense->id] ?? collect())->map(fn (ExpenseApproval $step) => [
                    'action' => $step->action,
                    'amountMinor' => $step->amount_minor,
                    'note' => $step->note,
                    'by' => $historyNames[$step->acted_by] ?? null,
                    'at' => $step->acted_at->toIso8601String(),
                ])->values(),
            ]),
            'methods' => PaymentMethod::query()->where('branch_id', $branchId)->where('active', true)->whereIn('kind', [PaymentMethod::CASH, PaymentMethod::BANK])->orderBy('name')->get(['id', 'name', 'kind']),
            'openShift' => Shift::query()->where('branch_id', $branchId)->where('status', Shift::OPEN)->exists(),
            'categories' => ExpenseCategory::query()->where('active', true)->orderBy('name')->get(['id', 'name', 'code', 'default_type', 'always_approve']),
            'schedules' => ExpenseSchedule::query()->where('branch_id', $branchId)->orderBy('next_due_on')->get(),
            'canManage' => $this->canHere(Permissions::EXPENSES_MANAGE),
            'canApprove' => $canApprove,
            'canCategorise' => $this->canCategorise(),
            'canSetLimits' => $this->canSetLimits(),
            'policies' => collect(app(Currencies::class)->acceptedCodes($branchId))->map(fn (string $code) => $authority->policy($branchId, $code))->values(),
            'idempotencyKey' => (string) Str::uuid(),
        ]);
    }

    public function store(Request $request, Cashbook $cashbook): RedirectResponse
    {
        $validated = $request->validate([
            'category_id' => ['required', 'uuid'],
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', Money::anyRule()],
            'currency' => ['nullable', Rule::in(app(Currencies::class)->acceptedCodes($this->branchId()))],
            'paid_from' => ['required', Rule::in([Expense::CASH, Expense::BANK])],
            'payee' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['nullable', 'uuid'],
            'receipt' => ['nullable', 'file', 'max:5120', 'mimes:jpg,jpeg,png,webp,pdf'],
            'no_receipt_reason' => ['nullable', 'string', 'max:250'],
        ]);

        $category = ExpenseCategory::query()->whereKey($validated['category_id'])->where('active', true)->first();
        if ($category === null) {
            throw ValidationException::withMessages(['category_id' => 'Choose an approved category.']);
        }
        $currency = strtoupper($validated['currency'] ?? Money::currency());
        $receipt = $request->file('receipt')?->store('expense-receipts/'.$this->branchId(), 'local');
        $minor = Money::input($validated['amount'], $currency);
        $snapshot = app(Rates::class)->snapshot($this->branchId(), $currency, $minor);
        $shift = Shift::query()->where('branch_id', $this->branchId())->where('status', Shift::OPEN)->first();
        $expense = $cashbook->expense(
            $this->branchId(),
            $shift,
            $category->name,
            trim($validated['description']),
            $minor,
            $validated['paid_from'],
            $this->member($request),
            $this->text($validated['idempotency_key'] ?? null),
            [
                'category_id' => $category->id,
                'currency' => $snapshot['currency'],
                'fx_base' => $snapshot['fx_base'],
                'fx_quote' => $snapshot['fx_quote'],
                'fx_rate_minor' => $snapshot['fx_rate_minor'],
                'reporting_amount_minor' => $snapshot['reporting_minor'],
                'payee' => $this->text($validated['payee'] ?? null),
                'receipt_path' => $receipt ?: null,
                'no_receipt_reason' => $this->text($validated['no_receipt_reason'] ?? null),
            ],
        );

        $message = match (true) {
            $expense->paid_from !== Expense::CASH => 'Expense recorded.',
            $expense->payment_status === Expense::PAID => 'Within your limit: '.$expense->reference.' is paid from the drawer.',
            $expense->required_level === Expense::LEVEL_ADMIN => $expense->reference.' is above the manager limit and waits for the business owner. Pay it once approved.',
            default => $expense->reference.' waits for a manager. Pay it from the drawer once approved.',
        };

        return back()->with('success', $message);
    }

    public function category(Request $request): RedirectResponse
    {
        abort_unless($this->canCategorise(), 403);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:32'],
            'description' => ['nullable', 'string', 'max:255'],
            'default_type' => ['required', Rule::in([ExpenseCategory::ONCE, ExpenseCategory::RECURRING])],
            'always_approve' => ['nullable', 'boolean'],
        ]);
        ExpenseCategory::query()->create([
            'name' => trim($validated['name']),
            'code' => strtoupper(trim($validated['code'])),
            'description' => $this->text($validated['description'] ?? null),
            'default_type' => $validated['default_type'],
            'always_approve' => (bool) ($validated['always_approve'] ?? false),
            'active' => true,
        ]);

        return back()->with('success', 'Category added for every station.');
    }

    public function schedule(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'category_id' => ['required', 'uuid'],
            'frequency' => ['required', Rule::in(ExpenseSchedule::FREQUENCIES)],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['nullable', 'date'],
            'amount' => ['required', Money::anyRule()],
            'currency' => ['nullable', Rule::in(app(Currencies::class)->acceptedCodes($this->branchId()))],
            'payee' => ['nullable', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:255'],
        ]);
        $category = ExpenseCategory::query()->whereKey($validated['category_id'])->where('active', true)->first();
        if ($category === null) {
            throw ValidationException::withMessages(['category_id' => 'Choose an approved category.']);
        }
        ExpenseSchedule::query()->create([
            'branch_id' => $this->branchId(),
            'category_id' => $category->id,
            'frequency' => $validated['frequency'],
            'starts_on' => $validated['starts_on'],
            'ends_on' => $validated['ends_on'] ?? null,
            'next_due_on' => $validated['starts_on'],
            'amount_minor' => Money::input($validated['amount'], $validated['currency'] ?? null),
            'currency' => strtoupper($validated['currency'] ?? Money::currency()),
            'payee' => $this->text($validated['payee'] ?? null),
            'description' => trim($validated['description']),
            'active' => true,
            'status' => ExpenseSchedule::ACTIVE,
            'created_by' => $this->member($request)->id,
        ]);

        return back()->with('success', 'Schedule saved. It is not an expense until a due date is generated.');
    }

    public function generate(Request $request, ExpenseCycles $cycles): RedirectResponse
    {
        $made = $cycles->generateDue($this->member($request), $this->branchId());

        return back()->with('success', $made === 0 ? 'Nothing is due.' : $made.' expense'.($made === 1 ? '' : 's').' recorded from schedules. They are not marked paid.');
    }

    public function pause(ExpenseSchedule $schedule, ExpenseCycles $cycles): RedirectResponse
    {
        $this->ensureHere($schedule->branch_id);
        $cycles->pause($schedule);

        return back()->with('success', 'Schedule paused. Due dates already recorded stay on the books.');
    }

    public function resume(ExpenseSchedule $schedule, ExpenseCycles $cycles): RedirectResponse
    {
        $this->ensureHere($schedule->branch_id);
        $cycles->resume($schedule);

        return back()->with('success', 'Schedule resumed. Missed dates are recorded the next time due expenses are generated.');
    }

    public function end(ExpenseSchedule $schedule, ExpenseCycles $cycles): RedirectResponse
    {
        $this->ensureHere($schedule->branch_id);
        $cycles->end($schedule);

        return back()->with('success', 'Schedule ended.');
    }

    public function approve(Request $request, Expense $expense, Cashbook $cashbook): RedirectResponse
    {
        $this->ensureHere($expense->branch_id);
        $validated = $request->validate([
            'decision_note' => ['nullable', 'string', 'max:250'],
            'approved_amount' => ['nullable', Money::anyRule()],
        ]);
        $amount = ($validated['approved_amount'] ?? '') === '' ? null : Money::input($validated['approved_amount'], $expense->currency, 'approved_amount');
        $cashbook->approveExpense($expense, $this->member($request), $validated['decision_note'] ?? null, $amount);

        return back()->with('success', $expense->paid_from === Expense::CASH
            ? 'Expense approved. The cashier pays it from the drawer.'
            : 'Expense approved.');
    }

    public function reject(Request $request, Expense $expense, Cashbook $cashbook): RedirectResponse
    {
        $this->ensureHere($expense->branch_id);
        $validated = $request->validate(['decision_note' => ['required', 'string', 'max:250']]);
        $cashbook->rejectExpense($expense, $this->member($request), $validated['decision_note']);

        return back()->with('success', 'Expense refused. Nothing left the drawer.');
    }

    public function ask(Request $request, Expense $expense, Cashbook $cashbook): RedirectResponse
    {
        $this->ensureHere($expense->branch_id);
        $validated = $request->validate(['decision_note' => ['required', 'string', 'max:250']]);
        $cashbook->askExpense($expense, $this->member($request), $validated['decision_note']);

        return back()->with('success', 'Question sent back to the person who asked.');
    }

    public function resubmit(Request $request, Expense $expense, Cashbook $cashbook): RedirectResponse
    {
        $this->ensureHere($expense->branch_id);
        $validated = $request->validate(['answer' => ['required', 'string', 'max:250'], 'payee' => ['nullable', 'string', 'max:255']]);
        $cashbook->resubmitExpense($expense, $this->member($request), $validated['answer'], $validated['payee'] ?? null);

        return back()->with('success', 'Sent back for a decision.');
    }

    public function pay(Request $request, Expense $expense, Cashbook $cashbook): RedirectResponse
    {
        $this->ensureHere($expense->branch_id);
        $paid = $cashbook->payExpense($expense, $this->member($request));

        return back()->with('success', ($paid->reference ?? 'Expense').' paid from the drawer.');
    }

    public function cancel(Request $request, Expense $expense, Cashbook $cashbook): RedirectResponse
    {
        $this->ensureHere($expense->branch_id);
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:250']]);
        $member = $this->member($request);
        abort_unless($expense->recorded_by === $member->id || $this->canHere(Permissions::EXPENSES_APPROVE), 403);
        $cashbook->cancelExpense($expense, $member, $validated['reason'] ?? 'Cancelled');

        return back()->with('success', 'Expense cancelled.');
    }

    public function reverse(Request $request, Expense $expense, Cashbook $cashbook): RedirectResponse
    {
        $this->ensureHere($expense->branch_id);
        $validated = $request->validate(['reason' => ['required', 'string', 'max:250']]);
        $cashbook->reverseExpense($expense, $this->member($request), $validated['reason']);

        return back()->with('success', 'Payment reversed. The cash is back in the drawer and the original stays on record.');
    }

    public function receipt(Expense $expense): StreamedResponse
    {
        $this->ensureHere($expense->branch_id);
        abort_if($expense->receipt_path === null || ! Storage::disk('local')->exists($expense->receipt_path), 404);

        return Storage::disk('local')->response($expense->receipt_path, null, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * Spending limits per currency, for this branch or (with `scope=organization`)
     * every branch. Owner or organisation-wide station managers only, like
     * tolerances: a branch must not widen its own limits. Audited.
     */
    public function policy(Request $request, Audit $audit): RedirectResponse
    {
        abort_unless($this->canSetLimits(), 403);
        $validated = $request->validate([
            'currency' => ['required', Rule::in(app(Currencies::class)->acceptedCodes($this->branchId()))],
            'scope' => ['required', Rule::in(['branch', 'organization'])],
            'cashier_limit' => ['required', Money::anyRule()],
            'cashier_daily' => ['nullable', Money::anyRule()],
            'manager_limit' => ['nullable', Money::anyRule()],
            'receipt_required' => ['nullable', 'boolean'],
        ]);
        $currency = strtoupper($validated['currency']);
        $minor = fn (?string $value, string $field) => $value === null || $value === '' ? null : Money::input($value, $currency, $field);
        $cashier = (int) $minor($validated['cashier_limit'], 'cashier_limit');
        $daily = $minor($validated['cashier_daily'] ?? null, 'cashier_daily');
        $manager = $minor($validated['manager_limit'] ?? null, 'manager_limit');
        if ($daily !== null && $daily < $cashier) {
            throw ValidationException::withMessages(['cashier_daily' => 'The daily limit cannot be below the limit for one expense.']);
        }
        if ($manager !== null && $manager < $cashier) {
            throw ValidationException::withMessages(['manager_limit' => 'The manager limit cannot be below the cashier limit.']);
        }
        $branch = $validated['scope'] === 'branch' ? $this->branchId() : null;
        $member = $this->member($request);

        DB::transaction(function () use ($branch, $currency, $cashier, $daily, $manager, $validated, $member, $audit) {
            $current = ExpensePolicy::query()->where('branch_id', $branch)->where('currency', $currency)->whereNull('effective_to')->lockForUpdate()->get();
            ExpensePolicy::query()->whereIn('id', $current->pluck('id'))->update(['effective_to' => now()]);
            $policy = ExpensePolicy::query()->create([
                'branch_id' => $branch,
                'currency' => $currency,
                'cashier_limit_minor' => $cashier,
                'cashier_daily_minor' => $daily,
                'manager_limit_minor' => $manager,
                'receipt_required' => (bool) ($validated['receipt_required'] ?? false),
                'effective_from' => now(),
                'created_by' => $member->id,
            ]);
            $first = $current->first();
            $audit->record($member, 'expense.policy', $policy, $first === null ? null : [
                'cashier_limit_minor' => $first->cashier_limit_minor,
                'cashier_daily_minor' => $first->cashier_daily_minor,
                'manager_limit_minor' => $first->manager_limit_minor,
            ], [
                'branch_id' => $branch,
                'currency' => $currency,
                'cashier_limit_minor' => $cashier,
                'cashier_daily_minor' => $daily,
                'manager_limit_minor' => $manager,
            ], $branch);
        });

        return back()->with('success', 'Spending limits saved for '.($branch === null ? 'every station' : 'this station').' in '.$currency.'.');
    }

    private function canSetLimits(): bool
    {
        $access = app(CurrentAccess::class)->get();

        return $access !== null && ($access->isOwner
            || ($access->allowsIn(Permissions::STATIONS_MANAGE) && $access->branchesFor(Permissions::STATIONS_MANAGE) === null));
    }

    private function canCategorise(): bool
    {
        $access = app(CurrentAccess::class)->get();

        return $access !== null
            && $access->allowsIn(Permissions::EXPENSE_CATEGORIES)
            && $access->branchesFor(Permissions::EXPENSE_CATEGORIES) === null;
    }
}
