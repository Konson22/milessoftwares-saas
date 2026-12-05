<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Integration\Support\IntegrationEvents;
use App\Modules\Memberships\Models\OrganizationMembership;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Organizations\Support\OrganizationLogos;
use App\Support\Hosts\PlatformHosts;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    Storage::fake('local');

    $this->organization = Organization::factory()->create();
    $this->owner = OrganizationMembership::factory()->create(['organization_id' => $this->organization->id]);
    $this->organization->forceFill(['owner_membership_id' => $this->owner->id])->save();
});

function storedLogoName(?string $url): string
{
    return basename((string) parse_url((string) $url, PHP_URL_PATH));
}

it('lets the owner upload, replace and remove the business logo', function () {
    $this->workIn($this->owner);

    // A wide logo keeps its shape, scaled down to fit.
    $this->post($this->businessUrl('manage/logo'), ['logo' => UploadedFile::fake()->image('logo.png', 1200, 400)])
        ->assertSessionHasNoErrors();

    $first = $this->organization->refresh()->logo_url;
    // Apps are told to read the organization again (it carries logo_url).
    expect(IntegrationEvents::cacheVersion($this->organization->id))->toBe(1);
    expect($first)->toStartWith(PlatformHosts::url(PlatformHosts::auth(), 'organization-logos/'))
        ->and(storedLogoName($first))->toMatch('/^'.OrganizationLogos::FILE_PATTERN.'$/');

    $stored = Storage::disk('local')->get('organization-logos/'.storedLogoName($first));
    [$width, $height] = getimagesizefromstring((string) $stored);
    expect([$width, $height])->toBe([OrganizationLogos::MAX_SIDE, 200]);

    $this->get($this->businessUrl('manage/settings'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('organization.logoUrl', $first));

    // The logo is served from the auth host to every app.
    $this->get(PlatformHosts::url(PlatformHosts::auth(), 'organization-logos/'.storedLogoName($first)))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png');

    // A new upload replaces the old file.
    $this->post($this->businessUrl('manage/logo'), ['logo' => UploadedFile::fake()->image('new.jpg', 300, 300)])
        ->assertSessionHasNoErrors();
    $second = $this->organization->refresh()->logo_url;
    expect($second)->not->toBe($first);
    Storage::disk('local')->assertMissing('organization-logos/'.storedLogoName($first));

    $this->delete($this->businessUrl('manage/logo'))->assertSessionHasNoErrors();
    expect($this->organization->refresh()->logo_url)->toBeNull();
    Storage::disk('local')->assertMissing('organization-logos/'.storedLogoName($second));

    expect(AuditLog::query()->whereIn('action', ['organization.logo_updated', 'organization.logo_removed'])->count())->toBe(3);
});

it('accepts only images', function () {
    $this->workIn($this->owner);

    $this->post($this->businessUrl('manage/logo'), ['logo' => UploadedFile::fake()->create('logo.pdf', 10, 'application/pdf')])
        ->assertSessionHasErrors('logo');

    expect($this->organization->refresh()->logo_url)->toBeNull();
});

it('keeps the logo to the owner', function () {
    $member = OrganizationMembership::factory()->create(['organization_id' => $this->organization->id]);
    $this->workIn($member);

    $response = $this->post($this->businessUrl('manage/logo'), ['logo' => UploadedFile::fake()->image('logo.png', 200, 200)]);

    expect($response->status())->toBeIn([403, 404])
        ->and($this->organization->refresh()->logo_url)->toBeNull();
});

it('serves only logo file names it creates', function () {
    $this->get(PlatformHosts::url(PlatformHosts::auth(), 'organization-logos/missing.png'))->assertNotFound();
    $this->get(PlatformHosts::url(PlatformHosts::auth(), 'organization-logos/'.'00000000-0000-0000-0000-000000000000.png'))->assertNotFound();
});
