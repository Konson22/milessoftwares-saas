<?php

use App\Models\Account;
use App\Models\ApprovalDelegation;
use App\Models\ApprovalStep;
use App\Models\AuditEvent;
use App\Models\BillDraft;
use App\Models\JournalDraft;
use App\Models\PaymentRequest;
use App\Models\Supplier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Approval delegation (App\Finance\Delegations): an approver away hands
| payment approval to a colleague for set dates, up to an optional amount,
| with a reason. Audited, revocable, and the delegate stays bound by the
| separation-of-duties rules.
*/

beforeEach(function () {
    $this->platform()->organization('acme');
    $this->setUpFinance('acme');
    $this->paymentLimit('acme', 100_00); // above 100.00 needs approval
    $this->manager = $this->platformUser(['name' => 'Mary Manager', 'email' => 'manager@acme.test']);
    $this->officer = $this->platformUser(['name' => 'Otto Officer', 'email' => 'officer@acme.test']);
    $this->deputy = $this->platformUser(['name' => 'Dina Deputy', 'email' => 'deputy@acme.test']);
    // The deputy has signed in and sees payment requests.
    $this->platform()->grant('acme', $this->deputy->id, [['permissions' => ['finance.payments.view'], 'scope' => ['scope_type' => 'organization']]]);
});

function dlRequest(string $amount, $as = null): PaymentRequest
{
    Cache::flush(); // members here change roles between requests
    test()->actingAsMember('acme', ['finance.payments.prepare', 'finance.payments.view'], user: $as ?? test()->officer);
    test()->post(test()->workspaceUrl('acme', 'payment-requests'), [
        'kind' => 'expense', 'account_id' => test()->asTenant('acme', fn () => Account::system(Account::BANK)->id),
        'other_account_id' => test()->asTenant('acme', fn () => Account::query()->where('code', '6900')->sole()->id),
        'amount' => $amount, 'pay_on' => '2026-10-15', 'description' => 'Workshop',
    ])->assertRedirect()->assertSessionHasNoErrors();

    return test()->asTenant('acme', fn () => PaymentRequest::query()->orderByDesc('number')->first());
}

function dlAsManager(): void
{
    test()->actingAsMember('acme', ['finance.payments.view', 'finance.payments.approve'], user: test()->manager);
}

function dlDelegate(array $extra = [])
{
    dlAsManager();

    return test()->post(test()->workspaceUrl('acme', 'delegations'), $extra + [
        'delegate' => 'Deputy@acme.test', 'starts_on' => CarbonImmutable::today()->toDateString(),
        'ends_on' => CarbonImmutable::today()->addDays(6)->toDateString(), 'reason' => 'Annual leave',
    ]);
}

function dlAsDeputy(): void
{
    test()->actingAsMember('acme', ['finance.payments.view'], user: test()->deputy);
}

it('lets the delegate approve in the approver\'s place, and says so on the request and in the trail', function () {
    $request = dlRequest('500');

    dlAsDeputy();
    $this->post($this->workspaceUrl('acme', "payment-requests/{$request->id}/approve"))->assertForbidden();

    dlDelegate()->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'delegation.created')->sole()->after['to']))->toBe('Dina Deputy');

    dlAsDeputy();
    $this->get($this->workspaceUrl('acme', 'payment-requests'))->assertInertia(fn (Assert $page) => $page
        ->where('open.0.canApprove', true)
        ->where('open.0.approvingFor', 'Mary Manager')
        ->where('delegations.0.toMe', true)
        ->where('delegations.0.canRevoke', false)
        ->where('canDelegate', false));
    $this->post($this->workspaceUrl('acme', "payment-requests/{$request->id}/approve"))->assertSessionHasNoErrors();

    $approved = $this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'payment_request.approved')->sole());
    expect($this->asTenant('acme', fn () => $request->refresh()->status))->toBe(PaymentRequest::APPROVED)
        ->and($request->approved_by)->toBe($this->deputy->id)
        ->and($request->details['approved_for'])->toBe('Mary Manager')
        ->and($approved->after['on_behalf_of'])->toBe('Mary Manager')
        ->and($approved->actor_id)->toBe($this->deputy->id);
});

