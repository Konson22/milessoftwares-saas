<?php

namespace App\Http\Controllers;

use App\Finance\Advances;
use App\Finance\Attachments;
use App\Finance\Money;
use App\Models\Account;
use App\Models\AdvanceSettlement;
use App\Models\StaffAdvance;
use App\Models\StaffMember;
use App\Support\XlsxExport;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Staff advances: the staff list, the register with its ageing, and
 * accountings and write-offs approved by someone else (App\Finance\Advances).
 */
class AdvanceController extends Controller
{
    public function index(Request $request, Advances $advances): Response|StreamedResponse
    {
        $today = CarbonImmutable::today();
        $ageing = $advances->ageing($today);
        if ($request->boolean('export')) {
            return XlsxExport::download("staff-advances-{$today->toDateString()}", [
                'Advance' => 'number', 'Staff' => 'staff', 'Purpose' => 'purpose', 'Field office' => 'costCentre', 'Project' => 'project', 'Paid' => 'paidOn', 'Account for by' => 'dueOn',
                'Days overdue' => 'daysOverdue', 'Amount' => 'amountMinor', 'Outstanding' => 'outstandingMinor',
            ], $ageing['rows']);
        }

        return Inertia::render('advances/index', $ageing + [
            'labels' => Advances::BUCKETS,
            'staff' => StaffMember::query()->orderBy('name')->get()->map(fn (StaffMember $staff) => [
                'id' => $staff->id,
                'name' => $staff->name,
                'staffNumber' => $staff->staff_number,
                'email' => $staff->email,
                'phone' => $staff->phone,
                'payrollReference' => $staff->payroll_reference,
                'active' => $staff->active,
            ]),
            'pending' => AdvanceSettlement::query()->with(['advance.staffMember', 'submitter'])->where('status', AdvanceSettlement::PENDING)->orderBy('created_at')->get()->map(fn (AdvanceSettlement $settlement) => [
                'advanceId' => $settlement->staff_advance_id,
                'advance' => $settlement->advance->number,
                'staff' => $settlement->advance->staffMember->name,
            ] + $this->settlement($settlement)),
            'settled' => StaffAdvance::query()->with('staffMember')->where('status', StaffAdvance::SETTLED)->orderByDesc('settled_at')->limit(50)->get()->map(fn (StaffAdvance $advance) => [
                'id' => $advance->id,
                'number' => $advance->number,
                'staff' => $advance->staffMember->name,
                'purpose' => $advance->purpose,
                'amountMinor' => $advance->amount_minor,
                'settledAt' => $advance->settled_at?->toDateString(),
            ]),
        ]);
    }

    public function show(Request $request, StaffAdvance $advance): Response
    {
        $advance->load(['staffMember', 'paymentRequest', 'settlements' => fn ($query) => $query->with(['submitter', 'decider', 'refundAccount'])->orderBy('created_at')]);

        return Inertia::render('advances/show', [
            'attachments' => app(Attachments::class)->listFor($advance),
            'canAttach' => Attachments::canAdd($request->user(), 'advances'),
            'advance' => [
                'id' => $advance->id,
                'number' => $advance->number,
                'staff' => $advance->staffMember->name,
                'purpose' => $advance->purpose,
                'request' => $advance->paymentRequest->number,
                'paidOn' => $advance->paid_on->toDateString(),
                'dueOn' => $advance->due_on->toDateString(),
                'status' => $advance->status,
                'amountMinor' => $advance->amount_minor,
                'settledMinor' => $advance->settled_minor,
                'outstandingMinor' => $advance->outstandingMinor(),
            ],
            'settlements' => $advance->settlements->map(fn (AdvanceSettlement $settlement) => $this->settlement($settlement))->values(),
            'accounts' => $this->accountOptions(bank: false),
            'banks' => array_values(array_filter($this->accountOptions(bank: true), fn (array $bank) => $bank['currency'] === null)),
            'dimensions' => $this->dimensionOptions(),
            'today' => CarbonImmutable::today()->toDateString(),
            'userId' => $this->user($request)->id,
        ]);
    }

    public function storeStaff(Request $request, Advances $advances): RedirectResponse
    {
        $staff = $advances->saveStaff(null, $this->staffData($request, null), $this->user($request));

        return back()->with('success', "{$staff->name} added.");
    }

