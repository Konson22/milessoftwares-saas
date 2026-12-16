<?php

use App\Models\User;
use App\Modules\Identity\Http\Controllers\GoogleSignInController;
use App\Modules\Identity\Models\SocialAccount;
use App\Support\Hosts\PlatformHosts;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\AdminFixtures;

uses(AdminFixtures::class);

beforeEach(function () {
    config([
        'platform.admin.idle_minutes' => 100_000,
        'services.google.client_id' => 'test-client',
        'services.google.client_secret' => 'test-secret',
        'services.google.redirect' => 'http://localhost/auth/google/callback',
    ]);
});

function googleStaff(bool $withMfa = true): array
{
    $staff = test()->staffWith(['support_agent']);
    $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
    if (! $withMfa) {
        $staff->user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
    } else {
        $staff->user->forceFill([
            'two_factor_secret' => encrypt($secret),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-one'])),
            'two_factor_confirmed_at' => now(),
        ])->save();
    }

    return [$staff->user->refresh(), $secret];
}

function fakeAdminGoogle(string $email, string $id = 'google-admin-1'): void
{
    $user = (new SocialiteUser)->setRaw(['email_verified' => true])->map(['id' => $id, 'name' => 'Staff Person', 'email' => $email, 'avatar' => null]);
    $provider = Mockery::mock(Provider::class);
    $provider->shouldReceive('user')->andReturn($user);
    Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
}

/** Starts the sign-in from the admin page's link, as the browser would. */
function startAdminGoogle(): void
{
    test()->get(route('google.redirect', ['for' => 'admin']))->assertRedirectContains('accounts.google.com');
}

it('offers Google on the admin sign-in page only when it is configured', function () {
    $this->get($this->adminUrl('login'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('googleUrl', PlatformHosts::url(PlatformHosts::auth(), 'auth/google').'?for=admin'));

    config(['services.google.client_id' => null]);

    $this->get($this->adminUrl('login'))->assertInertia(fn (AssertableInertia $page) => $page->where('googleUrl', null));
});

it('signs staff in with Google, then asks for the authenticator code', function () {
    [$user, $secret] = googleStaff();
    startAdminGoogle();
    fakeAdminGoogle($user->email);

    $response = $this->get(route('google.callback'));
    $this->assertGuest();
    $location = $response->headers->get('Location');
    expect($location)->toStartWith($this->adminUrl('login/google'));
    expect(SocialAccount::query()->where('user_id', $user->id)->exists())->toBeTrue();

    $this->get($location)->assertRedirect($this->adminUrl('two-factor'));
    $this->assertGuest();

    $this->post($this->adminUrl('two-factor'), ['code' => app(Google2FA::class)->getCurrentOtp($secret)])
        ->assertRedirect($this->adminUrl('/'));
    $this->assertAuthenticatedAs($user);
});

it('refuses a Google account that is not staff, and creates nothing', function () {
    $person = User::factory()->create();
    startAdminGoogle();
    fakeAdminGoogle($person->email);

    $this->get(route('google.callback'))->assertRedirect($this->adminUrl('login').'?google=failed');
    expect(SocialAccount::query()->count())->toBe(0);
    $this->assertGuest();
});

it('refuses an address with no account, even when registration is open', function () {
    startAdminGoogle();
    fakeAdminGoogle('nobody@example.com');

    $this->get(route('google.callback'))->assertRedirect($this->adminUrl('login').'?google=failed');
    expect(User::query()->where('email', 'nobody@example.com')->exists())->toBeFalse();
});

it('uses a hand-off token once, and refuses a made-up one', function () {
    [$user] = googleStaff();
    $token = str_repeat('a', 48);
    Cache::put(GoogleSignInController::ADMIN_HANDOFF_PREFIX.hash('sha256', $token), $user->id, 120);

    $this->get($this->adminUrl('login/google?token='.$token))->assertRedirect($this->adminUrl('two-factor'));
    $this->get($this->adminUrl('login/google?token='.$token))->assertRedirect($this->adminUrl('login').'?google=failed');
    $this->get($this->adminUrl('login/google?token='.str_repeat('b', 48)))->assertRedirect($this->adminUrl('login').'?google=failed');
    $this->get($this->adminUrl('login/google'))->assertRedirect($this->adminUrl('login').'?google=failed');
});

it('sends staff without two-factor to turn it on first', function () {
    [$user] = googleStaff(withMfa: false);
    $token = str_repeat('c', 48);
    Cache::put(GoogleSignInController::ADMIN_HANDOFF_PREFIX.hash('sha256', $token), $user->id, 120);

    $this->get($this->adminUrl('login/google?token='.$token))->assertRedirect($this->adminUrl('login'));
    $this->get($this->adminUrl('two-factor'))->assertRedirect($this->adminUrl('login'));
    $this->assertGuest();
});

it('keeps the ordinary Google sign-in on the auth host unchanged', function () {
    $user = User::factory()->create();
    $this->get(route('google.redirect'));
    fakeAdminGoogle($user->email);

    $this->get(route('google.callback'))
        ->assertRedirect(PlatformHosts::url(PlatformHosts::auth(), 'workspaces/continue'));
    $this->assertAuthenticatedAs($user);
});
