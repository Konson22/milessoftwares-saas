<?php

use App\Finance\Currencies;
use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\DimensionValue;
use App\Models\Donor;
use App\Models\Grant;
use App\Models\GrantEligibilityRule;
use App\Models\GrantRecognition;
use App\Models\Journal;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Grants (App\Finance\Grants): money received is deferred and earned as
| eligible spending happens (on_spending), or income at once (on_receipt).
| Members act with the catalog roles.
*/

function grRole(string $role): array
{
    $catalog = json_decode((string) file_get_contents(base_path('platform/catalog.json')), true, flags: JSON_THROW_ON_ERROR);
    foreach ($catalog['roles'] as $entry) {
        if ($entry['key'] === $role) {
            return $entry['permissions'];
        }
    }

    throw new RuntimeException("No role {$role}.");
}

function grUrl(string $path): string
{
    return test()->workspaceUrl('acme', $path);
}

function grAccount(string $code): string
{
    return test()->asTenant('acme', fn () => Account::query()->where('code', $code)->sole()->id);
}

/** Balance as the account type reads it (credit for income and liabilities). */
function grBalance(string $code): int
{
    return test()->asTenant('acme', function () use ($code) {
        $account = Account::query()->where('code', $code)->first();

        return $account === null ? 0 : $account->type->balance((int) $account->lines()->sum('debit_minor'), (int) $account->lines()->sum('credit_minor'));
    });
}

function grGrant(string $code, string $recognition = Grant::ON_SPENDING, string $agreement = '1000'): Grant
{
    $donor = test()->asTenant('acme', fn () => Donor::query()->firstOrCreate(['name' => 'Health Fund']));
    test()->post(grUrl('grants'), ['donor_id' => $donor->id, 'code' => $code, 'title' => "Grant {$code}", 'agreement' => $agreement, 'recognition' => $recognition])->assertSessionHasNoErrors();

    return test()->asTenant('acme', fn () => Grant::query()->whereHas('dimension', fn ($query) => $query->where('code', $code))->sole());
}

/** Spending tagged with the grant: Dr other expenses, Cr accounts payable. */
function grSpend(Grant $grant, string $date, string $amount): void
{
    test()->post(grUrl('journals'), [
        'entry_date' => $date, 'memo' => 'Workshop',
        'lines' => [
            ['account_id' => grAccount('6900'), 'debit' => $amount, 'grant_id' => $grant->dimension_value_id],
            ['account_id' => grAccount('2000'), 'credit' => $amount],
        ],
    ])->assertSessionHasNoErrors();
}

function grReceive(Grant $grant, string $date, string $amount)
{
    return test()->post(grUrl("grants/{$grant->id}/receipts"), ['received_on' => $date, 'account_id' => grAccount('1010'), 'amount' => $amount]);
}

beforeEach(function () {
    $this->platform()->organization('acme');
    $this->setUpFinance('acme');
    $this->paymentLimit('acme');
    $this->travelTo('2026-10-25 09:00');
    $this->actingAsMember('acme', grRole('chief_accountant'), user: $this->platformUser(['name' => 'Chief']));
    $this->put(grUrl('dimensions-settings'), ['dimensions' => [DimensionValue::GRANT]])->assertSessionHasNoErrors();
    $this->post(grUrl('donors'), ['name' => 'Health Fund'])->assertSessionHasNoErrors();
});

it('needs grants switched on, a unique code and the right to manage grants', function () {
    $donor = $this->asTenant('acme', fn () => Donor::query()->sole());
    grGrant('HF-01');
    $this->post(grUrl('grants'), ['donor_id' => $donor->id, 'code' => 'HF-01', 'title' => 'Again', 'agreement' => '10', 'recognition' => Grant::ON_SPENDING])->assertSessionHasErrors('code');

    $this->put(grUrl('dimensions-settings'), ['dimensions' => []])->assertSessionHasNoErrors();
    $this->post(grUrl('grants'), ['donor_id' => $donor->id, 'code' => 'HF-02', 'title' => 'Off', 'agreement' => '10', 'recognition' => Grant::ON_SPENDING])->assertSessionHasErrors('code');

    $this->actingAsMember('acme', grRole('accountant'));
    $this->post(grUrl('grants'), ['donor_id' => $donor->id, 'code' => 'HF-03', 'title' => 'No right', 'agreement' => '10', 'recognition' => Grant::ON_SPENDING])->assertForbidden();
    $this->get(grUrl('grants'))->assertInertia(fn (Assert $page) => $page->component('grants/index')->has('grants', 1)->where('grants.0.code', 'HF-01'));
    expect($this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'grant.created')->count()))->toBe(1);
});

