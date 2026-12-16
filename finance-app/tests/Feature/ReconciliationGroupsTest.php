<?php

use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\BankMatchGroup;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\Journal;
use App\Models\JournalLine;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia as Assert;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/*
| Phase 6 banking (App\Finance\Reconciliation): Excel statements read for
| the column mapping, several statement and ledger lines matched together,
| and entries from statement lines approved by someone else when the
| organization asks for it.
*/

const RG_RECONCILER = [
    'finance.accounts.view', 'finance.journals.view', 'finance.journals.post', 'finance.journals.reverse',
    'finance.banking.view', 'finance.receipts.record', 'finance.banking.reconcile',
];

function rgUrl(string $path): string
{
    return test()->workspaceUrl('acme', $path);
}

function rgBank(string $code = '1010'): Account
{
    return test()->asTenant('acme', fn () => Account::query()->where('code', $code)->sole());
}

/** A bank entry: positive money in (from 4900), negative money out (to 6900). */
function rgEntry(string $date, string $amount, string $memo): JournalLine
{
    $in = ! str_starts_with($amount, '-');
    $amount = ltrim($amount, '-');
    test()->post(rgUrl('journals'), ['entry_date' => $date, 'memo' => $memo, 'lines' => [
        ['account_id' => rgBank($in ? '1010' : '6900')->id, 'debit' => $amount],
        ['account_id' => rgBank($in ? '4900' : '1010')->id, 'credit' => $amount],
    ]])->assertSessionHasNoErrors();

    return test()->asTenant('acme', fn () => JournalLine::query()->where('account_id', rgBank()->id)
        ->whereHas('journal', fn ($query) => $query->where('memo', $memo))->sole());
}

/** @param list<array{0: string, 1: string, 2: string}> $rows date, description, amount */
function rgImport(string $closing, array $rows): BankStatement
{
    test()->post(rgUrl('reconciliation'), [
        'account_id' => rgBank()->id, 'ends_on' => '2026-10-31', 'reference' => 'ST-1', 'opening_balance' => '0', 'closing_balance' => $closing,
        'rows' => array_map(fn (array $row) => ['date' => $row[0], 'description' => $row[1], 'reference' => null, 'amount' => $row[2]], $rows),
    ])->assertSessionHasNoErrors();

    return test()->asTenant('acme', fn () => BankStatement::query()->sole());
}

function rgLine(string $description): BankStatementLine
{
    return test()->asTenant('acme', fn () => BankStatementLine::query()->where('description', $description)->sole());
}

beforeEach(function () {
    $this->platform()->organization('acme');
    $this->setUpFinance('acme');
    $this->paymentLimit('acme');
    $this->actingAsMember('acme', RG_RECONCILER, user: $this->platformUser(['name' => 'Reconciler', 'email' => 'reconciler@acme.test']));
});

it('reads the first sheet of an Excel statement as text cells', function () {
    $path = tempnam(sys_get_temp_dir(), 'stmt').'.xlsx';
    $writer = new Writer;
    $writer->openToFile($path);
    $writer->addRow(Row::fromValues(['Date', 'Details', 'Amount']));
    // Banks' files carry a date format on date cells.
    $date = fn (string $day) => Cell::fromValue(new DateTimeImmutable($day), (new Style)->setFormat('dd/mm/yyyy'));
    $writer->addRow(new Row([$date('2026-10-03'), Cell::fromValue('Deposit'), Cell::fromValue(150.5)]));
    $writer->addRow(Row::fromValues(['', '', '']));
    $writer->addRow(new Row([$date('2026-10-20'), Cell::fromValue('Charges'), Cell::fromValue(-20)]));
    $writer->close();

    $this->post(rgUrl('reconciliation/sheet'), ['file' => new UploadedFile($path, 'october.xlsx', null, null, true)])
        ->assertOk()
        ->assertExactJson(['cells' => [['Date', 'Details', 'Amount'], ['2026-10-03', 'Deposit', '150.5'], ['2026-10-20', 'Charges', '-20']]]);

    $this->post(rgUrl('reconciliation/sheet'), ['file' => UploadedFile::fake()->create('october.csv', 1, 'text/csv')])->assertSessionHasErrors('file');
    @unlink($path);
});

