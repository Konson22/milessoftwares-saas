<?php

use App\Models\Account;
use App\Models\ApprovalStep;
use App\Models\AuditEvent;
use App\Models\Journal;
use App\Models\JournalDraft;
use App\Models\PaymentRequest;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Return for correction: a reviewer or approver sends a payment request or a
 * journal back to whoever prepared it. It is closed as it is (never edited);
 * they raise it again from it, once, and the new one names it.
 */
const RC_PREPARER = ['finance.accounts.view', 'finance.journals.view', 'finance.journals.post', 'finance.payments.prepare', 'finance.payments.view'];

const RC_APPROVER = ['finance.accounts.view', 'finance.journals.view', 'finance.journals.approve', 'finance.payments.view', 'finance.payments.approve'];

beforeEach(function () {
    $this->platform()->organization('acme');
    $this->setUpFinance('acme');
    $this->travelTo('2026-10-20 09:00');
    $this->paymentLimit('acme', 100_00);
    $this->preparer = $this->platformUser(['name' => 'Pat Preparer']);
    $this->approver = $this->platformUser(['name' => 'Ann Approver']);
    $this->actingAsMember('acme', ['finance.approvals.configure', 'finance.approvals.view'], user: $this->platformUser());
    $this->put($this->workspaceUrl('acme', 'journal-approvals/settings'), ['journal_approval' => '1', 'threshold' => null])->assertSessionHasNoErrors();
});

function rcAs(string $who): void
{
    test()->actingAsMember('acme', $who === 'approver' ? RC_APPROVER : RC_PREPARER, user: test()->{$who});
}

function rcUrl(string $path): string
{
    return test()->workspaceUrl('acme', $path);
}

function rcAccount(string $code): string
{
    return test()->asTenant('acme', fn () => Account::query()->where('code', $code)->sole()->id);
}

function rcExpense(array $extra = [])
{
    rcAs('preparer');

    return test()->post(rcUrl('payment-requests'), $extra + [
        'kind' => 'expense',
        'account_id' => rcAccount('1010'),
        'other_account_id' => rcAccount('6000'),
        'amount' => '500',
        'pay_on' => '2026-10-25',
        'description' => 'Office rent',
        'payee' => 'Landlord',
    ]);
}

function rcLatestRequest(): PaymentRequest
{
    return test()->asTenant('acme', fn () => PaymentRequest::query()->orderByDesc('number')->firstOrFail());
}

function rcJournal(array $extra = [])
{
    rcAs('preparer');

    return test()->post(rcUrl('journals'), $extra + [
        'entry_date' => '2026-10-05',
        'memo' => 'Accrued rent',
        'lines' => [
            ['account_id' => rcAccount('6000'), 'debit' => '200'],
            ['account_id' => rcAccount('2000'), 'credit' => '200'],
        ],
    ]);
}

function rcLatestDraft(): JournalDraft
{
    return test()->asTenant('acme', fn () => JournalDraft::query()->orderByDesc('number')->firstOrFail());
}

it('returns a payment request to its preparer, who raises it again from it once', function () {
    rcExpense()->assertSessionHasNoErrors();
    $first = rcLatestRequest();

    // The preparer cannot return their own; the approver can.
    $this->post(rcUrl("payment-requests/{$first->id}/return"), ['reason' => 'x'])->assertForbidden();
    rcAs('approver');
    $this->get(rcUrl('payment-requests'))->assertInertia(fn (Assert $page) => $page->where('open.0.canReturn', true));
    $this->post(rcUrl("payment-requests/{$first->id}/return"), ['reason' => 'Attach the lease'])->assertSessionHasNoErrors();

    $first = rcLatestRequest();
    $step = $this->asTenant('acme', fn () => ApprovalStep::query()->where('subject_id', $first->id)->sole());
    expect($first->status)->toBe(PaymentRequest::RETURNED)
        ->and($first->close_note)->toBe('Attach the lease')
        ->and($step->decision)->toBe(ApprovalStep::RETURNED)
        ->and($this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'payment_request.returned')->count()))->toBe(1);

    // Another preparer cannot raise it again in its preparer's place.
    $this->actingAsMember('acme', RC_PREPARER, user: $this->platformUser(['name' => 'Other Preparer']));
    $this->get(rcUrl('payment-requests/create?corrects='.$first->id))->assertSessionHasErrors('corrects');
    $this->post(rcUrl('payment-requests'), [
        'kind' => 'expense', 'account_id' => rcAccount('1010'), 'other_account_id' => rcAccount('6000'),
        'amount' => '500', 'pay_on' => '2026-10-25', 'description' => 'Office rent', 'corrects' => $first->id,
    ])->assertSessionHasErrors('corrects');

    rcAs('preparer');
    $this->get(rcUrl('payment-requests'))->assertInertia(fn (Assert $page) => $page->where('closed.0.canCorrect', true));
    $this->get(rcUrl('payment-requests/create?corrects='.$first->id))->assertInertia(fn (Assert $page) => $page
        ->component('payment-requests/create')
        ->where('kind', 'expense')
        ->where('corrects.number', $first->number)
        ->where('corrects.note', 'Attach the lease')
        ->where('corrects.amount', '500.00')
        ->where('corrects.otherAccountId', rcAccount('6000'))
        ->where('corrects.payee', 'Landlord'));

    rcExpense(['corrects' => $first->id, 'amount' => '450'])->assertSessionHasNoErrors();
    $second = rcLatestRequest();
    expect($second->id)->not->toBe($first->id)
        ->and($second->corrects_id)->toBe($first->id)
        ->and($second->status)->toBe(PaymentRequest::PENDING_APPROVAL)
        ->and($second->amount_minor)->toBe(45000);
    $this->get(rcUrl('payment-requests'))->assertInertia(fn (Assert $page) => $page
        ->where('open.0.corrects', $first->number)
        ->where('closed.0.canCorrect', false));

    // Once only.
    rcExpense(['corrects' => $first->id])->assertSessionHasErrors('corrects');
    expect($this->asTenant('acme', fn () => PaymentRequest::query()->where('corrects_id', $first->id)->count()))->toBe(1);
});

