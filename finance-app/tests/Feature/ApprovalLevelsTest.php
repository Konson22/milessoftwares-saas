<?php

use App\Models\Account;
use App\Models\ApprovalStep;
use App\Models\AuditEvent;
use App\Models\Journal;
use App\Models\JournalDraft;
use App\Models\PaymentRequest;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Approval levels: from an amount up, more than one different person approves
 * (App\Finance\ApprovalLevels). Acts with the catalog's roles.
 */
function alPermissions(string $role): array
{
    $catalog = json_decode((string) file_get_contents(base_path('platform/catalog.json')), true, flags: JSON_THROW_ON_ERROR);

    foreach ($catalog['roles'] as $entry) {
        if ($entry['key'] === $role) {
            return $entry['permissions'];
        }
    }

    throw new RuntimeException("No role {$role} in the catalog.");
}

/** Acts as one of this test's people, each with a catalog role. */
function alAs(string $who): void
{
    $roles = ['officer' => 'finance_officer', 'managerA' => 'finance_manager', 'managerB' => 'finance_manager', 'admin' => 'system_administrator', 'accountant' => 'accountant', 'chief' => 'chief_accountant', 'chiefB' => 'chief_accountant', 'cashier' => 'cashier'];
    $people = test()->people;
    if (! isset($people[$who])) {
        $people[$who] = test()->platformUser(['name' => $who]);
    }
    test()->actingAsMember('acme', alPermissions($roles[$who]), user: $people[$who]);
}

function alUrl(string $path = ''): string
{
    return test()->workspaceUrl('acme', $path);
}

function alAccount(string $code): string
{
    return test()->asTenant('acme', fn () => Account::query()->where('code', $code)->sole()->id);
}

function alExpense(string $amount)
{
    alAs('officer');

    return test()->post(alUrl('payment-requests'), [
        'kind' => 'expense',
        'account_id' => alAccount('1010'),
        'other_account_id' => alAccount('6000'),
        'amount' => $amount,
        'pay_on' => '2026-10-05',
        'description' => 'Office rent',
    ]);
}

function alRequest(): PaymentRequest
{
    return test()->asTenant('acme', fn () => PaymentRequest::query()->orderByDesc('number')->firstOrFail());
}

function alLevels(string $subject, array $levels)
{
    alAs('admin');

    return test()->put(alUrl("approval-rules/levels/{$subject}"), ['levels' => $levels]);
}

beforeEach(function () {
    $this->people = new ArrayObject;
    $this->platform()->organization('acme');
    $this->setUpFinance('acme');
    $this->travelTo('2026-10-20 09:00');
    alAs('admin');
    $this->put(alUrl('payment-requests/settings'), ['threshold' => null, 'payment_review' => '0'])->assertSessionHasNoErrors();
});

it('needs two different approvers for a payment from the level up', function () {
    alLevels('payment', [['from' => '1000', 'approvers' => 2]])->assertSessionHasNoErrors();

    // Below the level: one approval, as before.
    alExpense('300')->assertSessionHasNoErrors();
    expect(alRequest()->approvals_required)->toBe(1);
    alAs('managerA');
    $this->post(alUrl('payment-requests/'.alRequest()->id.'/approve'))->assertSessionHasNoErrors();
    expect(alRequest()->status)->toBe(PaymentRequest::APPROVED);

    alExpense('1500')->assertSessionHasNoErrors();
    $request = alRequest();
    expect($request->approvals_required)->toBe(2);

    alAs('managerA');
    $this->post(alUrl("payment-requests/{$request->id}/approve"), ['comment' => 'Lease checked'])->assertSessionHasNoErrors();
    expect(alRequest()->status)->toBe(PaymentRequest::PENDING_APPROVAL)
        ->and(alRequest()->approved_by)->toBeNull();

    // The same person cannot give the second approval, and the page hides the button.
    $this->post(alUrl("payment-requests/{$request->id}/approve"))->assertSessionHasErrors('request');
    $this->get(alUrl('payment-requests'))->assertInertia(fn (Assert $page) => $page
        ->where('open.1.number', $request->number)
        ->where('open.1.canApprove', false)
        ->where('open.1.approvals.required', 2)
        ->where('open.1.approvals.given', 1)
        ->where('open.1.approvals.steps.0.by', 'managerA')
        ->where('open.1.approvals.steps.0.comment', 'Lease checked'));
    expect(alRequest()->status)->toBe(PaymentRequest::PENDING_APPROVAL);

    alAs('managerB');
    $this->post(alUrl("payment-requests/{$request->id}/approve"))->assertSessionHasNoErrors();
    expect(alRequest()->status)->toBe(PaymentRequest::APPROVED)
        ->and(alRequest()->approved_by)->toBe($this->people['managerB']->getAuthIdentifier());

    // Neither approver pays it out; the cashier does, and the journal names the last approver.
    alAs('cashier');
    $this->post(alUrl("payment-requests/{$request->id}/disburse"), ['paid_on' => '2026-10-20'])->assertSessionHasNoErrors();
    $journal = $this->asTenant('acme', fn () => Journal::query()->findOrFail(alRequest()->journal_id));
    expect($journal->approved_by)->toBe($this->people['managerB']->getAuthIdentifier());

    $events = $this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'payment_request.approval_given')->count());
    expect($events)->toBe(1);
});

