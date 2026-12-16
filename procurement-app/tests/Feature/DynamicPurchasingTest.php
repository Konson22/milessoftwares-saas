<?php

use App\Http\Middleware\SupplierSession;
use App\Models\User;
use App\Procurement\Auctions;
use App\Procurement\Clarifications;
use App\Procurement\Frameworks;
use App\Procurement\Models\AuctionBid;
use App\Procurement\Models\Clarification;
use App\Procurement\Models\Document;
use App\Procurement\Models\FrameworkAgreement;
use App\Procurement\Models\ProcurementCategory;
use App\Procurement\Models\PurchaseOrder;
use App\Procurement\Models\Quotation;
use App\Procurement\Models\QuotationRevision;
use App\Procurement\Models\SourcingEvent;
use App\Procurement\Models\SupplierContact;
use App\Procurement\Models\SupplierDocument;
use App\Procurement\Models\SupplierDocumentType;
use App\Procurement\Models\SupplierPool;
use App\Procurement\Models\SupplierPoolMember;
use App\Procurement\Sourcing;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * ADR-0044 Phases 4–7: clarifications and addenda, revised offers,
 * dynamic supplier pools, framework agreements with call-offs, demand
 * aggregation and reverse auctions, each with its guardrails.
 */

beforeEach(function () {
    $this->team = team();
    ['requester' => $requester, 'approver' => $approver, 'officer' => $officer] = $this->team;
    as_($requester, 'procurement_requester');
    $this->requisition = requisition();
    $this->second = requisition(['title' => 'Laptops for the programme team']);
    as_($approver, 'procurement_department_approver');
    decide("requisitions/{$this->requisition->id}/decide");
    decide("requisitions/{$this->second->id}/decide");
    as_($officer, 'procurement_officer');
    $this->alpha = supplier('Alpha Traders');
    $this->beta = supplier('Beta Supplies');
    $this->gamma = supplier('Gamma Imports');
});

/** Closes the event and has the evaluator pass both offers' criteria; back as the officer. */
function evaluateAll(SourcingEvent $event): void
{
    test()->travel(8)->days();
    test()->post(p("sourcing/{$event->id}/close"))->assertSessionHasNoErrors();
    test()->post(p("sourcing/{$event->id}/evaluation"))->assertSessionHasNoErrors();
    as_(test()->team['evaluator'], 'procurement_evaluator');
    $criteria = inTenant(fn () => $event->criteria()->get());
    foreach (inTenant(fn () => Quotation::query()->where('sourcing_event_id', $event->id)->get()) as $q) {
        test()->post(p("sourcing/{$event->id}/quotations/{$q->id}/evaluate"), ['results' => $criteria->mapWithKeys(fn ($c) => [$c->id => $c->kind === 'pass_fail' ? ['passed' => true] : ['score' => 8]])->all()])
            ->assertSessionHasNoErrors();
    }
    as_(test()->team['officer'], 'procurement_officer');
}

it('answers questions for every bidder without naming who asked, and moves the deadline by addendum', function () {
    $event = issuedRfq($this->requisition, [$this->alpha, $this->beta]);
    $question = inTenant(fn () => Clarification::query()->create([
        'sourcing_event_id' => $event->id, 'supplier_id' => $this->alpha->id, 'asked_by' => $this->team['officer']->id, 'question' => 'Is 32 GB acceptable?',
    ]));
    $this->post(p("sourcing/{$event->id}/clarifications/{$question->id}/answer"), ['answer' => 'Yes, 16 GB or more.', 'shared' => true])->assertSessionHasNoErrors();
    $this->post(p("sourcing/{$event->id}/clarifications/{$question->id}/answer"), ['answer' => 'Changed.'])->assertSessionHasErrors('answer');

    // Beta sees the answer; nothing says Alpha asked.
    $visible = inTenant(fn () => Clarifications::visibleTo($event->fresh(), $this->beta->id));
    expect($visible)->toHaveCount(1)->and($visible->first()->answer)->toBe('Yes, 16 GB or more.');

    $due = now()->addWeeks(2)->startOfMinute();
    $this->post(p("sourcing/{$event->id}/addenda"), ['title' => 'Warranty', 'body' => 'Three years required.', 'new_due_at' => $due->toDateTimeString()])->assertSessionHasNoErrors();
    expect(inTenant(fn () => $event->fresh()->quotes_due_at->equalTo($due)))->toBeTrue();
    $this->get(p("sourcing/{$event->id}"))->assertInertia(fn (Assert $page) => $page->where('rounds.addenda.0.number', 1)->where('rounds.clarifications.0.shared', true));
});

