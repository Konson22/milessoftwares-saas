<?php

namespace App\Http\Controllers;

use App\Finance\Attachments;
use App\Finance\Audit;
use App\Finance\JournalApprovals;
use App\Finance\Ledger;
use App\Finance\Money;
use App\Finance\PaymentPolicy;
use App\Finance\PaymentRequests;
use App\Finance\StoredLines;
use App\Models\Account;
use App\Models\DimensionValue;
use App\Models\Journal;
use App\Models\JournalDraft;
use App\Models\JournalLine;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Journals: everything posted, manual entries, and reversals.
 */
class JournalController extends Controller
{
    /** Journals that may be reversed by hand; the rest belong to their document. */
    public const REVERSIBLE = [Journal::MANUAL, 'money_in', 'money_out', 'transfer'];

    public function index(Request $request): Response
    {
        [$from, $to] = $this->period($request, CarbonImmutable::today()->startOfMonth());
        $search = trim((string) $request->query('search', ''));

        $journals = Journal::query()
            ->whereDate('entry_date', '>=', $from)
            ->whereDate('entry_date', '<=', $to)
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->whereLike('number', "%{$search}%")
                ->orWhereLike('memo', "%{$search}%")
                ->orWhereLike('source_reference', "%{$search}%")))
            ->withSum('lines', 'debit_minor')
            ->orderByDesc('entry_date')
            ->orderByDesc('number')
            ->limit(500)
            ->get();

        return Inertia::render('journals/index', [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'search' => $search,
            'journals' => $journals->map(fn (Journal $journal) => [
                'id' => $journal->id,
                'number' => $journal->number,
                'date' => $journal->entry_date->toDateString(),
                'memo' => $journal->memo,
                'source' => $journal->source_app,
                'sourceType' => $journal->source_type,
                'sourceReference' => $journal->source_reference,
                'totalMinor' => (int) $journal->getAttribute('lines_sum_debit_minor'),
                'reversed' => $journal->reversed_by_id !== null,
                'reversal' => $journal->reversal_of_id !== null,
            ]),
        ]);
    }

    public function show(Journal $journal): Response
    {
        $journal->load(['lines.account', ...array_map(fn (string $kind) => 'lines.'.DimensionValue::relation($kind), DimensionValue::KINDS), 'creator', 'approver', 'reversalOf', 'reversedBy']);

        return Inertia::render('journals/show', [
            'attachments' => app(Attachments::class)->listFor($journal),
            'canAttach' => Attachments::canAdd(request()->user(), 'journals'),
            'journal' => [
                'id' => $journal->id,
                'number' => $journal->number,
                'date' => $journal->entry_date->toDateString(),
                'memo' => $journal->memo,
                'source' => $journal->source_app,
                'sourceType' => $journal->source_type,
                'sourceReference' => $journal->source_reference,
                'createdBy' => $journal->creator?->name,
                'createdAt' => $journal->created_at->toIso8601String(),
                'approvedBy' => $journal->approver?->name,
                'approvedAt' => $journal->approved_at?->toIso8601String(),
                'reversalOf' => $journal->reversalOf === null ? null : ['id' => $journal->reversalOf->id, 'number' => $journal->reversalOf->number],
                'reversedBy' => $journal->reversedBy === null ? null : ['id' => $journal->reversedBy->id, 'number' => $journal->reversedBy->number],
                'reversible' => $journal->reversed_by_id === null && $journal->reversal_of_id === null && in_array($journal->source_type, self::REVERSIBLE, true),
                'lines' => $journal->lines->map(fn (JournalLine $line) => [
                    'id' => $line->id,
                    'accountId' => $line->account_id,
                    'account' => $line->account->label(),
                    'description' => $line->description,
                    'debitMinor' => $line->debit_minor,
                    'creditMinor' => $line->credit_minor,
                    // Every value named, in kind order.
                    'dimensions' => array_values(array_filter(array_map(fn (string $kind) => $line->getRelation(DimensionValue::relation($kind))?->label(), DimensionValue::KINDS))),
                ]),
                'totalMinor' => $journal->total(),
            ],
        ]);
    }

    public function create(Request $request, JournalApprovals $approvals): Response
    {
        $workspace = Workspace::current();
        // Correcting a draft returned to its preparer: the form starts from it.
        $corrects = is_string($request->query('corrects')) && Str::isUuid($request->query('corrects')) ? JournalDraft::query()->find($request->query('corrects')) : null;
        if ($corrects !== null) {
            $approvals->correctable($corrects, $this->user($request));
        }

        return Inertia::render('journals/create', [
            'corrects' => $corrects === null ? null : [
                'id' => $corrects->id,
                'number' => $corrects->number,
                'note' => $corrects->review_note,
                'date' => $corrects->entry_date->toDateString(),
                'memo' => $corrects->memo,
                'lines' => StoredLines::forEditor($corrects->lines),
            ],
            // Whether it will wait for approval (the server decides again).
            'approval' => match (true) {
                ! $this->user($request)->can('finance.journals.post') => ['thresholdMinor' => null],
                $workspace?->journal_approval === true => ['thresholdMinor' => $workspace->journal_approval_threshold_minor],
                default => null,
            },
            'accounts' => $this->accountOptions(),
            'dimensions' => $this->dimensionOptions(),
            'today' => CarbonImmutable::today()->toDateString(),
        ]);
    }

    public function store(Request $request, Ledger $ledger, JournalApprovals $approvals, PaymentRequests $requests, Audit $audit): RedirectResponse
    {
        $data = $request->validate([
            'entry_date' => ['required', 'date_format:Y-m-d'],
            'memo' => ['required', 'string', 'max:255'],
            'lines' => ['required', 'array', 'min:2', 'max:100'],
            'lines.*.account_id' => ['required', 'uuid', $this->openAccount()],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
            'lines.*.debit' => ['nullable', 'string', Money::rule()],
            'lines.*.credit' => ['nullable', 'string', Money::rule()],
            ...$this->lineDimensionRules(),
            'corrects' => ['nullable', 'uuid', $this->ours('journal_drafts')],
        ]);
        $corrects = isset($data['corrects']) ? JournalDraft::query()->findOrFail((string) $data['corrects']) : null;
        if ($corrects !== null) {
            $approvals->correctable($corrects, $this->user($request));
        }

        // A second person approves it first: when the organization says so,
        // or when the member may only prepare journals, not post them.
        $stored = $this->storedLines($data['lines']);
        if ($approvals->required(StoredLines::total($stored)) || ! $this->user($request)->can('finance.journals.post')) {
            $draft = $approvals->submit(CarbonImmutable::parse($data['entry_date']), $data['memo'], $stored, $this->user($request), $corrects);

            return redirect()->route('journal-approvals.index')->with('success', "{$draft->number} is waiting for approval; it posts once someone else approves it.");
        }

        // Money leaving a bank from the approval limit up: a payment like any other.
        if ($approvals->heldAsPayment($stored)) {
            $held = $requests->holdJournal(CarbonImmutable::parse($data['entry_date']), $data['memo'], $stored, $this->user($request));

            return redirect()->route('payment-requests.index')->with('success', "{$held->number} is waiting for approval; the journal posts once it is approved and disbursed.");
        }

        $accounts = Account::query()->whereIn('id', array_column($data['lines'], 'account_id'))->get()->keyBy('id');
        $dimensions = $this->chosenDimensions($data['lines']);
        $lines = [];
        foreach ($data['lines'] as $index => $line) {
            $debit = ($line['debit'] ?? '') === '' ? 0 : Money::toMinor($line['debit']);
            $credit = ($line['credit'] ?? '') === '' ? 0 : Money::toMinor($line['credit']);
            $account = $accounts->get($line['account_id']);

            if ($account === null) {
                throw ValidationException::withMessages(["lines.{$index}.account_id" => 'Choose an account.']);
            }

            $lines[] = ['account' => $account, 'debit' => $debit, 'credit' => $credit, 'description' => $line['description'] ?? null] + $this->lineDimensions($line, $dimensions);
        }

        $journal = DB::transaction(function () use ($ledger, $data, $lines, $request, $audit, $stored, $corrects) {
            $journal = $ledger->post(CarbonImmutable::parse($data['entry_date']), $data['memo'], $lines, ['require_dimensions' => true], $this->user($request));
            $audit->record('journal.posted', $journal, null, ['entry_date' => $journal->entry_date->toDateString(), 'total_minor' => StoredLines::total($stored), 'manual' => true]
                + ($corrects === null ? [] : ['corrects' => $corrects->number]));

            return $journal;
        });

        return redirect()->route('journals.show', $journal)->with('success', "Journal {$journal->number} posted.");
    }

    public function reverse(Request $request, Journal $journal, Ledger $ledger, PaymentPolicy $policy, PaymentRequests $requests, Audit $audit): RedirectResponse
    {
        $data = $request->validate([
            'entry_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:200'],
        ]);

        if (! in_array($journal->source_type, self::REVERSIBLE, true)) {
            throw ValidationException::withMessages(['journal' => "{$journal->number} belongs to its document; correct it there."]);
        }

        $memo = "Reversal of {$journal->number}: {$data['reason']}";

        // Taking back money that came in takes it out of the bank: held like any payment.
        $out = $requests->reversalOutflow($journal);
        if ($out > 0 && $policy->holdsDirect($out)) {
            $held = $requests->holdReversal($journal, CarbonImmutable::parse($data['entry_date']), $memo, $this->user($request));

            return redirect()->route('payment-requests.index')->with('success', "{$held->number} is waiting for approval; {$journal->number} is reversed once it is approved and disbursed.");
        }

        $reversal = DB::transaction(function () use ($ledger, $journal, $data, $memo, $request, $audit) {
            $reversal = $ledger->reverse($journal, CarbonImmutable::parse($data['entry_date']), $memo, $this->user($request));
            $audit->record('journal.reversed', $journal, null, ['reversal' => $reversal->number, 'entry_date' => $reversal->entry_date->toDateString(), 'reason' => $data['reason']]);

            return $reversal;
        });

        return redirect()->route('journals.show', $reversal)->with('success', "{$journal->number} reversed by {$reversal->number}.");
    }
}
