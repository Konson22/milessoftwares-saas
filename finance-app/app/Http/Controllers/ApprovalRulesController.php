<?php

namespace App\Http\Controllers;

use App\Finance\ApprovalLevels;
use App\Finance\Audit;
use App\Finance\Money;
use App\Models\AuditEvent;
use App\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * When journals and payments need approval, in one place of its own: whoever
 * sets the rules need not be able to see what waits under them. Holders of
 * finance.approvals.view (auditors among them) read the rules and how they
 * changed; only finance.approvals.configure changes them.
 */
class ApprovalRulesController extends Controller
{
    public function __invoke(Request $request, ApprovalLevels $levels): Response
    {
        $workspace = Workspace::current();
        $major = fn (?int $minor) => $minor === null ? '' : Money::toMajor($minor);
        $levelRows = fn (string $subject) => array_map(fn (array $level) => ['from' => Money::toMajor($level['min_amount_minor']), 'approvers' => $level['approvals_required']], $levels->levels($subject));

        return Inertia::render('approval-rules/index', [
            'canChange' => $this->user($request)->can('finance.approvals.configure'),
            'journals' => [
                'enabled' => $workspace->journal_approval ?? false,
                'threshold' => $major($workspace?->journal_approval_threshold_minor),
            ],
            'segregation' => Workspace::strictSegregation(),
            'payments' => [
                'threshold' => $major($workspace?->payment_approval_threshold_minor),
                'review' => $workspace->payment_review ?? false,
            ],
            'bills' => [
                'enabled' => $workspace->bill_approval ?? false,
                'threshold' => $major($workspace?->bill_approval_threshold_minor),
            ],
            // How many different people approve, by amount (one when no level applies).
            'levels' => [
                'journal' => $levelRows(ApprovalLevels::JOURNAL),
                'payment' => $levelRows(ApprovalLevels::PAYMENT),
                'bill' => $levelRows(ApprovalLevels::BILL),
                'max' => ApprovalLevels::MAX_APPROVERS,
            ],
            'budgets' => [
                'control' => $workspace->budget_control ?? false,
                'approval' => $workspace->budget_approval ?? false,
            ],
            'bankAdjustmentApproval' => $workspace->bank_adjustment_approval ?? false,
            'pettyCash' => [
                'max' => $major($workspace?->petty_cash_max_minor),
            ],
            'history' => AuditEvent::query()
                ->with('actor')
                ->where('action', 'like', 'approval_rules.%')
                ->orderByDesc('created_at')
                ->limit(20)
                ->get()
                ->map(fn (AuditEvent $event) => [
                    'id' => $event->id,
                    'at' => $event->created_at->toIso8601String(),
                    'by' => $event->actor?->name,
                    'rules' => match ($event->action) {
                        'approval_rules.payments_changed' => 'Payments',
                        'approval_rules.segregation_changed' => 'Separation of duties',
                        'approval_rules.petty_cash_changed' => 'Petty cash',
                        'approval_rules.budget_changed' => 'Budget control',
                        'approval_rules.budget_approval_changed' => 'Budget approval',
                        'approval_rules.bank_adjustment_approval_changed' => 'Bank adjustments',
                        'approval_rules.bills_changed' => 'Bills',
                        'approval_rules.levels_changed' => match ($event->after['subject'] ?? '') {
                            ApprovalLevels::PAYMENT => 'Payment approvers',
                            ApprovalLevels::BILL => 'Bill approvers',
                            default => 'Journal approvers',
                        },
                        default => 'Journals',
                    },
                    'before' => $this->describe($event->before ?? []),
                    'after' => $this->describe($event->after ?? []),
                ])
                ->values(),
        ]);
    }

    /**
     * Replaces the approval levels of journals or payments: rows of
     * levels[i][from] (an amount) and levels[i][approvers] (1 to 3).
     */
    public function levels(Request $request, string $subject, ApprovalLevels $levels): RedirectResponse
    {
        abort_unless(in_array($subject, ApprovalLevels::SUBJECTS, true), 404);
        $data = $request->validate([
            'levels' => ['nullable', 'array', 'max:10'],
            'levels.*.from' => ['required', 'string', Money::rule()],
            'levels.*.approvers' => ['required', 'integer', 'min:1', 'max:'.ApprovalLevels::MAX_APPROVERS],
        ]);
        $levels->configure($subject, array_values(array_map(fn (array $level) => [
            'min_amount_minor' => Money::toMinor((string) $level['from']),
            'approvals_required' => (int) $level['approvers'],
        ], $data['levels'] ?? [])));

        return back()->with('success', ucfirst($subject).' approvers saved.');
    }

    /**
     * Strict separation of duties (RFQ 5.14.05): on closes the cases the always-on rules leave open.
     */
    public function segregation(Request $request, Audit $audit): RedirectResponse
    {
        $data = $request->validate(['strict' => ['required', 'boolean']]);
        $workspace = Workspace::current();
        abort_if($workspace === null, 404);
        DB::transaction(function () use ($workspace, $data, $audit, $request) {
            $before = ['strict' => $workspace->strict_segregation];
            $workspace->forceFill(['strict_segregation' => (bool) $data['strict']])->save();
            $audit->record('approval_rules.segregation_changed', $workspace, $before, ['strict' => (bool) $data['strict']], $this->user($request));
        });

        return back()->with('success', 'Separation of duties saved.');
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    private function describe(array $rules): string
    {
        $parts = [];
        if (array_key_exists('enabled', $rules)) {
            $parts[] = $rules['enabled'] ? 'approval on' : 'approval off';
        }
        if (array_key_exists('threshold_minor', $rules)) {
            $parts[] = $rules['threshold_minor'] === null ? 'no limit' : 'from '.Money::toMajor((int) $rules['threshold_minor']);
        }
        if (array_key_exists('review', $rules)) {
            $parts[] = $rules['review'] ? 'reviewed first' : 'no review step';
        }
        if (array_key_exists('budget_control', $rules)) {
            $parts[] = $rules['budget_control'] ? 'spending over budget needs an override' : 'budgets not enforced';
        }
        if (array_key_exists('budget_approval', $rules)) {
            $parts[] = $rules['budget_approval'] ? 'budgets count once someone else approves them' : 'budgets count as made';
        }
        if (array_key_exists('bank_adjustment_approval', $rules)) {
            $parts[] = $rules['bank_adjustment_approval'] ? 'entries from bank statements need someone else\'s approval' : 'entries from bank statements post at once';
        }
        if (array_key_exists('levels', $rules)) {
            $parts[] = $rules['levels'] === [] ? 'one approver' : implode('; ', array_map(fn (array $level) => 'from '.Money::toMajor((int) $level['min_amount_minor']).': '.$level['approvals_required'].' approvers', $rules['levels']));
        }
        if (array_key_exists('max_minor', $rules)) {
            $parts[] = $rules['max_minor'] === null ? 'no limit set (no vouchers)' : 'up to '.Money::toMajor((int) $rules['max_minor']).' a voucher';
        }

        return implode(', ', $parts);
    }
}
