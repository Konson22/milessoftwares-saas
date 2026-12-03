<?php

use App\Logbook\Models\AssetCheckout;
use App\Logbook\Models\AssetReservation;
use App\Logbook\Models\Entry;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\LogSheet;
use App\Logbook\Models\RentalAgreement;
use App\Logbook\Models\RentalItem;
use App\Logbook\Models\RentalParty;
use Illuminate\Support\Str;

/*
 * ADR-0037 phase 3 (A12, A3): an entry started from a check-out, booking
 * or rental item has its asset, opening reading and reference filled in,
 * is linked to the record and shows on it; a reference field names a
 * record by its code, checked to exist.
 */

beforeEach(function () {
    $this->travelTo('2026-12-03 08:00:00');
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p('resources'), ['code' => 'GEN-01', 'name' => 'Generator', 'type' => 'Generator'])->assertSessionHasNoErrors();
    $this->post(p('resources'), ['code' => 'GEN-02', 'name' => 'Spare generator', 'type' => 'Generator'])->assertSessionHasNoErrors();
    $this->gen = inTenant(fn () => LogResource::query()->where('code', 'GEN-01')->sole());
    $this->spare = inTenant(fn () => LogResource::query()->where('code', 'GEN-02')->sole());
    $this->logbook = logbook('Plant');
    $this->post(p('logbooks/'.$this->logbook->id.'/sheets'), ['name' => 'Generator run', 'code' => 'RUN', 'review_required' => false])->assertSessionHasNoErrors();
    $this->sheet = inTenant(fn () => LogSheet::query()->where('code', 'RUN')->sole());
    $this->post(p("sheets/{$this->sheet->id}/publish"), [
        'fields' => [
            ['name' => 'asset', 'label' => 'Generator', 'type' => 'resource', 'required' => true],
            ['name' => 'hours_start', 'label' => 'Hours at start', 'type' => 'decimal', 'required' => false],
            ['name' => 'hours_end', 'label' => 'Hours at end', 'type' => 'decimal', 'required' => false],
            ['name' => 'checkout', 'label' => 'Check-out', 'type' => 'reference', 'refers_to' => 'checkout', 'required' => false],
            ['name' => 'rental', 'label' => 'Rental', 'type' => 'reference', 'refers_to' => 'rental', 'required' => false],
        ],
        'recording' => ['mode' => 'event', 'subject' => 'asset', 'activity' => ['measure' => 'hour_meter', 'resource_field' => 'asset', 'start_field' => 'hours_start', 'end_field' => 'hours_end']],
    ])->assertSessionHasNoErrors();
    addMember($this->logbook, $this->team['writer']);

    $writer = $this->team['writer'];
    $manager = $this->team['manager'];
    [$this->checkout, $this->item, $this->booking] = inTenant(function () use ($writer, $manager) {
        $hold = AssetReservation::query()->forceCreate(['log_resource_id' => $this->gen->id, 'source' => 'manual', 'status' => 'active', 'reference' => 'BKG-2026-000001',
            'starts_at' => now()->subHour(), 'ends_at' => now()->addDay(), 'for_user_id' => $writer->id]);
        $checkout = AssetCheckout::query()->forceCreate(['reference' => 'CKO-2026-000001', 'log_resource_id' => $this->gen->id, 'reservation_id' => $hold->id, 'status' => 'out',
            'holder_id' => $writer->id, 'released_by' => $manager->id, 'released_at' => now()->subHour(), 'due_at' => now()->addDay(),
            'reading_measure' => 'hour_meter', 'opening_reading' => '1520.5', 'opening_condition' => 'good']);
        $party = RentalParty::query()->forceCreate(['kind' => 'provider', 'name' => 'Hire Co', 'created_by' => $manager->id]);
        $deal = RentalAgreement::query()->forceCreate(['reference' => 'RNT-2026-000001', 'direction' => 'inbound', 'party_id' => $party->id, 'status' => 'active',
            'starts_at' => now()->subDay(), 'ends_at' => now()->addWeek(), 'created_by' => $manager->id]);
        $item = RentalItem::query()->forceCreate(['agreement_id' => $deal->id, 'log_resource_id' => $this->spare->id, 'reading_measure' => 'hour_meter',
            'handed_over_at' => now()->subDay(), 'handed_over_by' => $manager->id, 'opening_reading' => '88']);

        return [$checkout, $item, $hold];
    });
});

function ctxWrite(array $values, array $more = [])
{
    return test()->post(p('entries'), [
        'sheet_id' => test()->sheet->id, 'occurred_at' => '2026-12-03T07:00', 'activity_started_at' => '2026-12-03T07:00', 'activity_ended_at' => '2026-12-03T09:00',
        'values' => $values, 'idempotency_key' => (string) Str::uuid7(), 'submit' => true, ...$more,
    ]);
}