it('earns a grant as it is spent: accrued ahead of payments, deferred after, never beyond the agreement', function () {
    $grant = grGrant('HF-01');

    grSpend($grant, '2026-10-05', '300');
    $this->post(grUrl('grants/recognise'), ['as_of' => '2026-10-10'])->assertSessionHasNoErrors();
    expect(grBalance('4100'))->toBe(300_00)->and(grBalance('1270'))->toBe(300_00);

    // The payment clears what was earned ahead of it; the rest waits as deferred income.
    grReceive($grant, '2026-10-12', '500')->assertSessionHasNoErrors();
    expect(grBalance('1270'))->toBe(0)->and(grBalance('2400'))->toBe(200_00)->and(grBalance('1010'))->toBe(500_00);

    // Spending past the agreed 1,000 is not earned beyond it.
    grSpend($grant, '2026-10-15', '900');
    $this->post(grUrl('grants/recognise'), ['as_of' => '2026-10-20'])->assertSessionHasNoErrors();
    expect(grBalance('4100'))->toBe(1000_00)
        ->and(grBalance('2400'))->toBe(0)
        ->and(grBalance('1270'))->toBe(500_00);

    // Run again for the day: nothing more.
    $this->post(grUrl('grants/recognise'), ['as_of' => '2026-10-20'])->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => GrantRecognition::query()->count()))->toBe(2)
        ->and($this->asTenant('acme', fn () => Journal::query()->where('source_type', Journal::GRANT_RECOGNITION)->count()))->toBe(2);

    $this->get(grUrl("grants/{$grant->id}"))->assertInertia(fn (Assert $page) => $page
        ->component('grants/show')
        ->where('grant.receivedMinor', 500_00)
        ->where('grant.spentMinor', 1200_00)
        ->where('grant.recognisedMinor', 1000_00)
        ->where('grant.deferredMinor', 0)
        ->where('grant.accruedMinor', 500_00)
        ->where('grant.remainingMinor', -200_00)
        ->has('receipts', 1)
        ->has('recognitions', 2));

    // Every grant line is tagged with the grant.
    $untagged = $this->asTenant('acme', fn () => Journal::query()->whereIn('source_type', [Journal::GRANT_RECEIPT, Journal::GRANT_RECOGNITION])
        ->with('lines')->get()->flatMap->lines->whereNull('grant_id')->count());
    expect($untagged)->toBe(0);
});

it('reverses recognition when spending on the grant falls back', function () {
    $grant = grGrant('HF-01');
    grReceive($grant, '2026-10-01', '1000')->assertSessionHasNoErrors();
    grSpend($grant, '2026-10-05', '400');
    $this->post(grUrl('grants/recognise'), ['as_of' => '2026-10-10'])->assertSessionHasNoErrors();
    expect(grBalance('2400'))->toBe(600_00);

    // A cost moved off the grant (a credit on the expense, tagged).
    $this->post(grUrl('journals'), [
        'entry_date' => '2026-10-12', 'memo' => 'Charged to the wrong grant',
        'lines' => [
            ['account_id' => grAccount('2000'), 'debit' => '100'],
            ['account_id' => grAccount('6900'), 'credit' => '100', 'grant_id' => $grant->dimension_value_id],
        ],
    ])->assertSessionHasNoErrors();
    $this->post(grUrl('grants/recognise'), ['as_of' => '2026-10-15'])->assertSessionHasNoErrors();

    expect(grBalance('4100'))->toBe(300_00)->and(grBalance('2400'))->toBe(700_00)
        ->and($this->asTenant('acme', fn () => GrantRecognition::query()->orderByDesc('as_of')->first()->amount_minor))->toBe(-100_00);
});

