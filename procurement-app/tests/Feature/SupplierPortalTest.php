<?php

use App\Http\Middleware\SupplierSession;
use App\Models\User;
use App\Procurement\Models\AuditEvent;
use App\Procurement\Models\PurchaseOrder;
use App\Procurement\Models\Quotation;
use App\Procurement\Models\QuotationRevision;
use App\Procurement\Models\SourcingEvent;
use App\Procurement\Models\Supplier;
use App\Procurement\Models\SupplierContact;
use App\Procurement\SealedBids;
use App\Procurement\SourcingReports;
use App\Procurement\SupplierPortal;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Miles\PlatformClient\SignIn\SignIn;

/*
 * ADR-0044 Phase 3–4: the supplier portal. People act for suppliers with
 * their Central account on their own guard; what they reach comes from
 * their supplier contacts, never from workspace membership. Offers made in
 * the portal on a sealed event are stored encrypted until the opening.
 */

beforeEach(function () {
    $this->team = team();
    ['requester' => $requester, 'approver' => $approver, 'officer' => $officer] = $this->team;
    as_($requester, 'procurement_requester');
    $this->requisition = requisition();
    as_($approver, 'procurement_department_approver');
    decide("requisitions/{$this->requisition->id}/decide");
    as_($officer, 'procurement_officer');
    $this->alpha = supplier('Alpha Traders');
    $this->beta = supplier('Beta Supplies');
    settings(['supplier_portal' => true]);
});

function portalPerson(string $email, string $name = 'Supplier Person'): User
{
    return User::query()->forceCreate(['id' => (string) str()->uuid(), 'name' => $name, 'email' => $email]);
}

/** Signed in on the supplier guard for this workspace (as SupplierPortalController::signedIn leaves it). */
function asSupplierPerson(User $user, bool $verified = true, string $slug = 'acme'): void
{
    Auth::guard('supplier')->setUser($user);
    test()->withSession([SupplierSession::TENANT => test()->platform()->organization($slug)['id'], SupplierSession::VERIFIED => $verified, SupplierSession::CURRENT => null]);
}

/** An active contact for the supplier, through the invitation flow. */
function joinAs(Supplier $supplier, string $email, string $role = 'admin'): User
{
    [, $token] = inTenant(fn () => SupplierPortal::invite($supplier, $email, null, $role, null));
    $person = portalPerson($email);
    asSupplierPerson($person);
    test()->get(p("supplier/join/{$token}"))->assertRedirect(p('supplier'));

    return $person;
}

function portalQuote(SourcingEvent $event, array $prices, string $currency = 'SSP')
{
    $items = inTenant(fn () => $event->items()->get());

    return test()->post(p("supplier/events/{$event->id}/quotation"), [
        'currency' => $currency,
        'lines' => $items->map(fn ($item) => ['sourcing_item_id' => $item->id, 'unit_price' => $prices[$item->line_no]])->all(),
    ]);
}

it('stays closed until the organization opens it', function () {
    settings(['supplier_portal' => false]);
    $this->get(p('supplier/login'))->assertNotFound();
    asSupplierPerson(portalPerson('a@alpha.test'));
    $this->get(p('supplier'))->assertNotFound();
});