it('stops at its amount, its dates, revocation, and the approver losing approval', function () {
    $small = dlRequest('300');
    $large = dlRequest('900');
    dlDelegate(['max' => '500'])->assertSessionHasNoErrors();

    dlAsDeputy();
    $this->post($this->workspaceUrl('acme', "payment-requests/{$large->id}/approve"))->assertForbidden();
    $this->post($this->workspaceUrl('acme', "payment-requests/{$large->id}/reject"), ['reason' => 'No'])->assertForbidden();

    // The manager no longer approves: the delegation carries nothing.
    $this->platform()->grant('acme', $this->manager->id, [['permissions' => ['finance.payments.view'], 'scope' => ['scope_type' => 'organization']]]);
    Cache::flush(); // what the platform's access-changed webhook does
    dlAsDeputy();
    $this->post($this->workspaceUrl('acme', "payment-requests/{$small->id}/approve"))->assertForbidden();

    // Approver again, then revoked.
    dlAsManager();
    Cache::flush();
    $delegation = $this->asTenant('acme', fn () => ApprovalDelegation::query()->sole());
    $this->post($this->workspaceUrl('acme', "delegations/{$delegation->id}/revoke"))->assertSessionHasNoErrors();
    dlAsDeputy();
    $this->post($this->workspaceUrl('acme', "payment-requests/{$small->id}/approve"))->assertForbidden();
    expect($this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'delegation.revoked')->count()))->toBe(1);

    // Starting tomorrow: not yet.
    dlDelegate(['starts_on' => CarbonImmutable::tomorrow()->toDateString()])->assertSessionHasNoErrors();
    dlAsDeputy();
    $this->post($this->workspaceUrl('acme', "payment-requests/{$small->id}/approve"))->assertForbidden();

    $this->travelTo(CarbonImmutable::tomorrow()->setTime(9, 0));
    dlAsDeputy();
    $this->post($this->workspaceUrl('acme', "payment-requests/{$small->id}/approve"))->assertSessionHasNoErrors();
});

it('keeps separation of duties: the delegate never approves what they prepared, nor for the preparer', function () {
    // Prepared by the deputy.
    $this->platform()->grant('acme', $this->deputy->id, [['permissions' => ['finance.payments.view', 'finance.payments.prepare'], 'scope' => ['scope_type' => 'organization']]]);
    $own = dlRequest('500', $this->deputy);
    dlDelegate()->assertSessionHasNoErrors();
    $this->actingAsMember('acme', ['finance.payments.view', 'finance.payments.prepare'], user: $this->deputy);
    $this->post($this->workspaceUrl('acme', "payment-requests/{$own->id}/approve"))->assertSessionHasErrors();

    // Prepared by the manager who delegated: the delegation does not cover it.
    $this->actingAsMember('acme', ['finance.payments.view', 'finance.payments.approve', 'finance.payments.prepare'], user: $this->manager);
    $managers = dlRequest('500', $this->manager);
    dlAsDeputy();
    $this->post($this->workspaceUrl('acme', "payment-requests/{$managers->id}/approve"))->assertForbidden();
});

it('refuses delegations that are not an approver\'s to give or are badly formed', function () {
    // Not an approver.
    $this->actingAsMember('acme', ['finance.payments.view'], user: $this->officer);
    $this->post($this->workspaceUrl('acme', 'delegations'), ['delegate' => 'deputy@acme.test', 'starts_on' => CarbonImmutable::today()->toDateString(), 'ends_on' => CarbonImmutable::today()->toDateString(), 'reason' => 'x'])->assertForbidden();

    dlDelegate(['delegate' => 'nobody@acme.test'])->assertSessionHasErrors('delegate');
    dlDelegate(['delegate' => 'manager@acme.test'])->assertSessionHasErrors('delegate');
    dlDelegate(['starts_on' => CarbonImmutable::yesterday()->toDateString()])->assertSessionHasErrors('starts_on');
    dlDelegate(['ends_on' => CarbonImmutable::today()->addDays(120)->toDateString()])->assertSessionHasErrors('ends_on');
    dlDelegate(['max' => '0'])->assertSessionHasErrors('max');
    dlDelegate(['reason' => ''])->assertSessionHasErrors('reason');

    // Someone else's delegation is not theirs to revoke.
    dlDelegate()->assertSessionHasNoErrors();
    $delegation = $this->asTenant('acme', fn () => ApprovalDelegation::query()->sole());
    $this->actingAsMember('acme', ['finance.payments.approve'], user: $this->platformUser(['email' => 'other-approver@acme.test']));
    $this->post($this->workspaceUrl('acme', "delegations/{$delegation->id}/revoke"))->assertSessionHasErrors('delegation');

    expect($this->asTenant('acme', fn () => ApprovalDelegation::query()->count()))->toBe(1);
});

