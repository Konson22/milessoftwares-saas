<?php

use App\Logbook\Assignments;
use App\Logbook\Models\AssetDisposal;
use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\RentalAgreement;
use App\Logbook\Models\RentalItem;
use App\Logbook\Models\RentalParty;

/*
 * ADR-0035 R2: handovers and returns with readings and condition, damage
 * raised as issues linked to the agreement, verification by someone other
 * than the recorder (or an explained override), closing with no
 * settlement; a hired-in asset is given back to its provider.
 */

beforeEach(function () {
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
});

function hireAsset(string $code = 'CAR-01', array $extra = []): LogResource
{
    test()->post(p('resources'), ['code' => $code, 'name' => "{$code} unit", 'type' => 'Pickup', ...$extra])->assertSessionHasNoErrors();

    return inTenant(fn () => LogResource::query()->where('code', $code)->sole());
}

/** A reserved agreement over now. @param list<string> $assets */
function hireDeal(array $assets, string $direction = 'outbound'): RentalAgreement
{
    $kind = $direction === 'outbound' ? 'customer' : 'provider';
    $name = "Party {$kind} ".count(inTenant(fn () => RentalParty::query()->get()->all()));
    test()->post(p('rental-parties'), ['name' => $name, 'kind' => $kind])->assertSessionHasNoErrors();
    $party = inTenant(fn () => RentalParty::query()->where('name', $name)->sole());
    test()->post(p('rentals'), [
        'direction' => $direction, 'party_id' => $party->id, 'resource_ids' => $assets,
        'starts_at' => now()->subHour()->format('Y-m-d\TH:i'), 'ends_at' => now()->addDays(3)->format('Y-m-d\TH:i'),
    ])->assertSessionHasNoErrors();
    $deal = inTenant(fn () => RentalAgreement::query()->latest('created_at')->latest('reference')->firstOrFail());
    test()->post(p("rentals/{$deal->id}/reserve"))->assertSessionHasNoErrors();

    return $deal->fresh();
}

function itemOf(RentalAgreement $deal, LogResource $asset): RentalItem
{
    return inTenant(fn () => RentalItem::query()->where('agreement_id', $deal->id)->where('log_resource_id', $asset->id)->sole());
}

it('hands over, takes back, verifies and closes without any settlement', function () {
    $car = hireAsset();
    $this->post(p("resources/{$car->id}/custodian"), ['target_type' => 'user', 'target_id' => $this->team['manager']->id])->assertSessionHasNoErrors();
    $deal = hireDeal([$car->id]);
    $item = itemOf($deal, $car);
    $url = p("rentals/{$deal->id}/items/{$item->id}");

    $tech = actingAsRole('logbook_technician', name: 'Technician');
    $this->post("{$url}/return", ['condition' => 'good'])->assertSessionHasErrors('agreement');
    $this->post("{$url}/handover", ['condition' => 'good', 'handed_over_at' => now()->addDay()->format('Y-m-d\TH:i')])->assertSessionHasErrors('handed_over_at');
    $this->post("{$url}/handover", ['condition' => 'good', 'reading_measure' => 'odometer'])->assertSessionHasErrors('opening_reading');
    $this->post("{$url}/handover", ['condition' => 'good', 'reading_measure' => 'odometer', 'opening_reading' => '1000'])->assertSessionHasNoErrors();
    expect($deal->fresh()->status)->toBe('active')->and($item->fresh()->opening_reading)->toBe('1000.00')
        ->and($car->fresh()->condition)->toBe('good')
        // Our custodian stays accountable while it is out (D-R1).
        ->and(inTenant(fn () => Assignments::custodianRow($car->id)?->user_id))->toBe($this->team['manager']->id);
    $this->post("{$url}/handover", ['condition' => 'good'])->assertSessionHasErrors('item');
    $this->get(p("resources/{$car->id}"))->assertInertia(fn ($page) => $page->where('rentals.state.state', 'hired_out'));

    // The closing reading is not below the opening one.
    $this->post("{$url}/return", ['condition' => 'fair', 'closing_reading' => '900'])->assertSessionHasErrors('closing_reading');
    $this->post("{$url}/return", ['condition' => 'fair'])->assertSessionHasErrors('closing_reading');
    $this->post("{$url}/return", ['condition' => 'fair', 'closing_reading' => '1250', 'note' => 'Dusty'])->assertSessionHasNoErrors();
    expect($deal->fresh()->status)->toBe('returned')->and($car->fresh()->condition)->toBe('fair');

    // Technicians record; people who close verify and close.
    $this->post("{$url}/verify")->assertForbidden();
    $this->post(p("rentals/{$deal->id}/close"))->assertForbidden();
    actingAsRole('logbook_supervisor', name: 'Supervisor');
    $this->post(p("rentals/{$deal->id}/close"))->assertSessionHasErrors('agreement');
    $this->post("{$url}/verify", ['verification_note' => 'Checked bodywork'])->assertSessionHasNoErrors();
    $this->get(p("rentals/{$deal->id}"))->assertInertia(fn ($page) => $page->where('can.close', true)->where('items.0.usage', 250));
    $this->post(p("rentals/{$deal->id}/close"), ['reason' => 'All good'])->assertSessionHasNoErrors();

    $deal = $deal->fresh();
    expect($deal->status)->toBe('closed')->and($deal->closing_note)->toBe('All good')
        ->and($car->fresh()->lifecycle_stage)->not->toBe('retired')
        ->and($item->fresh()->returned_by)->toBe($tech->id);
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p("rentals/{$deal->id}/extend"), ['new_ends_at' => now()->addDays(9)->format('Y-m-d\TH:i'), 'reason' => 'x'])->assertSessionHasErrors('new_ends_at');
});