it('asks chosen bidders for revised offers, keeps the first offer, and refuses the others', function () {
    $event = issuedRfq($this->requisition, [$this->alpha, $this->beta]);
    quote($event, $this->alpha, [1 => '1000', 2 => '400']);
    quote($event, $this->beta, [1 => '1100', 2 => '400']);
    $this->travel(8)->days();
    $this->post(p("sourcing/{$event->id}/close"))->assertSessionHasNoErrors();

    $this->post(p("sourcing/{$event->id}/revised-offers"), ['supplier_ids' => [$this->beta->id], 'quotes_due_at' => now()->addDays(3)->toDateTimeString(), 'reason' => ''])
        ->assertSessionHasErrors('reason');
    $this->post(p("sourcing/{$event->id}/revised-offers"), ['supplier_ids' => [$this->beta->id], 'quotes_due_at' => now()->addDays(3)->toDateTimeString(), 'reason' => 'Clarified warranty; best and final offer.'])
        ->assertSessionHasNoErrors();
    expect(inTenant(fn () => $event->fresh()))->round->toBe(2)->status->toBe('issued');

    $items = inTenant(fn () => $event->items()->get());
    $this->post(p("sourcing/{$event->id}/quotations"), ['supplier_id' => $this->alpha->id, 'quoted_on' => now()->toDateString(), 'currency' => 'SSP',
        'lines' => $items->map(fn ($i) => ['sourcing_item_id' => $i->id, 'unit_price' => '1', 'compliant' => true])->all()])->assertSessionHasErrors('supplier_id');
    $revised = quote($event, $this->beta, [1 => '950', 2 => '400']);

    expect($revised->revision)->toBe(2)->and($revised->total_minor)->toBe(420000);
    $kept = inTenant(fn () => QuotationRevision::query()->where('quotation_id', $revised->id)->sole());
    expect($kept->round)->toBe(2)->and(json_decode($kept->payload, true)['prices']['money']['total_minor'])->toBe(480000);
});

it('runs pools only once approved, admits against the required documents, and invites admitted members only', function () {
    $this->post(p('pools'), ['name' => 'Solar pumps', 'admission_criteria' => 'Two references.', 'status' => 'open'])->assertSessionHasErrors('pool');
    settings(['dps_enabled' => true]);
    $this->post(p('supplier-documents/standard'))->assertSessionHasNoErrors();
    $licence = inTenant(fn () => SupplierDocumentType::query()->orderBy('name')->firstOrFail());
    $this->post(p('pools'), ['name' => 'Solar pumps', 'admission_criteria' => 'Two references.', 'status' => 'open', 'required_document_types' => [$licence->id]])->assertSessionHasNoErrors();
    $pool = inTenant(fn () => SupplierPool::query()->sole());

    $this->post(p("pools/{$pool->id}/members"), ['supplier_id' => $this->alpha->id])->assertSessionHasNoErrors();
    $this->post(p("pools/{$pool->id}/members"), ['supplier_id' => $this->beta->id])->assertSessionHasNoErrors();
    $this->post(p("pools/{$pool->id}/members"), ['supplier_id' => $this->alpha->id])->assertSessionHasErrors('pool');
    $alphaMember = inTenant(fn () => SupplierPoolMember::query()->where('supplier_id', $this->alpha->id)->sole());
    $this->post(p("pools/{$pool->id}/members/{$alphaMember->id}/decide"), ['decision' => 'admitted'])->assertSessionHasErrors('decision');

    // With the document verified, Alpha is admitted; Beta is rejected with a reason.
    inTenant(fn () => SupplierDocument::query()->create([
        'supplier_id' => $this->alpha->id, 'type_id' => $licence->id, 'document_id' => Document::query()->create([
            'subject_type' => 'supplier', 'subject_id' => $this->alpha->id, 'name' => 'l.pdf', 'path' => 'x', 'size' => 1, 'mime' => 'application/pdf', 'uploaded_by' => $this->team['officer']->id,
        ])->id, 'expires_on' => now()->addYear()->toDateString(), 'status' => 'verified', 'version' => 1, 'uploaded_by' => $this->team['officer']->id,
    ]));
    $this->post(p("pools/{$pool->id}/members/{$alphaMember->id}/decide"), ['decision' => 'admitted'])->assertSessionHasNoErrors();
    $betaMember = inTenant(fn () => SupplierPoolMember::query()->where('supplier_id', $this->beta->id)->sole());
    $this->post(p("pools/{$pool->id}/members/{$betaMember->id}/decide"), ['decision' => 'rejected'])->assertSessionHasErrors('note');
    $this->post(p("pools/{$pool->id}/members/{$betaMember->id}/decide"), ['decision' => 'rejected', 'note' => 'No references.'])->assertSessionHasNoErrors();

    // An event on the pool: a non-member cannot be invited; at issue every admitted member is.
    $this->post(p('sourcing'), ['requisition_id' => $this->requisition->id, 'method' => 'rfq', 'quotes_due_at' => now()->addWeek()->toDateTimeString()])->assertSessionHasNoErrors();
    $event = inTenant(fn () => SourcingEvent::query()->latest()->firstOrFail());
    $this->put(p("sourcing/{$event->id}/pool"), ['pool_id' => $pool->id])->assertSessionHasNoErrors();
    $this->post(p("sourcing/{$event->id}/invitations"), ['supplier_ids' => [$this->beta->id]])->assertSessionHasErrors('supplier_ids');
    $this->put(p("sourcing/{$event->id}/criteria"), ['criteria' => [['name' => 'Spec', 'kind' => 'pass_fail', 'mandatory' => true]]])->assertSessionHasNoErrors();
    $this->post(p("sourcing/{$event->id}/issue"))->assertSessionHasNoErrors();
    expect(inTenant(fn () => $event->fresh()->invited()->pluck('suppliers.id')->all()))->toBe([$this->alpha->id]);
});

