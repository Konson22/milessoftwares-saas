<?php

namespace App\Http\Controllers;

use App\Finance\Attachments;
use App\Finance\Money;
use App\Finance\Reconciliation;
use App\Models\Account;
use App\Models\BankRule;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\JournalLine;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use OpenSpout\Reader\XLSX\Reader;

/**
 * Bank statements: import, matching to the ledger, and reconciliation.
 */
class BankStatementController extends Controller
{
    /** Unmatched lines that get ledger suggestions on the statement page. */
    private const SUGGESTED_LINES = 200;

    public function index(Reconciliation $reconciliation): Response
    {
        $banks = Account::query()->banks()->where('active', true)->orderBy('code')->get();
        $statements = BankStatement::query()
            ->with('account')
            ->withCount(['lines', 'lines as unmatched_count' => fn ($query) => $query->unmatched()])
            ->orderByDesc('ends_on')
            ->limit(200)
            ->get();

        return Inertia::render('reconciliation/index', [
            'banks' => $banks->map(function (Account $bank) use ($reconciliation) {
                $latest = $reconciliation->latest($bank);

                return [
                    'id' => $bank->id,
                    'label' => $bank->label(),
                    'lastEndsOn' => $latest?->ends_on->toDateString(),
                    'lastClosingMinor' => $latest?->closing_balance_minor,
                    'import' => $bank->bank_import,
                ];
            }),
            'statements' => $statements->map(fn (BankStatement $statement) => [
                'id' => $statement->id,
                'account' => $statement->account->label(),
                'reference' => $statement->reference,
                'startsOn' => $statement->starts_on->toDateString(),
                'endsOn' => $statement->ends_on->toDateString(),
                'openingMinor' => $statement->opening_balance_minor,
                'closingMinor' => $statement->closing_balance_minor,
                'lines' => (int) $statement->getAttribute('lines_count'),
                'unmatched' => (int) $statement->getAttribute('unmatched_count'),
                'reconciled' => $statement->reconciled(),
            ]),
        ]);
    }

    public function store(Request $request, Reconciliation $reconciliation): RedirectResponse
    {
        $data = $request->validate([
            'account_id' => ['required', 'uuid', $this->openAccount(bank: true)],
            'ends_on' => ['required', 'date_format:Y-m-d'],
            'reference' => ['nullable', 'string', 'max:64'],
            'opening_balance' => ['nullable', 'string', Money::signedRule()],
            'closing_balance' => ['required', 'string', Money::signedRule()],
            'rows' => ['present', 'array', 'max:5000'],
            'rows.*.date' => ['required', 'date_format:Y-m-d'],
            'rows.*.description' => ['required', 'string', 'max:500'],
            'rows.*.reference' => ['nullable', 'string', 'max:200'],
            'rows.*.amount' => ['required', 'string', Money::signedRule()],
            'mapping' => ['nullable', 'array'],
            'mapping.*' => ['nullable', 'string', 'max:100'],
        ]);

        $bank = Account::query()->whereKey($data['account_id'])->firstOrFail();
        $rows = [];
        foreach ($data['rows'] as $row) {
            $amount = Money::toSignedMinor($row['amount']);
            if ($amount !== 0) {
                $rows[] = [
                    'date' => CarbonImmutable::parse($row['date']),
                    'description' => $row['description'],
                    'reference' => ($row['reference'] ?? '') === '' ? null : $row['reference'],
                    'amount' => $amount,
                ];
            }
        }

        $result = $reconciliation->import(
            $bank,
            CarbonImmutable::parse($data['ends_on']),
            ($data['opening_balance'] ?? '') === '' ? null : Money::toSignedMinor($data['opening_balance']),
            Money::toSignedMinor($data['closing_balance']),
            $data['reference'] ?? null,
            $rows,
            $this->user($request),
        );

        if (isset($data['mapping'])) {
            $bank->forceFill(['bank_import' => $data['mapping']])->save();
        }

        $count = $result['statement']->lines()->count();

        return redirect()->route('reconciliation.show', $result['statement'])->with('success', "Statement imported: {$count} ".($count === 1 ? 'line' : 'lines')
            .($result['skipped'] > 0 ? "; {$result['skipped']} already on the previous statement skipped." : '.'));
    }