it('takes an unconditional grant as income when received, keeping the unspent part restricted', function () {
    $grant = grGrant('UN-01', Grant::ON_RECEIPT);
    grReceive($grant, '2026-10-01', '400')->assertSessionHasNoErrors();
    grSpend($grant, '2026-10-05', '150');
    $this->post(grUrl('grants/recognise'), ['as_of' => '2026-10-10'])->assertSessionHasNoErrors();

    expect(grBalance('4100'))->toBe(400_00)->and(grBalance('2400'))->toBe(0)
        ->and($this->asTenant('acme', fn () => GrantRecognition::query()->count()))->toBe(0);
    $this->get(grUrl("grants/{$grant->id}"))->assertInertia(fn (Assert $page) => $page
        ->where('grant.recognisedMinor', 400_00)
        ->where('grant.restrictedMinor', 250_00));
});

it('receives only into a bank or cash account, and recognises up to today at most', function () {
    $grant = grGrant('HF-01');
    $this->post(grUrl("grants/{$grant->id}/receipts"), ['received_on' => '2026-10-01', 'account_id' => grAccount('6900'), 'amount' => '10'])->assertSessionHasErrors('account_id');
    $this->post(grUrl('grants/recognise'), ['as_of' => '2099-01-01'])->assertSessionHasErrors('as_of');
});

it('sets the donor\'s payment schedule against what was received', function () {
    $grant = grGrant('HF-01');
    $this->put(grUrl("grants/{$grant->id}/schedule"), ['instalments' => [
        ['due_on' => '2026-10-01', 'amount' => '600'], ['due_on' => '2026-11-30', 'amount' => '500'],
    ]])->assertSessionHasErrors('instalments'); // 1,100 is more than the agreed 1,000

    $this->put(grUrl("grants/{$grant->id}/schedule"), ['instalments' => [
        ['due_on' => '2026-11-30', 'amount' => '500'], ['due_on' => '2026-10-01', 'amount' => '500'],
    ]])->assertSessionHasNoErrors();
    grReceive($grant, '2026-10-03', '300')->assertSessionHasNoErrors();
    $this->get(grUrl("grants/{$grant->id}"))->assertInertia(fn (Assert $page) => $page
        ->where('instalments.0.dueOn', '2026-10-01')
        ->where('instalments.0.receivedMinor', 300_00)
        ->where('instalments.0.status', 'overdue')
        ->where('instalments.1.status', 'due'));

    grReceive($grant, '2026-10-20', '250')->assertSessionHasNoErrors();
    $this->get(grUrl("grants/{$grant->id}"))->assertInertia(fn (Assert $page) => $page
        ->where('instalments.0.status', 'received')
        ->where('instalments.1.receivedMinor', 50_00)
        ->where('instalments.1.status', 'part'));
    expect($this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'grant.schedule_changed')->count()))->toBe(1);
});

it('refunds unspent money and closes a settled grant', function () {
    $grant = grGrant('HF-01');
    grReceive($grant, '2026-10-01', '1000')->assertSessionHasNoErrors();
    grSpend($grant, '2026-10-05', '600');
    $this->post(grUrl("grants/{$grant->id}/close"), ['note' => 'Done'])->assertSessionHasErrors('grant'); // 1,000 still deferred
    $this->post(grUrl('grants/recognise'), ['as_of' => '2026-10-20'])->assertSessionHasNoErrors();

    $refund = fn (string $amount) => $this->post(grUrl("grants/{$grant->id}/refunds"), ['received_on' => '2026-10-22', 'account_id' => grAccount('1010'), 'amount' => $amount]);
    $refund('500')->assertSessionHasErrors('amount'); // only 400 unspent
    $refund('400')->assertSessionHasNoErrors();
    expect(grBalance('2400'))->toBe(0)->and(grBalance('1010'))->toBe(600_00)->and(grBalance('4100'))->toBe(600_00);

    $this->post(grUrl("grants/{$grant->id}/close"), ['note' => 'Final report accepted'])->assertSessionHasNoErrors();
    expect($grant->fresh()->closed_at)->not->toBeNull()
        ->and($this->asTenant('acme', fn () => DimensionValue::query()->findOrFail($grant->dimension_value_id)->active))->toBeFalse();
    grReceive($grant, '2026-10-23', '1')->assertSessionHasErrors('grant');
    $this->get(grUrl("grants/{$grant->id}"))->assertInertia(fn (Assert $page) => $page
        ->where('grant.receivedMinor', 600_00)
        ->where('receipts.1.amountMinor', -400_00));
});