it('keeps the approvers a document needed when it was raised', function () {
    alLevels('payment', [['from' => '1000', 'approvers' => 3]])->assertSessionHasNoErrors();
    alExpense('1500')->assertSessionHasNoErrors();
    $request = alRequest();

    // Lowering the level later does not move what is already waiting.
    alLevels('payment', [])->assertSessionHasNoErrors();
    expect(alRequest()->approvals_required)->toBe(3);

    alAs('managerA');
    $this->post(alUrl("payment-requests/{$request->id}/approve"))->assertSessionHasNoErrors();
    alAs('managerB');
    $this->post(alUrl("payment-requests/{$request->id}/approve"))->assertSessionHasNoErrors();
    expect(alRequest()->status)->toBe(PaymentRequest::PENDING_APPROVAL)
        ->and($this->asTenant('acme', fn () => ApprovalStep::query()->where('subject_id', $request->id)->count()))->toBe(2);
});

it('records a rejection as a decision', function () {
    alLevels('payment', [['from' => '0', 'approvers' => 2]])->assertSessionHasNoErrors();
    alExpense('500')->assertSessionHasNoErrors();
    $request = alRequest();

    alAs('managerA');
    $this->post(alUrl("payment-requests/{$request->id}/approve"))->assertSessionHasNoErrors();
    alAs('managerB');
    $this->post(alUrl("payment-requests/{$request->id}/reject"), ['reason' => 'Wrong supplier'])->assertSessionHasNoErrors();

    expect(alRequest()->status)->toBe(PaymentRequest::REJECTED);
    $steps = $this->asTenant('acme', fn () => ApprovalStep::query()->where('subject_id', $request->id)->orderBy('created_at')->get());
    expect($steps->pluck('decision')->all())->toBe([ApprovalStep::APPROVED, ApprovalStep::REJECTED])
        ->and($steps[1]->comment)->toBe('Wrong supplier');
});

it('needs two different approvers for a journal from the level up', function () {
    alAs('admin');
    $this->put(alUrl('journal-approvals/settings'), ['journal_approval' => '1', 'threshold' => null])->assertSessionHasNoErrors();
    alLevels('journal', [['from' => '0', 'approvers' => 2]])->assertSessionHasNoErrors();

    alAs('accountant');
    $this->post(alUrl('journals'), [
        'entry_date' => '2026-10-05',
        'memo' => 'Accrued rent',
        'lines' => [
            ['account_id' => alAccount('6000'), 'debit' => '200'],
            ['account_id' => alAccount('2000'), 'credit' => '200'],
        ],
    ])->assertSessionHasNoErrors();
    $draft = $this->asTenant('acme', fn () => JournalDraft::query()->sole());
    expect($draft->approvals_required)->toBe(2);

    alAs('chief');
    $this->post(alUrl("journal-approvals/{$draft->id}/approve"), ['comment' => 'Matches lease'])->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => Journal::query()->count()))->toBe(0)
        ->and($draft->fresh()->status)->toBe(JournalDraft::PENDING);
    $this->get(alUrl('journal-approvals'))->assertInertia(fn (Assert $page) => $page
        ->where('pending.0.approvedByMe', true)
        ->where('pending.0.approvals.given', 1)
        ->where('pending.0.approvals.steps.0.comment', 'Matches lease'));

    // Not twice by the same person.
    $this->post(alUrl("journal-approvals/{$draft->id}/approve"))->assertSessionHasErrors('draft');

    // Journal approval is the chief accountant's: a second one gives the second approval.
    alAs('chiefB');
    $this->post(alUrl("journal-approvals/{$draft->id}/approve"))->assertSessionHasNoErrors();

    $journal = $this->asTenant('acme', fn () => Journal::query()->sole());
    expect($draft->fresh()->status)->toBe(JournalDraft::APPROVED)
        ->and($draft->fresh()->journal_id)->toBe($journal->id);
});

it('validates and audits the levels, and only the rule setter changes them', function () {
    alLevels('payment', [['from' => '100', 'approvers' => 2], ['from' => '100', 'approvers' => 3]])->assertSessionHasErrors('levels');
    alLevels('payment', [['from' => '100', 'approvers' => 4]])->assertSessionHasErrors('levels.0.approvers');
    alLevels('payment', [['from' => 'abc', 'approvers' => 2]])->assertSessionHasErrors('levels.0.from');
    alLevels('other', [])->assertNotFound();

    alLevels('payment', [['from' => '5000', 'approvers' => 3], ['from' => '1000', 'approvers' => 2]])->assertSessionHasNoErrors();
    $event = $this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'approval_rules.levels_changed')->sole());
    expect($event->after['levels'])->toBe([
        ['min_amount_minor' => 100000, 'approvals_required' => 2],
        ['min_amount_minor' => 500000, 'approvals_required' => 3],
    ]);

    $response = $this->get(alUrl('approval-rules'));
    $response->assertInertia(fn (Assert $page) => $page
        ->where('levels.payment', [['from' => '1000.00', 'approvers' => 2], ['from' => '5000.00', 'approvers' => 3]])
        ->where('levels.journal', [])
        ->where('levels.max', 3)
        ->where('history.0.rules', 'Payment approvers'));

    alAs('managerA');
    $this->put(alUrl('approval-rules/levels/payment'), ['levels' => []])->assertForbidden();
});