    public function updateStaff(Request $request, StaffMember $staff, Advances $advances): RedirectResponse
    {
        $advances->saveStaff($staff, $this->staffData($request, $staff), $this->user($request));

        return back()->with('success', "{$staff->name} saved.");
    }

    public function account(Request $request, StaffAdvance $advance, Advances $advances): RedirectResponse
    {
        $data = $request->validate([
            'settled_on' => ['required', 'date_format:Y-m-d'],
            'lines' => ['nullable', 'array', 'max:100'],
            'lines.*.account_id' => ['required', 'uuid', $this->openAccount(bank: false)],
            'lines.*.description' => ['required', 'string', 'max:255'],
            'lines.*.amount' => ['required', 'string', Money::rule(), 'not_regex:/^0+(\.0+)?$/'],
            ...$this->lineDimensionRules(),
            'refund' => ['nullable', 'string', Money::rule()],
            'refund_account_id' => ['nullable', 'uuid', $this->openAccount(bank: true)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $lines = $this->storedLines(array_map(fn (array $line) => ['debit' => $line['amount']] + $line, $data['lines'] ?? []));
        $refund = ($data['refund'] ?? '') === '' ? 0 : $this->amountIn((string) $data['refund'], null, 'refund');
        $refundAccount = isset($data['refund_account_id']) ? Account::query()->findOrFail((string) $data['refund_account_id']) : null;

        $advances->account($advance, CarbonImmutable::parse((string) $data['settled_on']), $lines, $refund, $refundAccount, $data['note'] ?? null, $this->user($request));

        return back()->with('success', "Accounting for {$advance->number} submitted; someone else approves it.");
    }

    public function writeOff(Request $request, StaffAdvance $advance, Advances $advances): RedirectResponse
    {
        $data = $request->validate([
            'settled_on' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'string', Money::rule()],
            'note' => ['required', 'string', 'max:500'],
        ]);

        $advances->writeOff($advance, CarbonImmutable::parse((string) $data['settled_on']), $this->amountIn((string) $data['amount'], null), (string) $data['note'], $this->user($request));

        return back()->with('success', "Write-off of {$advance->number} submitted; someone else approves it.");
    }

    public function approve(Request $request, AdvanceSettlement $settlement, Advances $advances): RedirectResponse
    {
        $data = $request->validate(['budget_override' => ['nullable', 'string', 'max:500']]);
        $advances->approve($settlement, $this->user($request), $data['budget_override'] ?? null);

        return back()->with('success', 'Settlement approved and posted.');
    }

    public function reject(Request $request, AdvanceSettlement $settlement, Advances $advances): RedirectResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']]);
        $advances->reject($settlement, (string) $data['note'], $this->user($request));

        return back()->with('success', 'Settlement rejected.');
    }

    /**
     * @return array{name: string, staff_number: string|null, email: string|null, phone: string|null, payroll_reference: string|null, active: bool}
     */
    private function staffData(Request $request, ?StaffMember $staff): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'staff_number' => ['nullable', 'string', 'max:64', Rule::unique('staff_members')->where('organization_id', $this->organizationId())->ignore($staff?->id)],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:64'],
            'payroll_reference' => ['nullable', 'string', 'max:64'],
            'active' => ['nullable', 'boolean'],
        ]);

        return [
            'name' => (string) $data['name'],
            'staff_number' => $data['staff_number'] ?? null,
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
            'payroll_reference' => $data['payroll_reference'] ?? null,
            'active' => $staff === null || $request->boolean('active'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function settlement(AdvanceSettlement $settlement): array
    {
        return [
            'id' => $settlement->id,
            'kind' => $settlement->kind,
            'status' => $settlement->status,
            'settledOn' => $settlement->settled_on->toDateString(),
            'expensesMinor' => $settlement->expenses_minor,
            'refundMinor' => $settlement->refund_minor,
            'refundAccount' => $settlement->refundAccount?->label(),
            'totalMinor' => $settlement->total_minor,
            'lines' => array_map(fn (array $line) => ['description' => $line['description'], 'amountMinor' => $line['debit_minor']], $settlement->lines ?? []),
            'note' => $settlement->note,
            'submittedBy' => $settlement->submitter->name,
            'submittedById' => $settlement->submitted_by,
            'decidedBy' => $settlement->decider?->name,
            'decisionNote' => $settlement->decision_note,
            'journalId' => $settlement->journal_id,
        ];
    }
}