it('drafts a framework from one person, activates it by another, and calls off at its prices within the ceiling', function () {
    $this->post(p('frameworks'), [
        'title' => 'Laptops LTA', 'supplier_id' => $this->alpha->id, 'currency' => 'SSP', 'starts_on' => now()->toDateString(), 'ends_on' => now()->addYear()->toDateString(),
        'ceiling' => '6000',
        'items' => [
            ['description' => 'Laptop, 16 GB', 'item_type' => 'product', 'unit' => 'pcs', 'unit_price' => '1000', 'recommended' => true, 'attributes' => ['memory' => '16 GB']],
            ['description' => 'Laptop bag', 'item_type' => 'accessory', 'unit' => 'pcs', 'unit_price' => '50', 'parent_line' => 1],
            ['description' => 'Set-up', 'item_type' => 'installation', 'unit' => 'job', 'unit_price' => '400'],
        ],
    ])->assertSessionHasNoErrors();
    $agreement = inTenant(fn () => FrameworkAgreement::query()->with('items')->sole());
    expect($agreement->number)->toStartWith('LTA-')->and($agreement->items[1]->parent_item_id)->toBe($agreement->items[0]->id)
        ->and($agreement->items[2]->kind)->toBe('service');

    $lines = [['framework_item_id' => $agreement->items[0]->id, 'quantity' => '4'], ['framework_item_id' => $agreement->items[2]->id, 'quantity' => '1']];
    $this->post(p("frameworks/{$agreement->id}/orders"), ['requisition_id' => $this->requisition->id, 'lines' => $lines])->assertSessionHasErrors('framework_agreement_id');
    $this->post(p("frameworks/{$agreement->id}/activate"))->assertSessionHasErrors('agreement');

    as_($this->team['manager'], 'procurement_manager');
    $this->post(p("frameworks/{$agreement->id}/activate"))->assertSessionHasNoErrors();
    $this->post(p("frameworks/{$agreement->id}/orders"), ['requisition_id' => $this->requisition->id, 'lines' => $lines])->assertSessionHasNoErrors();
    $order = order();
    expect($order->method)->toBe('framework')->and($order->total_minor)->toBe(440000)->and($order->framework_agreement_id)->toBe($agreement->id);

    // Editing keeps the agreement's prices; the ceiling (6000) holds across call-offs.
    $this->put(p("orders/{$order->id}"), ['lines' => [['kind' => 'goods', 'description' => 'Laptop, 16 GB', 'quantity' => '4', 'unit_price' => '1']]])->assertSessionHasNoErrors();
    expect(order()->total_minor)->toBe(400000);
    $this->post(p("frameworks/{$agreement->id}/orders"), ['requisition_id' => $this->second->id, 'lines' => [['framework_item_id' => $agreement->items[0]->id, 'quantity' => '3']]])
        ->assertSessionHasErrors('lines');
    expect(inTenant(fn () => PurchaseOrder::query()->count()))->toBe(1);
});