it('only corrects a returned request, and only returns what was raised on the form', function () {
    rcExpense()->assertSessionHasNoErrors();
    $request = rcLatestRequest();

    // Not returned: nothing to correct.
    rcExpense(['corrects' => $request->id])->assertSessionHasErrors('corrects');

    // A rejected request is not corrected either.
    rcAs('approver');
    $this->post(rcUrl("payment-requests/{$request->id}/reject"), ['reason' => 'No'])->assertSessionHasNoErrors();
    rcExpense(['corrects' => $request->id])->assertSessionHasErrors('corrects');

    // A journal held as a payment is rejected, not returned.
    rcAs('preparer');
    $this->post(rcUrl('journals'), [
        'entry_date' => '2026-10-05', 'memo' => 'Bank charges',
        'lines' => [
            ['account_id' => rcAccount('6000'), 'debit' => '300'],
            ['account_id' => rcAccount('1010'), 'credit' => '300'],
        ],
    ])->assertSessionHasNoErrors();
    rcAs('approver');
    $this->post(rcUrl('journal-approvals/'.rcLatestDraft()->id.'/approve'))->assertSessionHasNoErrors();
    $held = rcLatestRequest();
    expect($held->kind)->toBe(PaymentRequest::JOURNAL);
    $this->get(rcUrl('payment-requests'))->assertInertia(fn (Assert $page) => $page->where('open.0.canReturn', false));
    $this->post(rcUrl("payment-requests/{$held->id}/return"), ['reason' => 'x'])->assertSessionHasErrors('request');
});

it('returns a journal to whoever entered it, who enters it again from it once', function () {
    rcJournal()->assertSessionHasNoErrors();
    $first = rcLatestDraft();

    rcAs('approver');
    $this->post(rcUrl("journal-approvals/{$first->id}/return"), ['reason' => 'Use the accruals account'])->assertSessionHasNoErrors();
    expect($first->fresh()->status)->toBe(JournalDraft::RETURNED)
        ->and($this->asTenant('acme', fn () => Journal::query()->count()))->toBe(0)
        ->and($this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'journal_draft.returned')->count()))->toBe(1);
    // Waiting no more: neither approved nor returned again.
    $this->post(rcUrl("journal-approvals/{$first->id}/approve"))->assertSessionHasErrors('draft');

    rcAs('preparer');
    $this->post(rcUrl("journal-approvals/{$first->id}/return"), ['reason' => 'x'])->assertForbidden();
    $this->get(rcUrl('journal-approvals'))->assertInertia(fn (Assert $page) => $page
        ->where('decided.0.status', JournalDraft::RETURNED)
        ->where('decided.0.canCorrect', true));
    $this->get(rcUrl('journals/create?corrects='.$first->id))->assertInertia(fn (Assert $page) => $page
        ->where('corrects.number', $first->number)
        ->where('corrects.memo', 'Accrued rent')
        ->where('corrects.date', '2026-10-05')
        ->has('corrects.lines', 2)
        ->where('corrects.lines.0.accountId', rcAccount('6000'))
        ->where('corrects.lines.0.debit', '200.00'));

    rcJournal(['corrects' => $first->id, 'memo' => 'Accrued rent, corrected'])->assertSessionHasNoErrors();
    $second = rcLatestDraft();
    expect($second->corrects_id)->toBe($first->id)
        ->and($second->status)->toBe(JournalDraft::PENDING);
    $this->get(rcUrl('journal-approvals'))->assertInertia(fn (Assert $page) => $page
        ->where('pending.0.corrects', $first->number)
        ->where('decided.0.canCorrect', false));

    rcJournal(['corrects' => $first->id])->assertSessionHasErrors('corrects');

    // The correction is approved like any other.
    rcAs('approver');
    $this->post(rcUrl("journal-approvals/{$second->id}/approve"))->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => Journal::query()->sole()->memo))->toBe('Accrued rent, corrected');
});