/** A manual journal waiting for approval, entered by the officer as an accountant. */
function dlJournalDraft(int $approvers = 1): JournalDraft
{
    Cache::flush();
    test()->actingAsMember('acme', ['finance.approvals.configure', 'finance.approvals.view'], user: test()->platformUser());
    test()->put(test()->workspaceUrl('acme', 'journal-approvals/settings'), ['journal_approval' => '1', 'threshold' => null])->assertSessionHasNoErrors();
    if ($approvers > 1) {
        test()->put(test()->workspaceUrl('acme', 'approval-rules/levels/journal'), ['levels' => [['from' => '0', 'approvers' => $approvers]]])->assertSessionHasNoErrors();
    }
    test()->actingAsMember('acme', ['finance.accounts.view', 'finance.journals.view', 'finance.journals.post'], user: test()->officer);
    test()->post(test()->workspaceUrl('acme', 'journals'), [
        'entry_date' => '2026-10-05', 'memo' => 'Accrued rent',
        'lines' => [
            ['account_id' => test()->asTenant('acme', fn () => Account::query()->where('code', '6000')->sole()->id), 'debit' => '200'],
            ['account_id' => test()->asTenant('acme', fn () => Account::query()->where('code', '2000')->sole()->id), 'credit' => '200'],
        ],
    ])->assertSessionHasNoErrors();

    return test()->asTenant('acme', fn () => JournalDraft::query()->orderByDesc('number')->firstOrFail());
}

function dlAsChief(): void
{
    Cache::flush(); // the manager is also the chief accountant here
    test()->actingAsMember('acme', ['finance.journals.view', 'finance.journals.approve'], user: test()->manager);
}

function dlAsJournalDeputy(): void
{
    test()->actingAsMember('acme', ['finance.journals.view'], user: test()->deputy);
}

it('delegates journal approval apart from payment approval', function () {
    $draft = dlJournalDraft();
    $this->platform()->grant('acme', $this->deputy->id, [['permissions' => ['finance.journals.view', 'finance.payments.view'], 'scope' => ['scope_type' => 'organization']]]);

    // A payment delegation does not cover journals.
    dlDelegate()->assertSessionHasNoErrors();
    dlAsJournalDeputy();
    $this->post($this->workspaceUrl('acme', "journal-approvals/{$draft->id}/approve"))->assertForbidden();

    // Only a journal approver hands over journal approval.
    dlAsManager();
    $this->post($this->workspaceUrl('acme', 'delegations'), [
        'scope' => 'journal', 'delegate' => 'deputy@acme.test', 'starts_on' => CarbonImmutable::today()->toDateString(),
        'ends_on' => CarbonImmutable::today()->addDays(3)->toDateString(), 'reason' => 'Leave',
    ])->assertSessionHasErrors('delegate');

    dlAsChief();
    $this->post($this->workspaceUrl('acme', 'delegations'), [
        'scope' => 'journal', 'delegate' => 'deputy@acme.test', 'starts_on' => CarbonImmutable::today()->toDateString(),
        'ends_on' => CarbonImmutable::today()->addDays(3)->toDateString(), 'reason' => 'Leave',
    ])->assertSessionHasNoErrors();
    $this->get($this->workspaceUrl('acme', 'journal-approvals'))->assertInertia(fn (Assert $page) => $page
        ->has('delegations', 1)
        ->where('delegations.0.to', 'Dina Deputy')
        ->where('canDelegate', true));

    dlAsJournalDeputy();
    $this->get($this->workspaceUrl('acme', 'journal-approvals'))->assertInertia(fn (Assert $page) => $page
        ->where('pending.0.approvingFor', 'Mary Manager')
        ->where('delegations.0.toMe', true));
    // Approving is delegated; rejecting is not.
    $this->post($this->workspaceUrl('acme', "journal-approvals/{$draft->id}/reject"), ['reason' => 'No'])->assertForbidden();
    $this->post($this->workspaceUrl('acme', "journal-approvals/{$draft->id}/approve"))->assertSessionHasNoErrors();

    $approved = $this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'journal_draft.approved')->sole());
    $step = $this->asTenant('acme', fn () => ApprovalStep::query()->where('subject_id', $draft->id)->sole());
    expect($this->asTenant('acme', fn () => $draft->refresh()->status))->toBe(JournalDraft::APPROVED)
        ->and($approved->after['on_behalf_of'])->toBe('Mary Manager')
        ->and($approved->actor_id)->toBe($this->deputy->id)
        ->and($step->decided_by)->toBe($this->deputy->id)
        ->and($step->on_behalf_of)->toBe($this->manager->id);
});

