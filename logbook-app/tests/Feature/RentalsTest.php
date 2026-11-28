<?php

use App\Logbook\Models\AuditEvent;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\RentalAgreement;
use App\Logbook\Models\RentalParty;
use App\Logbook\Models\WorkFile;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/*
 * ADR-0035 R1: customers and providers, agreements and their assets,
 * reservations that never double-book an asset, extensions, documents.
 * Operational only: no amount is asked for, stored or shown.
 */

beforeEach(function () {
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
});

function rentalAsset(string $code = 'GEN-01', array $extra = []): LogResource
{
    test()->post(p('resources'), ['code' => $code, 'name' => "{$code} unit", 'type' => 'Generator', ...$extra])->assertSessionHasNoErrors();

    return inTenant(fn () => LogResource::query()->where('code', $code)->sole());
}

function party(string $name = 'Acme Builders', string $kind = 'customer'): RentalParty
{
    test()->post(p('rental-parties'), ['name' => $name, 'kind' => $kind])->assertSessionHasNoErrors();

    return inTenant(fn () => RentalParty::query()->where('name', $name)->sole());
}

/** @param list<string> $assets */
function agreement(RentalParty $party, array $assets, string $from, string $to, string $direction = 'outbound'): RentalAgreement
{
    test()->post(p('rentals'), [
        'direction' => $direction, 'party_id' => $party->id, 'starts_at' => $from, 'ends_at' => $to, 'resource_ids' => $assets,
        'terms' => 'Return clean and fuelled.', 'maintenance_by' => 'owner',
    ])->assertSessionHasNoErrors();

    return inTenant(fn () => RentalAgreement::query()->latest('created_at')->latest('reference')->firstOrFail());
}

function day(int $offset, string $time = '09:00'): string
{
    return now()->addDays($offset)->format('Y-m-d').'T'.$time;
}

it('keeps customers and providers, and archives one only when nothing is in progress', function () {
    $this->post(p('rental-parties'), ['name' => 'X', 'kind' => 'customer', 'email' => 'not-an-email'])->assertSessionHasErrors('email');
    $customer = party('Acme Builders');
    $provider = party('Plant Hire Ltd', 'provider');
    expect($customer->kind)->toBe('customer')->and($provider->kind)->toBe('provider');

    $gen = rentalAsset();
    agreement($customer, [$gen->id], day(1), day(5));
    // A customer hired our asset: it does not become provider-only, nor archived while it is open.
    $this->put(p("rental-parties/{$customer->id}"), ['name' => 'Acme Builders', 'kind' => 'provider'])->assertSessionHasErrors('kind');
    $this->put(p("rental-parties/{$customer->id}"), ['name' => 'Acme Builders Ltd', 'kind' => 'both', 'phone' => '+211 900'])->assertSessionHasNoErrors();
    $this->post(p("rental-parties/{$customer->id}/active"), ['active' => false])->assertSessionHasErrors('party');
    $this->post(p("rental-parties/{$provider->id}/active"), ['active' => false])->assertSessionHasNoErrors();
    expect($provider->fresh()->active)->toBeFalse()->and($customer->fresh()->name)->toBe('Acme Builders Ltd');

    // Report readers see rentals but do not keep them; contributors do not see them.
    as_($this->team['viewer'], 'logbook_viewer');
    $this->get(p('rentals'))->assertOk();
    $this->post(p('rental-parties'), ['name' => 'Y', 'kind' => 'customer'])->assertForbidden();
    as_($this->team['writer'], 'logbook_contributor');
    $this->get(p('rentals'))->assertForbidden();
});