it('matches several statement and ledger lines together when their totals agree, and takes a group apart', function () {
    $first = rgEntry('2026-10-02', '100', 'Receipt A');
    $second = rgEntry('2026-10-03', '50', 'Receipt B');
    $payment = rgEntry('2026-10-10', '-80', 'Supplier run');
    $statement = rgImport('70', [
        ['2026-10-04', 'Deposit', '150'],
        ['2026-10-11', 'Payment part 1', '-30'],
        ['2026-10-12', 'Payment part 2', '-50'],
    ]);
    $group = fn (array $lines, array $ledger) => $this->post(rgUrl("reconciliation/{$statement->id}/group"), [
        'line_ids' => array_map(fn (string $description) => rgLine($description)->id, $lines),
        'journal_line_ids' => array_map(fn (JournalLine $line) => $line->id, $ledger),
    ]);

    $group(['Deposit'], [$first])->assertSessionHasErrors('group'); // a single pair: match it on its own
    $group(['Deposit'], [$first, $payment])->assertSessionHasErrors('group'); // 150 against 20
    $group(['Deposit'], [$first, $second])->assertSessionHasNoErrors();
    $group(['Payment part 1', 'Payment part 2'], [$first, $payment])->assertSessionHasErrors('group'); // Receipt A is cleared
    $group(['Payment part 1', 'Payment part 2'], [$payment])->assertSessionHasNoErrors();

    // Cleared lines are no longer offered, and the statement reconciles.
    $this->get(rgUrl("reconciliation/{$statement->id}"))->assertInertia(fn (Assert $page) => $page
        ->has('ledger', 0)
        ->where('report.differenceMinor', 0)
        ->where('lines.0.group.ledger.1.amountMinor', 50_00));
    $this->post(rgUrl("reconciliation/{$statement->id}/reconcile"))->assertSessionHasNoErrors();
    $this->post(rgUrl("reconciliation/{$statement->id}/undo"))->assertSessionHasNoErrors();

    // Unmatching one line of a group takes the whole group apart.
    $this->post(rgUrl('reconciliation/lines/'.rgLine('Payment part 2')->id.'/unmatch'))->assertSessionHasNoErrors();
    expect(rgLine('Payment part 1')->bank_match_group_id)->toBeNull()
        ->and($this->asTenant('acme', fn () => BankMatchGroup::query()->count()))->toBe(1);
    $this->get(rgUrl("reconciliation/{$statement->id}"))->assertInertia(fn (Assert $page) => $page->has('ledger', 1)->where('ledger.0.id', $payment->id));
    $this->post(rgUrl("reconciliation/{$statement->id}/reconcile"))->assertSessionHasErrors('statement');
});

it('holds entries from statement lines for someone else\'s approval when the organization asks for it', function () {
    $this->actingAsMember('acme', ['finance.approvals.configure', 'finance.approvals.view'], user: $this->platformUser(['name' => 'Admin', 'email' => 'admin@acme.test']));
    $this->put(rgUrl('reconciliation/adjustment-approval'), ['bank_adjustment_approval' => '1'])->assertSessionHasNoErrors();

    $proposer = $this->platformUser(['name' => 'Proposer', 'email' => 'proposer@acme.test']);
    $this->actingAsMember('acme', [...RG_RECONCILER, 'finance.journals.approve'], user: $proposer);
    $statement = rgImport('-25', [['2026-10-20', 'Charges', '-20'], ['2026-10-21', 'Fee', '-5']]);
    $enter = fn (string $description) => $this->post(rgUrl('reconciliation/lines/'.rgLine($description)->id.'/enter'), ['account_id' => rgBank('6900')->id, 'memo' => 'Bank charges']);

    $enter('Charges')->assertSessionHas('success', 'Entry proposed: someone else approves it.');
    $enter('Fee')->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => Journal::query()->count()))->toBe(0)
        ->and(rgLine('Charges')->adjustment_account_id)->toBe(rgBank('6900')->id);
    $this->post(rgUrl("reconciliation/{$statement->id}/reconcile"))->assertSessionHasErrors('statement');
    $this->post(rgUrl('reconciliation/lines/'.rgLine('Charges')->id.'/approve'))->assertSessionHasErrors('line'); // own proposal

    // A reconciler without the journal approval right cannot decide.
    $this->actingAsMember('acme', RG_RECONCILER, user: $this->platformUser(['name' => 'Other', 'email' => 'other@acme.test']));
    $this->post(rgUrl('reconciliation/lines/'.rgLine('Charges')->id.'/approve'))->assertForbidden();

    $this->actingAsMember('acme', [...RG_RECONCILER, 'finance.journals.approve'], user: $this->platformUser(['name' => 'Approver', 'email' => 'approver@acme.test']));
    $this->post(rgUrl('reconciliation/lines/'.rgLine('Charges')->id.'/approve'))->assertSessionHasNoErrors();
    $this->post(rgUrl('reconciliation/lines/'.rgLine('Fee')->id.'/reject'), ['note' => 'Refunded by the bank'])->assertSessionHasNoErrors();

    expect(rgLine('Charges')->journal_line_id)->not->toBeNull()
        ->and(rgLine('Charges')->adjustment_account_id)->toBeNull()
        ->and(rgLine('Fee')->adjustment_account_id)->toBeNull()
        ->and(rgLine('Fee')->journal_line_id)->toBeNull()
        ->and($this->asTenant('acme', fn () => Journal::query()->count()))->toBe(1)
        ->and($this->asTenant('acme', fn () => AuditEvent::query()->whereIn('action', ['bank.adjustment_proposed', 'bank.adjustment_approved', 'bank.adjustment_rejected'])->pluck('action')->sort()->values()->all()))
        ->toBe(['bank.adjustment_approved', 'bank.adjustment_proposed', 'bank.adjustment_proposed', 'bank.adjustment_rejected']);
});