it('expires frameworks past their end', function () {
    $agreement = inTenant(fn () => FrameworkAgreement::query()->forceCreate([
        'number' => 'LTA-X', 'title' => 'Old', 'supplier_id' => $this->alpha->id, 'currency' => 'SSP', 'starts_on' => now()->subYear()->toDateString(),
        'ends_on' => now()->subDay()->toDateString(), 'status' => 'active', 'created_by' => $this->team['officer']->id,
    ]));
    expect(inTenant(fn () => Frameworks::expire()))->toBe(1)->and(inTenant(fn () => $agreement->fresh()->status))->toBe('expired');
});

it('joins requisitions into one event, applies the method limit to the combined demand, and shows recurring demand', function () {
    $signals = inTenant(fn () => Sourcing::demandSignals());
    expect(collect($signals)->firstWhere('item', 'Laptop, 16 GB'))->quantity->toBe('8.000');

    $this->post(p('sourcing'), ['requisition_id' => $this->requisition->id, 'method' => 'rfq', 'quotes_due_at' => now()->addWeek()->toDateTimeString()])->assertSessionHasNoErrors();
    $event = inTenant(fn () => SourcingEvent::query()->latest()->firstOrFail());
    $this->post(p("sourcing/{$event->id}/requisitions"), ['requisition_id' => $this->second->id])->assertSessionHasNoErrors();
    expect(inTenant(fn () => $event->items()->count()))->toBe(4)
        ->and(inTenant(fn () => Sourcing::demandBase($event->fresh())))->toBe(2 * $this->requisition->total_base_minor);
    // The joined requisition is in use: nothing else buys it.
    $this->post(p('sourcing'), ['requisition_id' => $this->second->id, 'method' => 'rfq', 'quotes_due_at' => now()->addWeek()->toDateTimeString()])->assertSessionHasErrors('requisition_id');
    expect(inTenant(fn () => Sourcing::demandSignals()))->toBe([]);

    // A method limit is judged on the combined demand (no splitting).
    settings(['method_limits' => ['rfq' => 6000 * 100]]);
    $this->post(p('sourcing'), ['requisition_id' => $this->requisition->id, 'method' => 'rfq', 'quotes_due_at' => now()->addWeek()->toDateTimeString()])->assertSessionHasErrors();
});

it('keeps sensitive categories off price-only evaluation and auctions', function () {
    $this->post(p('categories'), ['name' => 'Medicines', 'sensitive' => true])->assertSessionHasNoErrors();
    $category = inTenant(fn () => ProcurementCategory::query()->where('name', 'Medicines')->sole());
    $this->post(p('sourcing'), ['requisition_id' => $this->requisition->id, 'method' => 'rfq', 'quotes_due_at' => now()->addWeek()->toDateTimeString(), 'category_id' => $category->id])->assertSessionHasNoErrors();
    $event = inTenant(fn () => SourcingEvent::query()->latest()->firstOrFail());
    $this->post(p("sourcing/{$event->id}/invitations"), ['supplier_ids' => [$this->alpha->id]])->assertSessionHasNoErrors();
    $this->put(p("sourcing/{$event->id}/criteria"), ['criteria' => [['name' => 'Spec', 'kind' => 'pass_fail', 'mandatory' => true]]])->assertSessionHasNoErrors();
    $this->post(p("sourcing/{$event->id}/issue"))->assertSessionHasErrors('evaluation_method');
});

