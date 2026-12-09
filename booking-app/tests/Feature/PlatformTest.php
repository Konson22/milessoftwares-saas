<?php

use App\Models\Resource;
use App\Models\ResourceType;
use App\Models\User;
use App\Support\Permissions;
use App\Support\Settings;
use Illuminate\Support\Str;
use Miles\PlatformClient\Webhooks\Signature;

/*
 * Booking as a platform product: its permissions are the catalog's, Central
 * sets up each workspace, workspaces never see each other, and the workspace
 * owner may do everything.
 */

function provisionBooking(string $slug, string $key)
{
    $body = json_encode([
        'step_id' => $key,
        'application' => 'booking',
        'organization' => [
            'id' => test()->platform()->organization($slug)['id'],
            'slug' => $slug,
            'display_name' => Str::headline($slug),
            'country_code' => 'SS',
            'default_currency' => 'SSP',
            'timezone' => 'Africa/Juba',
        ],
    ]);

    return test()->call('POST', 'http://product.internal/booking/platform/tenants', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_MILES_SIGNATURE' => Signature::header($body, 'whsec_test', time()),
        'HTTP_IDEMPOTENCY_KEY' => $key,
    ], $body);
}

it('declares in its catalog exactly the permissions the app checks', function () {
    $catalog = json_decode((string) file_get_contents(base_path('platform/catalog.json')), true);
    $declared = collect($catalog['permissions'])->pluck('key')->map(fn ($k) => Str::after($k, 'booking.'))->sort()->values()->all();

    expect($declared)->toBe(collect(array_keys(Permissions::all()))->sort()->values()->all());

    foreach ($catalog['roles'] as $role) {
        expect(array_diff($role['permissions'], collect($catalog['permissions'])->pluck('key')->all()))->toBe([]);
    }
});

it('sets up a workspace when Central provisions it', function () {
    provisionBooking('globex', 'step-1')->assertCreated();

    $this->asTenant('globex', function () {
        expect(ResourceType::query()->pluck('code')->sort()->values()->all())->toBe(['equipment', 'meeting-room', 'vehicle'])
            ->and(Settings::get('organization_name'))->toBe('Globex')
            ->and(Settings::get('timezone'))->toBe('Africa/Juba');
    });
});

it('refuses unsigned provisioning calls', function () {
    $this->postJson('http://product.internal/booking/platform/tenants', ['organization' => ['id' => (string) Str::uuid(), 'slug' => 'x']], ['Idempotency-Key' => 'k'])
        ->assertUnauthorized();
});

it('keeps each workspace\'s resources to itself', function () {
    $theirs = $this->asTenant('globex', fn () => Resource::factory()->create(['name' => 'Globex Boardroom']));
    $admin = $this->userWithRole('administrator');

    $this->actingAs($admin)->get('/resources')->assertOk()->assertDontSee('Globex Boardroom');
    $this->actingAs($admin)->get("/resources/{$theirs->id}")->assertNotFound();
    $this->actingAs($admin)->post('/bookings', bookingPayload($theirs))->assertSessionHasErrors('lines.0.resource_id');
});

it('lets the workspace owner do everything without a Booking role', function () {
    $owner = User::factory()->create();
    $this->platform()->grant($this->workspace, $owner->id, owner: true);

    $this->actingAs($owner)->get('/settings')->assertOk();
    $this->actingAs($owner)->get('/people')->assertOk();
});

it('sends signed-out visitors to the platform sign-in', function () {
    $this->get('/calendar')->assertRedirect($this->workspaceUrl($this->workspace, '/auth/login'));
});