it('counts the approver a delegate stood in for, so neither approves again', function () {
    $draft = dlJournalDraft(approvers: 2);
    $this->platform()->grant('acme', $this->deputy->id, [['permissions' => ['finance.journals.view'], 'scope' => ['scope_type' => 'organization']]]);
    dlAsChief();
    $this->post($this->workspaceUrl('acme', 'delegations'), [
        'scope' => 'journal', 'delegate' => 'deputy@acme.test', 'starts_on' => CarbonImmutable::today()->toDateString(),
        'ends_on' => CarbonImmutable::today()->addDays(3)->toDateString(), 'reason' => 'Leave',
    ])->assertSessionHasNoErrors();

    dlAsJournalDeputy();
    $this->post($this->workspaceUrl('acme', "journal-approvals/{$draft->id}/approve"))->assertSessionHasNoErrors();
    $this->get($this->workspaceUrl('acme', 'journal-approvals'))->assertInertia(fn (Assert $page) => $page
        ->where('pending.0.approvals.steps.0.onBehalfOf', 'Mary Manager'));

    // The manager it was given for has, in effect, approved.
    dlAsChief();
    $this->post($this->workspaceUrl('acme', "journal-approvals/{$draft->id}/approve"))->assertSessionHasErrors('draft');
    expect($this->asTenant('acme', fn () => $draft->refresh()->status))->toBe(JournalDraft::PENDING);

    test()->actingAsMember('acme', ['finance.journals.view', 'finance.journals.approve'], user: $this->platformUser(['name' => 'Second Chief']));
    $this->post($this->workspaceUrl('acme', "journal-approvals/{$draft->id}/approve"))->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => $draft->refresh()->status))->toBe(JournalDraft::APPROVED);
});

it('does not let a delegate approve a payment the approver already approved', function () {
    $this->actingAsMember('acme', ['finance.approvals.configure', 'finance.approvals.view'], user: $this->platformUser());
    $this->put($this->workspaceUrl('acme', 'approval-rules/levels/payment'), ['levels' => [['from' => '0', 'approvers' => 2]]])->assertSessionHasNoErrors();
    $request = dlRequest('500');
    dlDelegate()->assertSessionHasNoErrors();

    dlAsManager();
    $this->post($this->workspaceUrl('acme', "payment-requests/{$request->id}/approve"))->assertSessionHasNoErrors();

    dlAsDeputy();
    $this->get($this->workspaceUrl('acme', 'payment-requests'))->assertInertia(fn (Assert $page) => $page->where('open.0.canApprove', false));
    $this->post($this->workspaceUrl('acme', "payment-requests/{$request->id}/approve"))->assertForbidden();
    expect($this->asTenant('acme', fn () => $request->refresh()->status))->toBe(PaymentRequest::PENDING_APPROVAL);
});

it('only delegates journal approval to someone who sees journals', function () {
    dlAsChief();
    $this->post($this->workspaceUrl('acme', 'delegations'), [
        'scope' => 'journal', 'delegate' => 'deputy@acme.test', 'starts_on' => CarbonImmutable::today()->toDateString(),
        'ends_on' => CarbonImmutable::today()->addDays(3)->toDateString(), 'reason' => 'Leave',
    ])->assertSessionHasErrors('delegate');
    $this->post($this->workspaceUrl('acme', 'delegations'), [
        'scope' => 'other', 'delegate' => 'deputy@acme.test', 'starts_on' => CarbonImmutable::today()->toDateString(),
        'ends_on' => CarbonImmutable::today()->addDays(3)->toDateString(), 'reason' => 'Leave',
    ])->assertSessionHasErrors('scope');
});