it('starts an entry from a check-out with its asset, opening reading and reference, and shows it on the check-out', function () {
    as_($this->team['writer'], 'logbook_contributor');
    // From the check-out with no sheet chosen: the only sheet recording generators opens directly.
    $this->get(p('entries/new?context=checkout:'.$this->checkout->id))
        ->assertRedirectContains('sheet='.$this->sheet->id);
    $this->get(p("entries/new?sheet={$this->sheet->id}&context=checkout:{$this->checkout->id}"))->assertInertia(fn ($page) => $page
        ->where('values.asset', $this->gen->id)->where('values.hours_start', '1520.5')->where('values.checkout', 'CKO-2026-000001')
        ->where('context.label', 'Check-out CKO-2026-000001'));

    // Another asset than the check-out's is refused.
    ctxWrite(['asset' => $this->spare->id, 'hours_start' => '88', 'hours_end' => '90'], ['context_type' => 'checkout', 'context_id' => $this->checkout->id])->assertSessionHasErrors('context');

    ctxWrite(['asset' => $this->gen->id, 'hours_start' => '1520.5', 'hours_end' => '1523', 'checkout' => 'cko-2026-000001'], ['context_type' => 'checkout', 'context_id' => $this->checkout->id])
        ->assertSessionHasNoErrors();
    $entry = latestEntry();
    expect($entry->context_type)->toBe('checkout')->and($entry->context_id)->toBe($this->checkout->id)
        ->and($entry->values['checkout'])->toBe('CKO-2026-000001');
    $this->get(p("entries/{$entry->id}"))->assertInertia(fn ($page) => $page->where('context.label', 'Check-out CKO-2026-000001'));
    $this->get(p('checkouts'))->assertInertia(fn ($page) => $page->where('checkouts.data.0.entries.count', 1)->where('checkouts.data.0.can.record', true));
});

it('starts an entry from a rental item out on hire and lists it on the rental', function () {
    as_($this->team['writer'], 'logbook_contributor');
    $this->get(p("entries/new?sheet={$this->sheet->id}&context=rental_item:{$this->item->id}"))->assertInertia(fn ($page) => $page
        ->where('values.asset', $this->spare->id)->where('values.hours_start', '88')->where('values.rental', 'RNT-2026-000001'));
    ctxWrite(['asset' => $this->spare->id, 'hours_start' => '88', 'hours_end' => '92', 'rental' => 'RNT-2026-000001'], ['context_type' => 'rental_item', 'context_id' => $this->item->id])
        ->assertSessionHasNoErrors();
    $entry = latestEntry();

    as_($this->team['manager'], 'logbook_manager');
    $this->get(p('rentals/'.$this->item->agreement_id))->assertInertia(fn ($page) => $page->where("itemEntries.{$this->item->id}.0.id", $entry->id));

    // Returned: no more entries from it.
    inTenant(fn () => RentalItem::query()->whereKey($this->item->id)->update(['returned_at' => now()]));
    as_($this->team['writer'], 'logbook_contributor');
    ctxWrite(['asset' => $this->spare->id], ['context_type' => 'rental_item', 'context_id' => $this->item->id])->assertSessionHasErrors('context');
});

it('starts an entry from a booking, and checks reference fields against the records', function () {
    as_($this->team['writer'], 'logbook_contributor');
    ctxWrite(['asset' => $this->gen->id], ['context_type' => 'booking', 'context_id' => $this->booking->id])->assertSessionHasNoErrors();
    expect(latestEntry()->context_type)->toBe('booking');

    ctxWrite(['asset' => $this->gen->id, 'checkout' => 'CKO-2026-000999'])->assertSessionHasErrors(['values.checkout']);
    ctxWrite(['asset' => $this->gen->id, 'rental' => 'not a code'])->assertSessionHasErrors(['values.rental']);
    // A rental code in a check-out field is not a check-out.
    ctxWrite(['asset' => $this->gen->id, 'checkout' => 'RNT-2026-000001'])->assertSessionHasErrors(['values.checkout']);
    expect(inTenant(fn () => Entry::query()->count()))->toBe(1);
});

it('refuses a reference field that says nothing of what it refers to', function () {
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p("sheets/{$this->sheet->id}/publish"), [
        'fields' => [['name' => 'ref', 'label' => 'Ref', 'type' => 'reference', 'required' => false]],
    ])->assertSessionHasErrors('fields.0.refers_to');
});