it('receives grant money into an account in another currency at the day\'s rate', function () {
    $this->actingAsMember('acme', grRole('chief_accountant'), user: $this->platformUser(['name' => 'Chief FX']), features: [Currencies::FEATURE]);
    $this->post(grUrl('accounts'), ['code' => '1050', 'name' => 'Dollar account', 'type' => 'asset', 'bank_kind' => 'bank', 'currency' => 'USD'])->assertSessionHasNoErrors();
    $this->post(grUrl('currencies/rates'), ['currency' => 'USD', 'rate_on' => '2026-10-01', 'rate' => '1000'])->assertSessionHasNoErrors();
    $grant = grGrant('US-01', Grant::ON_SPENDING, '200000');

    $this->post(grUrl("grants/{$grant->id}/receipts"), ['received_on' => '2026-10-02', 'account_id' => grAccount('1050'), 'amount' => '100.50'])->assertSessionHasNoErrors();
    expect(grBalance('2400'))->toBe(100_500_00)
        ->and($this->asTenant('acme', fn () => (int) Account::query()->where('code', '1050')->sole()->lines()->sum('currency_minor')))->toBe(100_50);
    $this->get(grUrl("grants/{$grant->id}"))->assertInertia(fn (Assert $page) => $page
        ->where('receipts.0.currency', 'USD')
        ->where('receipts.0.currencyAmountMinor', 100_50)
        ->where('receipts.0.rate', '1000'));
});

it('keeps a grant in the donor\'s currency at the average rate received, and refunds it with the exchange difference', function () {
    $this->actingAsMember('acme', grRole('chief_accountant'), user: $this->platformUser(['name' => 'Chief FX']), features: [Currencies::FEATURE]);
    $this->post(grUrl('accounts'), ['code' => '1060', 'name' => 'Euro account', 'type' => 'asset', 'bank_kind' => 'bank', 'currency' => 'EUR'])->assertSessionHasNoErrors();
    $this->post(grUrl('currencies/rates'), ['currency' => 'USD', 'rate_on' => '2026-10-01', 'rate' => '1000'])->assertSessionHasNoErrors();
    $donor = $this->asTenant('acme', fn () => Donor::query()->sole());
    $this->post(grUrl('grants'), ['donor_id' => $donor->id, 'code' => 'US-01', 'title' => 'Dollar grant', 'currency' => 'USD', 'agreement' => '1000', 'recognition' => Grant::ON_SPENDING])->assertSessionHasNoErrors();
    $grant = $this->asTenant('acme', fn () => Grant::query()->sole());
    expect($grant->currency)->toBe('USD')->and($grant->agreement_minor)->toBe(1000_00);

    // Typed in dollars into the books' bank, at two rates: the grant's rate is their average, 1,250.
    $receive = fn (string $date, string $amount, string $rate) => $this->post(grUrl("grants/{$grant->id}/receipts"), ['received_on' => $date, 'account_id' => grAccount('1010'), 'amount' => $amount, 'rate' => $rate]);
    $receive('2026-10-02', '100', '1000')->assertSessionHasNoErrors();
    $receive('2026-10-03', '100', '1500')->assertSessionHasNoErrors();
    $this->post(grUrl("grants/{$grant->id}/receipts"), ['received_on' => '2026-10-03', 'account_id' => grAccount('1060'), 'amount' => '1', 'rate' => '1'])->assertSessionHasErrors('account_id');
    expect(grBalance('2400'))->toBe(250_000_00);

    grSpend($grant, '2026-10-05', '125000');
    $this->post(grUrl('grants/recognise'), ['as_of' => '2026-10-10'])->assertSessionHasNoErrors();
    $this->get(grUrl("grants/{$grant->id}"))->assertInertia(fn (Assert $page) => $page
        ->where('grant.rate', '1250')
        ->where('grant.agreementMinor', 1_250_000_00)
        ->where('grant.recognisedMinor', 125_000_00)
        ->where('grant.inGrant.receivedMinor', 200_00)
        ->where('grant.inGrant.spentMinor', 100_00)
        ->where('grant.inGrant.remainingMinor', 900_00)
        ->where('receipts.1.grantAmountMinor', 100_00));

    // The donor report, in both currencies at the grant's rate.
    $this->get(grUrl("grants/{$grant->id}/report?from=2026-10-01&to=2026-10-25"))->assertInertia(fn (Assert $page) => $page
        ->component('grants/report')
        ->where('rows.0.code', '6900')
        ->where('rows.0.periodMinor', 125_000_00)
        ->where('toDateInGrantMinor', 100_00)
        ->where('receivedInPeriodInGrantMinor', 200_00));
    $this->get(grUrl("grants/{$grant->id}/report?from=2026-10-01&to=2026-10-25&export=1"))->assertOk()->assertDownload();

    // 100 dollars unspent, carried at 125,000; paid back at 1,300: 5,000 exchange loss, not grant spending.
    $refund = fn (string $amount) => $this->post(grUrl("grants/{$grant->id}/refunds"), ['received_on' => '2026-10-20', 'account_id' => grAccount('1010'), 'amount' => $amount, 'rate' => '1300']);
    $refund('101')->assertSessionHasErrors('amount');
    $refund('100')->assertSessionHasNoErrors();
    expect(grBalance('2400'))->toBe(0)
        ->and(grBalance('1010'))->toBe(120_000_00)
        ->and(grBalance('6950'))->toBe(5_000_00);

    $this->post(grUrl('grants/recognise'), ['as_of' => '2026-10-20'])->assertSessionHasNoErrors();
    expect(grBalance('4100'))->toBe(125_000_00);
    $this->post(grUrl("grants/{$grant->id}/close"), ['note' => 'Settled'])->assertSessionHasNoErrors();
});