/** A supplier bill waiting for approval, entered by the officer. */
function dlBillDraft(): BillDraft
{
    Cache::flush();
    test()->actingAsMember('acme', ['finance.approvals.configure', 'finance.approvals.view'], user: test()->platformUser());
    test()->put(test()->workspaceUrl('acme', 'bill-approvals/settings'), ['bill_approval' => '1', 'threshold' => null])->assertSessionHasNoErrors();
    test()->actingAsMember('acme', ['finance.payables.view', 'finance.bills.manage', 'finance.accounts.view'], user: test()->officer);
    $supplier = test()->asTenant('acme', fn () => Supplier::query()->create(['name' => 'Stationers']));
    test()->post(test()->workspaceUrl('acme', 'bills'), ['supplier_id' => $supplier->id, 'bill_date' => '2026-10-05', 'lines' => [
        ['account_id' => test()->asTenant('acme', fn () => Account::query()->where('code', '6900')->sole()->id), 'description' => 'Paper', 'amount' => '200'],
    ]])->assertSessionHasNoErrors();

    return test()->asTenant('acme', fn () => BillDraft::query()->orderByDesc('number')->firstOrFail());
}

it('delegates bill approval apart from payments and journals, under the same rules', function () {
    $draft = dlBillDraft();
    $this->platform()->grant('acme', $this->deputy->id, [['permissions' => ['finance.payables.view', 'finance.payments.view'], 'scope' => ['scope_type' => 'organization']]]);
    $delegate = fn () => $this->post($this->workspaceUrl('acme', 'delegations'), [
        'scope' => 'bill', 'delegate' => 'deputy@acme.test', 'starts_on' => CarbonImmutable::today()->toDateString(),
        'ends_on' => CarbonImmutable::today()->addDays(3)->toDateString(), 'reason' => 'Leave',
    ]);

    // A payment delegation does not cover bills.
    dlDelegate()->assertSessionHasNoErrors();
    $this->actingAsMember('acme', ['finance.payables.view'], user: $this->deputy);
    $this->post($this->workspaceUrl('acme', "bill-approvals/{$draft->id}/approve"))->assertForbidden();

    // Only a bill approver hands bill approval over.
    dlAsManager();
    $delegate()->assertSessionHasErrors('delegate');
    Cache::flush();
    $this->actingAsMember('acme', ['finance.payables.view', 'finance.bills.approve'], user: $this->manager);
    $delegate()->assertSessionHasNoErrors();

    $this->actingAsMember('acme', ['finance.payables.view'], user: $this->deputy);
    $this->get($this->workspaceUrl('acme', 'bill-approvals'))->assertInertia(fn (Assert $page) => $page
        ->where('pending.0.approvingFor', 'Mary Manager')->where('delegations.0.toMe', true));
    // Approving is delegated; rejecting is not.
    $this->post($this->workspaceUrl('acme', "bill-approvals/{$draft->id}/reject"), ['reason' => 'No'])->assertForbidden();
    $this->post($this->workspaceUrl('acme', "bill-approvals/{$draft->id}/approve"))->assertSessionHasNoErrors();

    $approved = $this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'bill_draft.approved')->sole());
    $step = $this->asTenant('acme', fn () => ApprovalStep::query()->where('subject_id', $draft->id)->sole());
    expect($this->asTenant('acme', fn () => $draft->refresh()->status))->toBe(BillDraft::APPROVED)
        ->and($approved->after['on_behalf_of'])->toBe('Mary Manager')
        ->and($step->decided_by)->toBe($this->deputy->id)
        ->and($step->on_behalf_of)->toBe($this->manager->id);
});

it('does not let a delegate approve a bill the delegator entered', function () {
    $draft = dlBillDraft();
    $this->platform()->grant('acme', $this->deputy->id, [['permissions' => ['finance.payables.view'], 'scope' => ['scope_type' => 'organization']]]);
    $this->platform()->grant('acme', $this->officer->id, [['permissions' => ['finance.payables.view', 'finance.bills.approve'], 'scope' => ['scope_type' => 'organization']]]);
    // The officer entered it, then delegates approval to the deputy: the deputy cannot use it on the officer's own bill.
    Cache::flush();
    $this->actingAsMember('acme', ['finance.payables.view', 'finance.bills.approve'], user: $this->officer);
    $this->post($this->workspaceUrl('acme', 'delegations'), [
        'scope' => 'bill', 'delegate' => 'deputy@acme.test', 'starts_on' => CarbonImmutable::today()->toDateString(),
        'ends_on' => CarbonImmutable::today()->addDays(3)->toDateString(), 'reason' => 'Leave',
    ])->assertSessionHasNoErrors();

    $this->actingAsMember('acme', ['finance.payables.view'], user: $this->deputy);
    $this->post($this->workspaceUrl('acme', "bill-approvals/{$draft->id}/approve"))->assertForbidden();
    expect($this->asTenant('acme', fn () => $draft->refresh()->status))->toBe(BillDraft::PENDING);
});