it('runs a reverse auction among compliant offers with decrements and extensions, and applies the final bids', function () {
    $event = issuedRfq($this->requisition, [$this->alpha, $this->beta]);
    $alphaQ = quote($event, $this->alpha, [1 => '1000', 2 => '400']);
    quote($event, $this->beta, [1 => '1100', 2 => '400']);

    $schedule = fn (array $extra = []) => $this->post(p("sourcing/{$event->id}/auction"), [
        'starts_at' => now()->addHour()->toDateTimeString(), 'ends_at' => now()->addHours(2)->toDateTimeString(),
        'decrement_bp' => 100, 'extension_minutes' => 5, 'shows' => 'rank', ...$extra,
    ]);
    $schedule()->assertSessionHasErrors('auction');
    evaluateAll($event);
    $schedule()->assertSessionHasNoErrors();
    expect(inTenant(fn () => Auctions::status($event->fresh())))->toBe('scheduled');

    $this->travel(61)->minutes();
    $bid = fn ($supplier, $total) => inTenant(fn () => Auctions::bid($event->fresh(), $supplier, $total, $this->team['officer']));
    // At least 1% under its own last price (4400 → at most 4356).
    expect(fn () => $bid($this->alpha, '4380'))->toThrow(ValidationException::class);
    $bid($this->alpha, '4300');
    $bid($this->beta, '4250');
    expect(inTenant(fn () => Auctions::board($event->fresh(), $this->alpha->id)))->rank->toBe(2)->best->toBeNull();

    // Recommending waits for the end.
    $this->post(p("sourcing/{$event->id}/award"), ['quotation_id' => $alphaQ->id, 'justification' => 'x'])->assertSessionHasErrors(['quotation_id' => 'The auction is not over yet.']);

    // A bid in the last minutes moves the end.
    $this->travel(57)->minutes();
    $bid($this->alpha, '4200');
    expect(inTenant(fn () => $event->fresh()->getAttribute('auction_ends_at'))->greaterThan(now()->addMinutes(4)))->toBeTrue();

    $this->travel(10)->minutes();
    $this->get(p("sourcing/{$event->id}"))->assertOk();
    $alpha = inTenant(fn () => $alphaQ->fresh());
    expect($alpha->total_minor)->toBe(420000)->and($alpha->discount_minor)->toBe(20000)->and($alpha->revision)->toBe(2)
        ->and(inTenant(fn () => $event->fresh()->getAttribute('auction_status')))->toBe('closed')
        ->and(inTenant(fn () => AuctionBid::query()->count()))->toBe(3);
});

it('renders the new pages', function () {
    settings(['dps_enabled' => true, 'supplier_portal' => true]);
    $this->post(p('pools'), ['name' => 'Fuel', 'admission_criteria' => 'Licensed depot.', 'status' => 'open'])->assertSessionHasNoErrors();
    $pool = inTenant(fn () => SupplierPool::query()->sole());
    $this->post(p('frameworks'), ['title' => 'Fuel LTA', 'supplier_id' => $this->alpha->id, 'currency' => 'SSP', 'starts_on' => now()->toDateString(),
        'ends_on' => now()->addYear()->toDateString(), 'items' => [['description' => 'Diesel', 'item_type' => 'consumable', 'unit' => 'l', 'unit_price' => '2']]])->assertSessionHasNoErrors();
    $agreement = inTenant(fn () => FrameworkAgreement::query()->sole());
    $event = issuedRfq($this->requisition, [$this->alpha]);

    $this->get(p('pools'))->assertInertia(fn (Assert $page) => $page->component('pools/index')->has('pools', 1));
    $this->get(p("pools/{$pool->id}"))->assertInertia(fn (Assert $page) => $page->component('pools/show'));
    $this->get(p('frameworks'))->assertInertia(fn (Assert $page) => $page->component('frameworks/index')->has('agreements', 1));
    $this->get(p("frameworks/{$agreement->id}"))->assertInertia(fn (Assert $page) => $page->component('frameworks/show')->where('agreement.mayActivate', false));
    $this->get(p("sourcing/{$event->id}"))->assertInertia(fn (Assert $page) => $page->where('rounds.visibility', 'invited'));
    $this->get(p("suppliers/{$this->alpha->id}"))->assertInertia(fn (Assert $page) => $page->where('portal.enabled', true));
    $this->get(p('settings'))->assertForbidden();

    $person = User::query()->forceCreate(['id' => (string) str()->uuid(), 'name' => 'Ama', 'email' => 'ama@alpha.test']);
    inTenant(fn () => SupplierContact::query()->create(['supplier_id' => $this->alpha->id, 'user_id' => $person->id, 'email' => 'ama@alpha.test', 'role' => 'admin', 'status' => 'active']));
    Auth::guard('supplier')->setUser($person);
    $this->withSession([SupplierSession::TENANT => $this->platform()->organization('acme')['id']]);
    $this->get(p('supplier'))->assertInertia(fn (Assert $page) => $page->component('supplier-portal/home')->has('events', 1));
    $this->get(p('supplier/company'))->assertInertia(fn (Assert $page) => $page->component('supplier-portal/company'));
    $this->get(p("supplier/events/{$event->id}"))->assertInertia(fn (Assert $page) => $page->component('supplier-portal/event')->where('event.open', true));
    $this->get(p('supplier/pools'))->assertInertia(fn (Assert $page) => $page->component('supplier-portal/pools')->has('pools', 1));
});