it('drafts, reserves and never double-books an asset', function () {
    $customer = party();
    $provider = party('Plant Hire Ltd', 'provider');
    $gen = rentalAsset();
    $pump = rentalAsset('PMP-01');

    // Direction and party agree; the return comes after the start.
    $this->post(p('rentals'), ['direction' => 'outbound', 'party_id' => $provider->id, 'starts_at' => day(1), 'ends_at' => day(5), 'resource_ids' => [$gen->id]])
        ->assertSessionHasErrors('party_id');
    $this->post(p('rentals'), ['direction' => 'outbound', 'party_id' => $customer->id, 'starts_at' => day(5), 'ends_at' => day(1), 'resource_ids' => [$gen->id]])
        ->assertSessionHasErrors('ends_at');

    $first = agreement($customer, [$gen->id, $pump->id], day(1), day(5));
    $this->get(p('rentals/new'))->assertOk()->assertInertia(fn ($page) => $page->component('rentals/form')->has('assets', 2));
    $this->get(p("rentals/{$first->id}/edit"))->assertOk()->assertInertia(fn ($page) => $page->where('initial.resource_ids', fn ($ids) => count($ids) === 2));
    $this->get(p('rentals?tab=drafts'))->assertOk()->assertInertia(fn ($page) => $page->has('agreements.data', 1));
    $this->get(p('rentals?tab=parties'))->assertOk()->assertInertia(fn ($page) => $page->has('parties', 2));
    expect($first->reference)->toStartWith('RNT-')->and($first->status)->toBe('draft')->and($first->items()->count())->toBe(2);
    // A draft holds nothing: an overlapping draft is fine.
    $second = agreement($customer, [$gen->id], day(3), day(8));

    $this->post(p("rentals/{$first->id}/reserve"))->assertSessionHasNoErrors();
    expect($first->fresh()->status)->toBe('reserved');
    $this->post(p("rentals/{$second->id}/reserve"))->assertSessionHasErrors('resource_ids');
    expect($second->fresh()->status)->toBe('draft');

    // Back to back is not an overlap.
    $this->put(p("rentals/{$second->id}"), [
        'direction' => 'outbound', 'party_id' => $customer->id, 'starts_at' => day(5), 'ends_at' => day(8), 'resource_ids' => [$gen->id],
        'revision' => $second->fresh()->revision,
    ])->assertSessionHasNoErrors();
    $this->post(p("rentals/{$second->id}/reserve"))->assertSessionHasNoErrors();

    // A reserved agreement changed into a clash is refused; a stale page is refused.
    $this->put(p("rentals/{$second->id}"), [
        'direction' => 'outbound', 'party_id' => $customer->id, 'starts_at' => day(4), 'ends_at' => day(8), 'resource_ids' => [$gen->id],
        'revision' => $second->fresh()->revision,
    ])->assertSessionHasErrors('resource_ids');
    $this->put(p("rentals/{$second->id}"), [
        'direction' => 'outbound', 'party_id' => $customer->id, 'starts_at' => day(5), 'ends_at' => day(9), 'resource_ids' => [$gen->id],
        'revision' => 1,
    ])->assertSessionHasErrors('agreement');

    // Inbound uses providers.
    $hiredIn = rentalAsset('EXC-01', ['ownership_type' => 'rented']);
    $in = agreement($provider, [$hiredIn->id], day(1), day(30), 'inbound');
    $this->post(p("rentals/{$in->id}/reserve"))->assertSessionHasNoErrors();

    $actions = inTenant(fn () => AuditEvent::query()->where('subject_type', 'rental')->where('subject_id', $first->id)->pluck('action')->all());
    expect($actions)->toContain('rental.created', 'rental.reserved')
        ->and(inTenant(fn () => AuditEvent::query()->where('subject_id', $gen->id)->where('action', 'resource.rental_reserved')->count()))->toBe(2);
});

it('extends only into free time and keeps every extension', function () {
    $customer = party();
    $gen = rentalAsset();
    $first = agreement($customer, [$gen->id], day(1), day(5));
    $next = agreement($customer, [$gen->id], day(7), day(9));
    $this->post(p("rentals/{$first->id}/reserve"))->assertSessionHasNoErrors();
    $this->post(p("rentals/{$next->id}/reserve"))->assertSessionHasNoErrors();

    $this->post(p("rentals/{$first->id}/extend"), ['new_ends_at' => day(8), 'reason' => 'Site delayed'])->assertSessionHasErrors('new_ends_at');
    $this->post(p("rentals/{$first->id}/extend"), ['new_ends_at' => day(6), 'reason' => ''])->assertSessionHasErrors('reason');
    $this->post(p("rentals/{$first->id}/extend"), ['new_ends_at' => day(6), 'reason' => 'Site delayed'])->assertSessionHasNoErrors();
    $first = $first->fresh();
    expect($first->ends_at->toIso8601String())->toBe(CarbonImmutable::parse(day(6), 'UTC')->toIso8601String())
        ->and($first->extensions()->count())->toBe(1);
    // A draft is changed, not extended.
    $draft = agreement($customer, [rentalAsset('PMP-01')->id], day(1), day(2));
    $this->post(p("rentals/{$draft->id}/extend"), ['new_ends_at' => day(3), 'reason' => 'x'])->assertSessionHasErrors('new_ends_at');
});

it('cancels with a reason and frees the assets', function () {
    $customer = party();
    $gen = rentalAsset();
    $first = agreement($customer, [$gen->id], day(1), day(5));
    $this->post(p("rentals/{$first->id}/reserve"))->assertSessionHasNoErrors();
    $this->post(p("rentals/{$first->id}/cancel"))->assertSessionHasErrors('cancelled_reason');
    $this->post(p("rentals/{$first->id}/cancel"), ['reason' => 'Customer postponed'])->assertSessionHasNoErrors();
    expect($first->fresh()->status)->toBe('cancelled')->and($first->fresh()->cancelled_reason)->toBe('Customer postponed');
    $second = agreement($customer, [$gen->id], day(2), day(4));
    $this->post(p("rentals/{$second->id}/reserve"))->assertSessionHasNoErrors();
    // Cancelled is final.
    $this->post(p("rentals/{$first->id}/reserve"))->assertSessionHasErrors('agreement');
    $this->get(p("rentals/{$first->id}/edit"))->assertNotFound();
});