it('lets whoever recorded a return verify it only by overriding with a reason', function () {
    $car = hireAsset();
    $deal = hireDeal([$car->id]);
    $url = p("rentals/{$deal->id}/items/".itemOf($deal, $car)->id);
    $this->post("{$url}/handover", ['condition' => 'good'])->assertSessionHasNoErrors();
    $this->post("{$url}/return", ['condition' => 'good'])->assertSessionHasNoErrors();
    $this->post("{$url}/verify")->assertSessionHasErrors('verification_note');
    $this->post("{$url}/verify", ['override' => true])->assertSessionHasErrors('verification_note');
    $this->post("{$url}/verify", ['override' => true, 'verification_note' => 'Alone on site today'])->assertSessionHasNoErrors();
    expect(itemOf($deal, $car)->verified_by)->toBe($this->team['manager']->id);
});

it('returns assets one by one and allows a lower reading only after a meter change', function () {
    $car = hireAsset();
    $van = hireAsset('VAN-01');
    $deal = hireDeal([$car->id, $van->id]);
    $carUrl = p("rentals/{$deal->id}/items/".itemOf($deal, $car)->id);
    $vanUrl = p("rentals/{$deal->id}/items/".itemOf($deal, $van)->id);
    $this->post("{$carUrl}/handover", ['condition' => 'good', 'reading_measure' => 'odometer', 'opening_reading' => '5000', 'handed_over_at' => now()->subMinutes(30)->format('Y-m-d\TH:i')])
        ->assertSessionHasNoErrors();
    $this->post("{$vanUrl}/handover", ['condition' => 'good'])->assertSessionHasNoErrors();

    $this->post("{$vanUrl}/return", ['condition' => 'good'])->assertSessionHasNoErrors();
    expect($deal->fresh()->status)->toBe('active');

    // The odometer was replaced while out: a lower reading is then accepted.
    $this->post(p("resources/{$car->id}/meter-events"), [
        'measure' => 'odometer', 'kind' => 'replaced', 'reading' => '0', 'occurred_at' => now()->subMinutes(10)->format('Y-m-d\TH:i'), 'reason' => 'Cluster swapped',
    ])->assertSessionHasNoErrors();
    $this->post("{$carUrl}/return", ['condition' => 'good', 'closing_reading' => '40'])->assertSessionHasNoErrors();
    expect($deal->fresh()->status)->toBe('returned');
});

