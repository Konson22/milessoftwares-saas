<?php

use Illuminate\Support\Facades\Auth;
use Miles\PlatformClient\Tests\Fixtures\FakePlatform;
use Miles\PlatformClient\Tests\Fixtures\User;
use Miles\PlatformClient\Tests\TestCase;

beforeEach(function () {
    $this->platform = (new FakePlatform)->install();
});

/** A sign-in started by the outside (handoff) route, then its callback. */
function handoffSignIn(TestCase $test, FakePlatform $platform)
{
    $login = $test->get($test->url('acme', 'outside/login'));
    parse_str((string) parse_url((string) $login->headers->get('Location'), PHP_URL_QUERY), $query);
    $platform->idTokenClaims['nonce'] ??= $query['nonce'] ?? '';

    return $test->get($test->url('acme', 'auth/callback?'.http_build_query(['code' => 'c-'.bin2hex(random_bytes(3)), 'state' => $query['state'] ?? ''])));
}

it('hands a verified person who is not a member to the handoff route, without a product session', function () {
    // Ada has no access to the product in this workspace.
    $this->platform->grant('acme', FakePlatform::subject('ada'), allowed: false);

    handoffSignIn($this, $this->platform)->assertRedirect('http://acme.'.TestCase::ROOT.'/pharmacy/outside/done');

    expect(Auth::check())->toBeFalse()->and(User::query()->count())->toBe(0);
    $this->get($this->url('acme', 'outside/done'))->assertOk()->assertSee('handed off: '.FakePlatform::subject('ada'));
    // Taken once.
    $this->get($this->url('acme', 'outside/done'))->assertSee('handed off: nobody');
    // And never a way into the member pages.
    $this->get($this->url('acme'))->assertRedirect();
});

it('does not hand off an identity that failed verification', function () {
    $this->platform->idTokenClaims = ['aud' => 'some-other-client'];

    handoffSignIn($this, $this->platform)->assertForbidden();
    $this->get($this->url('acme', 'outside/done'))->assertSee('handed off: nobody');
});

it('does not redirect a later ordinary sign-in to the handoff route', function () {
    $this->platform->grant('acme', FakePlatform::subject('ada'), [FakePlatform::role('pharmacist', ['pharmacy.dispense'])]);

    // A handoff started and abandoned, then an ordinary sign-in.
    $this->get($this->url('acme', 'outside/login'));
    signIn($this, $this->platform)->assertRedirect('http://acme.'.TestCase::ROOT.'/pharmacy');

    expect(Auth::id())->toBe(FakePlatform::subject('ada'));
});

it('refuses a stale handed-off identity', function () {
    handoffSignIn($this, $this->platform);
    $this->travel(3)->minutes();

    $this->get($this->url('acme', 'outside/done'))->assertSee('handed off: nobody');
});