it('states grant funds over a period: deferred income and restricted funds released', function () {
    $deferred = grGrant('HF-01');
    grReceive($deferred, '2026-09-20', '200')->assertSessionHasNoErrors();
    grReceive($deferred, '2026-10-01', '800')->assertSessionHasNoErrors();
    grSpend($deferred, '2026-10-05', '600');
    $this->post(grUrl('grants/recognise'), ['as_of' => '2026-10-10'])->assertSessionHasNoErrors();

    $restricted = grGrant('UN-01', Grant::ON_RECEIPT);
    grReceive($restricted, '2026-10-01', '400')->assertSessionHasNoErrors();
    grSpend($restricted, '2026-10-05', '150');

    $this->get(grUrl('grants/funds?from=2026-10-01&to=2026-10-25'))->assertInertia(fn (Assert $page) => $page
        ->component('grants/funds')
        ->has('deferred', 1)
        ->where('deferred.0.openingMinor', 200_00)
        ->where('deferred.0.receivedMinor', 800_00)
        ->where('deferred.0.recognisedMinor', 600_00)
        ->where('deferred.0.closingMinor', 400_00)
        ->has('restricted', 1)
        ->where('restricted.0.contributionsMinor', 400_00)
        ->where('restricted.0.releasedMinor', 150_00)
        ->where('restricted.0.closingMinor', 250_00));
    $this->get(grUrl('grants/funds?from=2026-10-01&to=2026-10-25&export=restricted'))->assertOk()->assertDownload();
});

it('lists spending on a grant that has no document, and drops it once one is attached', function () {
    $grant = grGrant('HF-01');
    grSpend($grant, '2026-10-05', '300');
    grSpend($grant, '2026-10-06', '120');

    $report = fn () => $this->get(grUrl("grants/{$grant->id}/report?from=2026-10-01&to=2026-10-31"));
    $report()->assertInertia(fn (Assert $page) => $page
        ->has('unsupported', 2)
        ->where('unsupported.0.amountMinor', 300_00)
        ->where('unsupported.1.amountMinor', 120_00));

    $journal = $this->asTenant('acme', fn () => Journal::query()->orderBy('entry_date')->firstOrFail());
    $this->post(grUrl("journals/{$journal->id}/attachments"), ['file' => UploadedFile::fake()->create('receipt.pdf', 20, 'application/pdf')])->assertSessionHasNoErrors();

    $report()->assertInertia(fn (Assert $page) => $page->has('unsupported', 1)->where('unsupported.0.amountMinor', 120_00));
});