it('does not hire assets that are disposed, retired or inactive', function () {
    $customer = party();
    $gen = rentalAsset();
    $draft = agreement($customer, [$gen->id], day(1), day(3));
    $this->put(p("resources/{$gen->id}/operational-status"), ['operational_status' => 'inactive', 'operational_note' => 'Stored'])->assertSessionHasNoErrors();
    $this->post(p("rentals/{$draft->id}/reserve"))->assertSessionHasErrors('resource_ids');
    $this->put(p("resources/{$gen->id}/lifecycle"), ['lifecycle_stage' => 'decommissioned', 'lifecycle_note' => 'Old'])->assertSessionHasNoErrors();
    $this->put(p("resources/{$gen->id}/lifecycle"), ['lifecycle_stage' => 'retired', 'lifecycle_note' => 'Old'])->assertSessionHasNoErrors();
    $this->post(p('rentals'), ['direction' => 'outbound', 'party_id' => $customer->id, 'starts_at' => day(1), 'ends_at' => day(3), 'resource_ids' => [$gen->id]])
        ->assertSessionHasErrors('resource_ids');
});

it('shows rentals to rental roles, lets only managers change them, and never crosses workspaces', function () {
    $customer = party();
    $gen = rentalAsset();
    $deal = agreement($customer, [$gen->id], day(1), day(3));

    actingAsRole('logbook_driver', name: 'Driver');
    $this->get(p('rentals'))->assertOk();
    $this->get(p("rentals/{$deal->id}"))->assertOk()->assertInertia(fn ($page) => $page->where('can.reserve', false)->where('can.edit', false));
    $this->post(p("rentals/{$deal->id}/reserve"))->assertForbidden();
    $this->get(p('rentals/new'))->assertForbidden();
    // The asset page shows its rentals to rental roles.
    $this->get(p("resources/{$gen->id}"))->assertInertia(fn ($page) => $page->has('rentals.agreements', 1));

    as_($this->team['writer'], 'logbook_contributor');
    $this->get(p("rentals/{$deal->id}"))->assertForbidden();
    $this->get(p("resources/{$gen->id}"))->assertInertia(fn ($page) => $page->where('rentals', null));

    $other = team('globex');
    as_($other['manager'], 'logbook_manager', 'globex');
    $this->get(p("rentals/{$deal->id}", 'globex'))->assertNotFound();
    $this->post(p('rentals', 'globex'), ['direction' => 'outbound', 'party_id' => $customer->id, 'starts_at' => day(1), 'ends_at' => day(3), 'resource_ids' => []])
        ->assertSessionHasErrors('party_id');
});

it('keeps contract documents and has no amount anywhere', function () {
    Storage::fake('local');
    $customer = party();
    $gen = rentalAsset();
    $deal = agreement($customer, [$gen->id], day(1), day(3));
    $this->post(p("rentals/{$deal->id}/files"), ['kind' => 'document', 'file' => UploadedFile::fake()->create('contract.pdf', 30, 'application/pdf')])
        ->assertSessionHasNoErrors();
    $file = inTenant(fn () => WorkFile::query()->where('rental_agreement_id', $deal->id)->sole());
    $this->get(p("work-files/{$file->id}"))->assertOk();
    as_($this->team['writer'], 'logbook_contributor');
    $this->get(p("work-files/{$file->id}"))->assertForbidden();
    as_($this->team['manager'], 'logbook_manager');

    $money = '/amount|price|charge|deposit|fee|payment|balance|invoice|cost|rate|currency|refund|penalt/i';
    foreach (['log_rental_parties', 'log_rental_agreements', 'log_rental_items', 'log_rental_extensions'] as $table) {
        foreach (Schema::getColumnListing($table) as $column) {
            expect(preg_match($money, $column))->toBe(0, "{$table}.{$column}");
        }
    }
    $page = $this->get(p("rentals/{$deal->id}"))->assertOk()->viewData('page');
    $keys = [];
    array_walk_recursive($page['props']['agreement'], function ($v, $k) use (&$keys) {
        $keys[] = (string) $k;
    });
    foreach ([...$keys, ...array_keys($page['props']['agreement']['party'])] as $key) {
        expect(preg_match($money, $key))->toBe(0, $key);
    }
});