it('raises damage as an issue on the agreement that closing leaves open', function () {
    $car = hireAsset();
    $deal = hireDeal([$car->id]);
    $url = p("rentals/{$deal->id}/items/".itemOf($deal, $car)->id);
    $this->post("{$url}/handover", ['condition' => 'good'])->assertSessionHasNoErrors();
    $this->post("{$url}/issues", ['title' => 'Cracked mirror', 'severity' => 'low'])->assertSessionHasNoErrors();
    $this->post("{$url}/return", ['condition' => 'poor', 'damage' => ['title' => 'Dented door', 'severity' => 'high', 'restriction' => 'out_of_service']])
        ->assertSessionHasNoErrors();

    $issues = inTenant(fn () => LogException::query()->where('rental_agreement_id', $deal->id)->orderBy('reference')->get());
    expect($issues)->toHaveCount(2)->and($issues->pluck('resource_id')->unique()->all())->toBe([$car->id])
        ->and($car->fresh()->operational_status)->toBe('out_of_service');

    actingAsRole('logbook_supervisor', name: 'Supervisor');
    $this->post("{$url}/verify")->assertSessionHasNoErrors();
    $this->post(p("rentals/{$deal->id}/close"))->assertSessionHasNoErrors();
    expect($issues->map(fn ($i) => $i->fresh()->status)->unique()->all())->toBe(['open'])
        ->and($this->get(p("rentals/{$deal->id}"))->viewData('page')['props']['issues'])->toHaveCount(2);
});

it('gives a hired-in asset back to its provider when the agreement closes', function () {
    $excavator = hireAsset('EXC-01', ['ownership_type' => 'rented']);
    $deal = hireDeal([$excavator->id], 'inbound');
    $url = p("rentals/{$deal->id}/items/".itemOf($deal, $excavator)->id);
    $this->post("{$url}/handover", ['condition' => 'good', 'reading_measure' => 'hour_meter', 'opening_reading' => '120'])->assertSessionHasNoErrors();
    $this->post("{$url}/return", ['condition' => 'good', 'closing_reading' => '180'])->assertSessionHasNoErrors();
    actingAsRole('logbook_supervisor', name: 'Supervisor');
    $this->post("{$url}/verify")->assertSessionHasNoErrors();
    $this->post(p("rentals/{$deal->id}/close"))->assertSessionHasNoErrors();

    $excavator = $excavator->fresh();
    expect($excavator->lifecycle_stage)->toBe('retired')->and($excavator->operational_status)->toBe('inactive')
        ->and($excavator->operational_note)->toContain('Returned to provider');
});

it('refuses handovers of unusable assets, disposal while hired, and work by the wrong people', function () {
    $car = hireAsset();
    $deal = hireDeal([$car->id]);
    $url = p("rentals/{$deal->id}/items/".itemOf($deal, $car)->id);
    $this->put(p("resources/{$car->id}/operational-status"), ['operational_status' => 'out_of_service', 'operational_note' => 'Brakes'])->assertSessionHasNoErrors();
    $this->post("{$url}/handover", ['condition' => 'good'])->assertSessionHasErrors('item');
    $this->put(p("resources/{$car->id}/operational-status"), ['operational_status' => 'available', 'operational_note' => 'Fixed'])->assertSessionHasNoErrors();

    // A hired asset is not disposed of.
    $this->post(p("resources/{$car->id}/disposals"), ['method' => 'sold', 'reason' => 'Old'])->assertSessionHasNoErrors();
    $disposal = inTenant(fn () => AssetDisposal::query()->sole());
    actingAsRole('logbook_administrator', name: 'Admin');
    $this->post(p("disposals/{$disposal->id}/approve"))->assertSessionHasNoErrors();
    $this->post(p("disposals/{$disposal->id}/complete"))->assertSessionHasErrors('disposal');

    as_($this->team['writer'], 'logbook_contributor');
    $this->post("{$url}/handover", ['condition' => 'good'])->assertForbidden();
    actingAsRole('logbook_driver', name: 'Driver');
    $this->post("{$url}/handover", ['condition' => 'good'])->assertSessionHasNoErrors();
    $this->post("{$url}/return", ['condition' => 'good'])->assertSessionHasNoErrors();
    $this->post("{$url}/verify")->assertForbidden();
});
