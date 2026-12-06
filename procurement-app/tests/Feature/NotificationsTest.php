<?php

use App\Mail\ProcurementNotice;
use App\Procurement\Models\Notification;
use App\Procurement\Models\SupplierDocumentType;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * ADR-0041 Phase 2: notifications. Approvers are told what waits for them
 * and submitters what was decided; sealed bids ready to open and
 * evaluations to do reach the people allowed to act; supplier documents
 * expiring or expired reach the supplier managers once per state. Never
 * the actor, never twice, never prices, and each member sees only their own.
 */

beforeEach(function () {
    Mail::fake();
    $this->team = team();
});

/** @return list<string> titles of a person's notifications */
function told($user, string $slug = 'acme'): array
{
    return inTenant(fn () => Notification::query()->where('user_id', $user->id)->orderBy('created_at')->pluck('title')->all(), $slug);
}

it('tells approvers what waits for them, and the requester what was decided', function () {
    ['requester' => $requester, 'approver' => $approver, 'officer' => $officer] = $this->team;
    as_($requester, 'procurement_requester');
    $requisition = requisition();

    expect(told($approver))->toBe(["Requisition {$requisition->number} waits for your approval"])
        ->and(told($requester))->toBe([])
        // Not the officer: holding sourcing rights is not approving requisitions.
        ->and(told($officer))->toBe([]);
    $notice = inTenant(fn () => Notification::query()->where('user_id', $approver->id)->sole());
    expect($notice->body)->toContain('SSP')->and($notice->link)->toBe("requisitions/{$requisition->id}")->and($notice->emailed_at)->not->toBeNull();
    Mail::assertSent(ProcurementNotice::class, fn (ProcurementNotice $mail) => $mail->hasTo($approver->email) && str_contains($mail->link, "/requisitions/{$requisition->id}"));

    as_($approver, 'procurement_department_approver');
    decide("requisitions/{$requisition->id}/decide", 'return', 'Add the quotation you were given.')->assertSessionHasNoErrors();
    expect(told($requester))->toBe(["Requisition {$requisition->number} was returned to you for changes"])
        ->and(inTenant(fn () => Notification::query()->where('user_id', $requester->id)->sole()->body))->toBe('Add the quotation you were given.')
        ->and(told($approver))->toHaveCount(1);
});

it('tells who may open sealed bids when a sealed event closes, and the evaluators when evaluation opens', function () {
    ['requester' => $requester, 'approver' => $approver, 'officer' => $officer, 'manager' => $manager, 'evaluator' => $evaluator] = $this->team;
    as_($requester, 'procurement_requester');
    $requisition = requisition();
    as_($approver, 'procurement_department_approver');
    decide("requisitions/{$requisition->id}/decide");
    as_($officer, 'procurement_officer');
    $alpha = supplier('Alpha Traders');
    $event = issuedRfq($requisition, [$alpha], 'rfp');
    quote($event, $alpha, [1 => '1000', 2 => '400']);
    $this->post(p("sourcing/{$event->id}/close"))->assertSessionHasNoErrors();

    // (The manager also approves requisitions, so was told of that one too.)
    expect(told($manager))->toContain("Sealed bids of {$event->number} are ready to open")
        ->and(told($officer))->toBe([]);

    $this->post(p("sourcing/{$event->id}/evaluation"))->assertSessionHasNoErrors();
    expect(told($evaluator))->toBe(["{$event->number} is open for evaluation"]);
    // No bid prices in anything told about sourcing (the requisition's own estimate may be).
    expect(inTenant(fn () => Notification::query()->where('category', 'sourcing')->get()->map(fn ($n) => $n->title.' '.$n->body)->implode(' ')))->not->toContain('4,400');
});

it('tells supplier managers once when a document is expiring and again when it has expired', function () {
    Storage::fake('local');
    ['officer' => $officer, 'manager' => $manager, 'requester' => $requester] = $this->team;
    as_($officer, 'procurement_officer');
    $this->post(p('supplier-documents/standard'))->assertSessionHasNoErrors();
    $supplier = supplier('Nile Solar Ltd');
    $tax = inTenant(fn () => SupplierDocumentType::query()->where('name', 'Tax clearance certificate')->sole());
    $expires = now()->addDays(10)->toDateString();
    $this->post(p("suppliers/{$supplier->id}/compliance"), [
        'type_id' => $tax->id, 'file' => UploadedFile::fake()->create('tax.pdf', 20, 'application/pdf'), 'expires_on' => $expires,
    ])->assertSessionHasNoErrors();

    // The manager turned supplier emails off.
    as_($manager, 'procurement_manager');
    $this->put(p('notifications/settings'), ['email' => ['approvals' => true, 'sourcing' => true, 'suppliers' => false]])->assertSessionHasNoErrors();

    $this->artisan('procurement:reminders')->assertSuccessful();
    $this->artisan('procurement:reminders')->assertSuccessful();
    $expiring = "Nile Solar Ltd: Tax clearance certificate expires on {$expires}";
    expect(told($officer))->toBe([$expiring])->and(told($manager))->toBe([$expiring])->and(told($requester))->toBe([]);
    Mail::assertSent(ProcurementNotice::class, fn (ProcurementNotice $mail) => $mail->hasTo($officer->email) && $mail->heading === $expiring);
    Mail::assertNotSent(ProcurementNotice::class, fn (ProcurementNotice $mail) => $mail->hasTo($manager->email) && $mail->heading === $expiring);

    $this->travel(11)->days();
    $this->artisan('procurement:reminders')->assertSuccessful();
    expect(told($officer))->toBe([$expiring, "Nile Solar Ltd: Tax clearance certificate expired on {$expires}"]);
});

it('shows members only their own notifications, and opening one marks it read', function () {
    ['requester' => $requester, 'approver' => $approver] = $this->team;
    as_($requester, 'procurement_requester');
    $requisition = requisition();
    $notice = inTenant(fn () => Notification::query()->where('user_id', $approver->id)->sole());

    // Someone else's notification is not found.
    $this->get(p("notifications/{$notice->id}/open"))->assertNotFound();
    $this->get(p('notifications'))->assertInertia(fn (Assert $page) => $page->component('notifications/index')->has('notifications', 0)->where('unreadNotifications', 0));

    as_($approver, 'procurement_department_approver');
    $this->get(p('notifications'))->assertInertia(fn (Assert $page) => $page->has('notifications', 1)->where('unread', 1)->where('unreadNotifications', 1));
    $this->get(p("notifications/{$notice->id}/open"))->assertRedirect("/procurement/requisitions/{$requisition->id}");
    expect(inTenant(fn () => $notice->fresh()->read_at))->not->toBeNull();

    // Another organization's member never sees it, even with the id.
    $globex = team('globex');
    as_($globex['approver'], 'procurement_department_approver', 'globex');
    $this->get(p("notifications/{$notice->id}/open", 'globex'))->assertNotFound();
});