    /**
     * The first sheet of an Excel (.xlsx) statement as text cells, for the
     * same column mapping as a CSV file. Dates come as YYYY-MM-DD and
     * numbers with a full stop for decimals. Nothing is stored.
     */
    public function sheet(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimes:xlsx', 'max:5120']]);
        $reader = new Reader;
        $reader->open((string) $request->file('file')?->getRealPath());
        $cells = [];
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    if (count($cells) >= 5001) {
                        break;
                    }
                    $values = array_map(fn ($value) => match (true) {
                        $value instanceof \DateTimeInterface => $value->format('Y-m-d'),
                        is_float($value) => rtrim(rtrim(sprintf('%.6F', $value), '0'), '.'),
                        is_bool($value) => $value ? 'TRUE' : 'FALSE',
                        is_scalar($value) => trim((string) $value),
                        default => '',
                    }, array_slice($row->toArray(), 0, 50));
                    if (array_filter($values, fn (string $value) => $value !== '') !== []) {
                        $cells[] = $values;
                    }
                }
                break; // the first sheet only
            }
        } finally {
            $reader->close();
        }

        return response()->json(['cells' => $cells]);
    }

    public function show(Request $request, BankStatement $statement, Reconciliation $reconciliation): Response
    {
        $statement->load(['account', 'lines.journalLine.journal', 'lines.matchGroup.journalLines.journal', 'lines.adjustmentAccount', 'lines.adjuster', 'reconciler', 'importer']);
        $user = $this->user($request);
        $rules = BankRule::query()->with('account')->orderBy('position')->get();
        $suggested = 0;

        return Inertia::render('reconciliation/show', [
            'attachments' => app(Attachments::class)->listFor($statement),
            'canAttach' => Attachments::canAdd(request()->user(), 'bank-statements'),
            'statement' => [
                'id' => $statement->id,
                'account' => $statement->account->label(),
                'accountId' => $statement->account_id,
                'reference' => $statement->reference,
                'startsOn' => $statement->starts_on->toDateString(),
                'endsOn' => $statement->ends_on->toDateString(),
                'openingMinor' => $statement->opening_balance_minor,
                'closingMinor' => $statement->closing_balance_minor,
                'linesMinor' => (int) $statement->lines->sum('amount_minor'),
                'reconciledAt' => $statement->reconciled_at?->toIso8601String(),
                'reconciledBy' => $statement->reconciler?->name,
                'importedBy' => $statement->importer->name,
                'latest' => $reconciliation->latest($statement->account)?->id === $statement->id,
            ],
            'lines' => $statement->lines->map(function (BankStatementLine $line) use ($reconciliation, $rules, &$suggested, $statement, $user) {
                $open = ! $line->matched() && ! $statement->reconciled();
                $candidates = $open && $suggested++ < self::SUGGESTED_LINES ? $reconciliation->candidates($line) : collect();
                $rule = $open ? $rules->first(fn (BankRule $rule) => $rule->applies($line)) : null;

                return [
                    'id' => $line->id,
                    'date' => $line->line_date->toDateString(),
                    'description' => $line->description,
                    'reference' => $line->reference,
                    'amountMinor' => $line->amount_minor,
                    'match' => $line->journalLine === null ? null : [
                        'journalId' => $line->journalLine->journal_id,
                        'number' => $line->journalLine->journal->number,
                        'date' => $line->journalLine->journal->entry_date->toDateString(),
                        'memo' => $line->journalLine->journal->memo,
                    ],
                    'candidates' => $candidates->map(fn (JournalLine $candidate) => [
                        'id' => $candidate->id,
                        'journalId' => $candidate->journal_id,
                        'number' => (string) $candidate->getAttribute('number'),
                        'date' => substr((string) $candidate->getAttribute('entry_date'), 0, 10),
                        'memo' => (string) $candidate->getAttribute('memo'),
                    ])->values(),
                    'rule' => $rule === null ? null : ['accountId' => $rule->account_id, 'account' => $rule->account->label(), 'memo' => $rule->memo],
                    'group' => $line->matchGroup === null ? null : [
                        'id' => $line->matchGroup->id,
                        'ledger' => $line->matchGroup->journalLines->map(fn (JournalLine $cleared) => [
                            'journalId' => $cleared->journal_id,
                            'number' => $cleared->journal->number,
                            'date' => $cleared->journal->entry_date->toDateString(),
                            'amountMinor' => $cleared->debit_minor - $cleared->credit_minor,
                        ])->values(),
                    ],
                    'adjustment' => $line->adjustmentAccount === null ? null : [
                        'account' => $line->adjustmentAccount->label(),
                        'memo' => $line->adjustment_memo,
                        'by' => $line->adjuster?->name,
                        'own' => $line->adjustment_by === $user->id,
                    ],
                ];
            }),
            // Ledger lines not cleared yet, around the statement, for matching several together.
            'ledger' => $statement->reconciled() ? [] : $reconciliation->unclearedAround($statement)->map(fn (JournalLine $candidate) => [
                'id' => $candidate->id,
                'journalId' => $candidate->journal_id,
                'number' => (string) $candidate->getAttribute('number'),
                'date' => substr((string) $candidate->getAttribute('entry_date'), 0, 10),
                'memo' => (string) $candidate->getAttribute('memo'),
                'amountMinor' => $candidate->debit_minor - $candidate->credit_minor,
            ])->values(),
            'adjustmentApproval' => $reconciliation->adjustmentApproval(),
            'canApproveAdjustments' => $user->can(Reconciliation::APPROVE_PERMISSION),
            'accounts' => $this->accountOptions(bank: false),
            'report' => $reconciliation->report($statement),
        ]);
    }

    public function match(Request $request, BankStatementLine $line, Reconciliation $reconciliation): RedirectResponse
    {
        $data = $request->validate(['journal_line_id' => ['required', 'uuid', $this->ours('journal_lines')]]);

        $reconciliation->match($line, JournalLine::query()->whereKey($data['journal_line_id'])->firstOrFail(), $this->user($request));

        return back()->with('success', 'Line matched.');
    }

    /**
     * Several statement and ledger lines matched together.
     */
    public function group(Request $request, BankStatement $statement, Reconciliation $reconciliation): RedirectResponse
    {
        $data = $request->validate([
            'line_ids' => ['required', 'array', 'max:500'],
            'line_ids.*' => ['uuid'],
            'journal_line_ids' => ['required', 'array', 'max:500'],
            'journal_line_ids.*' => ['uuid'],
        ]);
        $reconciliation->matchGroup($statement, array_values(array_map('strval', $data['line_ids'])), array_values(array_map('strval', $data['journal_line_ids'])), $this->user($request));

        return back()->with('success', 'Lines matched together.');
    }

    public function approveAdjustment(Request $request, BankStatementLine $line, Reconciliation $reconciliation): RedirectResponse
    {
        $reconciliation->approveAdjustment($line, $this->user($request));

        return back()->with('success', 'Entry approved: entered in the books and matched.');
    }

    public function rejectAdjustment(Request $request, BankStatementLine $line, Reconciliation $reconciliation): RedirectResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']]);
        $reconciliation->rejectAdjustment($line, $data['note'], $this->user($request));

        return back()->with('success', 'Entry rejected.');
    }

    /**
     * Adjustment approval on or off (Approval rules, finance.approvals.configure).
     */
    public function adjustmentApproval(Request $request, Reconciliation $reconciliation): RedirectResponse
    {
        $data = $request->validate(['bank_adjustment_approval' => ['required', 'boolean']]);
        $reconciliation->configureAdjustmentApproval((bool) $data['bank_adjustment_approval']);

        return back()->with('success', 'Bank adjustment approval saved.');
    }

    public function unmatch(BankStatementLine $line, Reconciliation $reconciliation): RedirectResponse
    {
        $reconciliation->unmatch($line);

        return back()->with('success', 'Line unmatched.');
    }

    public function enter(Request $request, BankStatementLine $line, Reconciliation $reconciliation): RedirectResponse
    {
        $data = $request->validate([
            'account_id' => ['required', 'uuid', $this->openAccount(bank: false)],
            'memo' => ['nullable', 'string', 'max:255'],
        ]);

        $line = $reconciliation->enter($line, Account::query()->whereKey($data['account_id'])->firstOrFail(), ($data['memo'] ?? '') === '' ? null : $data['memo'], $this->user($request));

        if (! $line->matched()) {
            return back()->with('success', 'Entry proposed: someone else approves it.');
        }

        return back()->with('success', 'Entered in the books and matched'.($line->journalLine ? " ({$line->journalLine->journal->number})." : '.'));
    }

    public function auto(Request $request, BankStatement $statement, Reconciliation $reconciliation): RedirectResponse
    {
        $result = $reconciliation->autoMatch($statement, $this->user($request));

        return back()->with('success', "{$result['matched']} matched, {$result['entered']} entered by rules.");
    }

    public function reconcile(Request $request, BankStatement $statement, Reconciliation $reconciliation): RedirectResponse
    {
        $reconciliation->reconcile($statement, $this->user($request));

        return back()->with('success', 'Statement reconciled.');
    }

    public function undo(BankStatement $statement, Reconciliation $reconciliation): RedirectResponse
    {
        $reconciliation->undo($statement);

        return back()->with('success', 'Reconciliation undone.');
    }

    public function destroy(BankStatement $statement, Reconciliation $reconciliation): RedirectResponse
    {
        $reconciliation->delete($statement);

        return redirect()->route('reconciliation.index')->with('success', 'Statement removed.');
    }
}