it('flags spending that breaks the donor eligibility rules, and audits the rules', function () {
    $grant = grGrant('HF-01');
    grSpend($grant, '2026-10-05', '300');
    grSpend($grant, '2026-10-06', '40');
    $report = fn () => $this->get(grUrl("grants/{$grant->id}/report?from=2026-10-01&to=2026-10-31"));

    $report()->assertInertia(fn (Assert $page) => $page->has('ineligible', 0)->has('rules', 0));

    $this->post(grUrl("grants/{$grant->id}/eligibility-rules"), ['kind' => 'max_line', 'amount' => '100', 'note' => 'Donor cap'])->assertSessionHasNoErrors();
    $this->post(grUrl("grants/{$grant->id}/eligibility-rules"), ['kind' => 'document_over', 'amount' => '200'])->assertSessionHasNoErrors();
    $this->post(grUrl("grants/{$grant->id}/eligibility-rules"), ['kind' => 'max_line'])->assertSessionHasErrors('amount');
    $this->post(grUrl("grants/{$grant->id}/eligibility-rules"), ['kind' => 'account'])->assertSessionHasErrors('account_id');

    $report()->assertInertia(fn (Assert $page) => $page
        ->has('ineligible', 1)
        ->where('ineligible.0.amountMinor', 300_00)
        ->has('ineligible.0.reasons', 2));

    $this->post(grUrl("grants/{$grant->id}/eligibility-rules"), ['kind' => 'account', 'account_id' => grAccount('6900')])->assertSessionHasNoErrors();
    $report()->assertInertia(fn (Assert $page) => $page->has('ineligible', 2));

    // Spending outside the grant's own period is always flagged.
    $this->asTenant('acme', fn () => $grant->forceFill(['ends_on' => '2026-10-05'])->save());
    $report()->assertInertia(fn (Assert $page) => $page->where('ineligible.1.reasons.0', 'Dated outside the grant period'));

    $rule = $this->asTenant('acme', fn () => GrantEligibilityRule::query()->where('kind', 'document_over')->sole());
    $this->delete(grUrl("grant-eligibility-rules/{$rule->id}"))->assertSessionHasNoErrors();
    expect(AuditEvent::query()->where('action', 'grant_eligibility.added')->count())->toBe(3)
        ->and(AuditEvent::query()->where('action', 'grant_eligibility.removed')->count())->toBe(1);
});

it('needs the right to manage grants to change eligibility rules', function () {
    $grant = grGrant('HF-01');
    $this->actingAsMember('acme', grRole('accountant'));

    $this->post(grUrl("grants/{$grant->id}/eligibility-rules"), ['kind' => 'max_line', 'amount' => '100'])->assertForbidden();
});

it('refuses hand-made spending that breaks the rules once the grant blocks it, and says why', function () {
    $grant = grGrant('HF-02');
    $this->post(grUrl("grants/{$grant->id}/eligibility-rules"), ['kind' => 'max_line', 'amount' => '100'])->assertSessionHasNoErrors();
    $this->post(grUrl("grants/{$grant->id}/eligibility-rules"), ['kind' => 'account', 'account_id' => grAccount('6900')])->assertSessionHasNoErrors();
    $post = fn (string $date, string $amount, string $account = '6900') => $this->post(grUrl('journals'), [
        'entry_date' => $date, 'memo' => 'Workshop',
        'lines' => [
            ['account_id' => grAccount($account), 'debit' => $amount, 'grant_id' => $grant->dimension_value_id],
            ['account_id' => grAccount('2000'), 'credit' => $amount],
        ],
    ]);

    // Flag only by default: it posts.
    $post('2026-10-05', '300')->assertSessionHasNoErrors();

    $this->put(grUrl("grants/{$grant->id}/eligibility-blocking"), ['block' => '1'])->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => $grant->fresh()->block_ineligible))->toBeTrue();
    $post('2026-10-06', '40')->assertSessionHasErrors('lines.0');
    $post('2026-10-06', '40', '6000')->assertSessionHasNoErrors();
    $post('2026-10-06', '400', '6000')->assertSessionHasErrors('lines.0');
    expect($this->asTenant('acme', fn () => Journal::query()->count()))->toBe(2);

    $this->put(grUrl("grants/{$grant->id}/eligibility-blocking"), ['block' => '0'])->assertSessionHasNoErrors();
    $post('2026-10-07', '400', '6000')->assertSessionHasNoErrors();
    expect(AuditEvent::query()->whereIn('action', ['grant_eligibility.blocking_on', 'grant_eligibility.blocking_off'])->count())->toBe(2);

    // Only those who manage grants may switch it.
    $this->actingAsMember('acme', ['finance.grants.view'], user: $this->platformUser(['name' => 'Viewer', 'email' => 'v@acme.test']));
    $this->put(grUrl("grants/{$grant->id}/eligibility-blocking"), ['block' => '1'])->assertForbidden();
});