it('signs a person in on the supplier guard from the Central handoff, never as a member', function () {
    $organization = $this->platform()->organization('acme')['id'];
    Auth::guard('web')->logout();
    $this->withSession([SignIn::HANDED_OFF_KEY => [
        'identity' => [(string) str()->uuid(), 'Ama Alpha', 'ama@alpha.test', true, ''],
        'organization' => $organization, 'at' => now()->getTimestamp(),
    ]])->get(p('supplier/signed-in'))->assertRedirect(p('supplier'));

    expect(Auth::guard('supplier')->user()?->email)->toBe('ama@alpha.test')
        ->and(Auth::guard('web')->check())->toBeFalse();
    // No company yet, and no way into the staff side.
    $this->get(p('supplier'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('supplier-portal/home')->where('company', null));
    $this->get(p('sourcing'))->assertRedirect();

    // A stale or foreign handoff signs nobody in.
    $this->withSession([SignIn::HANDED_OFF_KEY => ['identity' => ['x', 'X', 'x@x.test', true, ''], 'organization' => 'another', 'at' => now()->getTimestamp()]])
        ->get(p('supplier/signed-in'))->assertForbidden();
});

it('joins a supplier only with the invited, verified address', function () {
    [, $token] = inTenant(fn () => SupplierPortal::invite($this->alpha, 'sales@alpha.test', 'Sales', 'admin', $this->team['officer']));

    asSupplierPerson(portalPerson('someone@else.test'));
    $this->get(p("supplier/join/{$token}"))->assertRedirect(p('supplier'))->assertSessionHasErrors('token');

    $person = portalPerson('sales@alpha.test');
    asSupplierPerson($person, verified: false);
    $this->get(p("supplier/join/{$token}"))->assertSessionHasErrors('token');

    asSupplierPerson($person);
    $this->get(p("supplier/join/{$token}"))->assertSessionHasNoErrors();
    $contact = inTenant(fn () => SupplierContact::query()->where('email', 'sales@alpha.test')->sole());
    expect($contact->status)->toBe('active')->and($contact->user_id)->toBe($person->id)->and($contact->token_hash)->toBeNull();
    // The token is spent.
    $this->get(p("supplier/join/{$token}"))->assertSessionHasErrors('token');
});

it('stores a portal offer on a sealed event encrypted, until another authorized person opens the bids', function () {
    $event = issuedRfq($this->requisition, [$this->alpha, $this->beta], 'rfp');
    expect($event->sealed)->toBeTrue();

    joinAs($this->alpha, 'bids@alpha.test');
    portalQuote($event, [1 => '1000', 2 => '400'])->assertSessionHasNoErrors();

    $q = inTenant(fn () => Quotation::query()->with('lines')->where('supplier_id', $this->alpha->id)->sole());
    expect($q->submitted_via)->toBe('portal')
        ->and($q->total_minor)->toBe(0)->and($q->lines->sum('unit_price_minor'))->toBe(0)
        ->and($q->sealed_payload)->not->toBeNull()->and($q->sealed_payload)->not->toContain('440000')
        ->and(SealedBids::read($q->sealed_payload)['money']['total_minor'])->toBe(440000);

    // A second submission replaces the offer and keeps the first, still sealed.
    portalQuote($event, [1 => '950', 2 => '400'])->assertSessionHasNoErrors();
    $revision = inTenant(fn () => QuotationRevision::query()->sole());
    expect($revision->sealed)->toBeTrue()->and($revision->revision)->toBe(1)->and($revision->payload)->not->toContain('1000');

    // The deadline closes the portal: no self-granted late offers.
    $this->travel(8)->days();
    portalQuote($event, [1 => '900', 2 => '400'])->assertSessionHasErrors('quoted_on');

    as_($this->team['officer'], 'procurement_officer');
    $this->post(p("sourcing/{$event->id}/close"))->assertSessionHasNoErrors();
    $this->get(p("sourcing/{$event->id}"))->assertInertia(fn (Assert $page) => $page->where('quotations.0.total', null));

    as_($this->team['manager'], 'procurement_manager');
    $this->post(p("sourcing/{$event->id}/open-bids"))->assertSessionHasNoErrors();
    $q = inTenant(fn () => $q->fresh());
    expect($q->sealed_payload)->toBeNull()->and($q->total_minor)->toBe(420000)->and($q->revision)->toBe(2);
});

it('refuses to run without the sealing key rather than store sealed prices in the clear', function () {
    config(['procurement.sealing_key' => null]);
    $event = issuedRfq($this->requisition, [$this->alpha], 'rfp');
    joinAs($this->alpha, 'bids@alpha.test');
    expect(fn () => $this->withoutExceptionHandling() && portalQuote($event, [1 => '1000', 2 => '400']))->toThrow(RuntimeException::class);
    expect(inTenant(fn () => Quotation::query()->count()))->toBe(0);
});

it('shows a supplier only its own events and orders', function () {
    $event = issuedRfq($this->requisition, [$this->beta]);
    joinAs($this->alpha, 'bids@alpha.test');

    $this->get(p("supplier/events/{$event->id}"))->assertNotFound();
    portalQuote($event, [1 => '1000', 2 => '400'])->assertNotFound();

    // Beta's quotation exists; Alpha cannot reach Beta's order either.
    as_($this->team['officer'], 'procurement_officer');
    $order = inTenant(fn () => PurchaseOrder::query()->forceCreate([
        'number' => 'PO-TEST-1', 'supplier_id' => $this->beta->id, 'method' => 'direct', 'currency' => 'SSP', 'subtotal_minor' => 1, 'total_minor' => 1,
        'total_base_minor' => 1, 'status' => 'issued', 'prepared_by' => $this->team['officer']->id,
    ]));
    asSupplierPerson(User::query()->where('email', 'bids@alpha.test')->sole());
    $this->get(p("supplier/orders/{$order->id}"))->assertNotFound();
});

it('lets a supplier acknowledge its issued order', function () {
    $order = inTenant(fn () => PurchaseOrder::query()->forceCreate([
        'number' => 'PO-TEST-2', 'supplier_id' => $this->alpha->id, 'method' => 'direct', 'currency' => 'SSP', 'subtotal_minor' => 1, 'total_minor' => 1,
        'total_base_minor' => 1, 'status' => 'issued', 'prepared_by' => $this->team['officer']->id,
    ]));
    joinAs($this->alpha, 'ops@alpha.test', 'bidder');
    $this->get(p("supplier/orders/{$order->id}"))->assertOk();
    $this->post(p("supplier/orders/{$order->id}/acknowledge"), ['note' => 'Delivery in two weeks.'])->assertSessionHasNoErrors();
    $this->post(p("supplier/orders/{$order->id}/acknowledge"))->assertSessionHasErrors('note');
    expect(inTenant(fn () => $order->fresh()->getAttribute('acknowledgement_note')))->toBe('Delivery in two weeks.');
});

it('registers a company with its declarations, inactive until someone else qualifies it', function () {
    settings(['supplier_self_registration' => true, 'require_qualification' => true]);
    $person = portalPerson('owner@gamma.test');
    asSupplierPerson($person);

    $this->post(p('supplier/register'), ['name' => 'Gamma Imports', 'type' => 'company', 'declarations' => ['ethics' => true]])
        ->assertSessionHasErrors(['declarations.anti_fraud', 'declarations.no_exclusion', 'declarations.conflicts_disclosed']);
    $this->post(p('supplier/register'), ['name' => 'Gamma Imports', 'type' => 'company', 'declarations' => [
        'ethics' => true, 'anti_fraud' => true, 'no_exclusion' => true, 'conflicts_disclosed' => true, 'sustainability' => 'Solar-powered warehouse.',
    ]])->assertSessionHasNoErrors();

    $gamma = inTenant(fn () => Supplier::query()->where('name', 'Gamma Imports')->sole());
    expect($gamma->status)->toBe('inactive')->and($gamma->qualification)->toBe('pending')->and($gamma->registered_via)->toBe('portal')
        ->and($gamma->declarations['sustainability'])->toBe('Solar-powered warehouse.');

    // Not qualified: cannot be invited to compete.
    as_($this->team['officer'], 'procurement_officer');
    $this->post(p("suppliers/{$gamma->id}/status"), ['status' => 'active'])->assertSessionHasNoErrors();
    $this->post(p('sourcing'), ['requisition_id' => $this->requisition->id, 'method' => 'rfq', 'quotes_due_at' => now()->addWeek()->toDateTimeString()]);
    $event = inTenant(fn () => SourcingEvent::query()->latest()->firstOrFail());
    $this->post(p("sourcing/{$event->id}/invitations"), ['supplier_ids' => [$gamma->id]])->assertSessionHasErrors('supplier_ids');

    // The officer qualifies it; it may compete for the qualification period.
    $this->post(p("suppliers/{$gamma->id}/qualification"), ['decision' => 'qualified'])->assertSessionHasNoErrors();
    $gamma = inTenant(fn () => $gamma->fresh());
    expect($gamma->qualification)->toBe('qualified')->and($gamma->qualified_until->toDateString())->toBe(now()->addMonths(12)->toDateString());
    $this->post(p("sourcing/{$event->id}/invitations"), ['supplier_ids' => [$gamma->id]])->assertSessionHasNoErrors();
});

it('keeps a supplier contact from qualifying their own company', function () {
    $officer = $this->team['officer'];
    inTenant(fn () => SupplierContact::query()->create([
        'supplier_id' => $this->alpha->id, 'user_id' => $officer->id, 'email' => $officer->email, 'role' => 'admin', 'status' => 'active',
    ]));
    $this->post(p("suppliers/{$this->alpha->id}/qualification"), ['decision' => 'qualified'])->assertSessionHasErrors('decision');
});

it('expires qualifications on time and records it', function () {
    inTenant(fn () => $this->alpha->forceFill(['qualification' => 'qualified', 'qualified_until' => now()->subDay()->toDateString()])->save());
    expect(inTenant(fn () => SupplierPortal::expireQualifications()))->toBe(1)
        ->and(inTenant(fn () => $this->alpha->fresh()->qualification))->toBe('expired')
        ->and(inTenant(fn () => AuditEvent::query()->where('action', 'supplier.qualification_expired')->count()))->toBe(1);
});

it('lets a bidder submit but not manage the company', function () {
    $event = issuedRfq($this->requisition, [$this->alpha]);
    joinAs($this->alpha, 'bidder@alpha.test', 'bidder');
    portalQuote($event, [1 => '1000', 2 => '400'])->assertSessionHasNoErrors();
    $this->post(p('supplier/company/contacts'), ['email' => 'x@alpha.test', 'role' => 'admin'])->assertForbidden();
    $this->put(p('supplier/company'), ['phone' => '123'])->assertForbidden();
    expect(DB::table('quotations')->count())->toBe(1)
        ->and(inTenant(fn () => SourcingReports::participation(collect([$event->id]))))
        ->toBe([['supplier' => 'Alpha Traders', 'invited' => 1, 'offered' => 1, 'portal' => 1, 'awarded' => 0]]);
});
