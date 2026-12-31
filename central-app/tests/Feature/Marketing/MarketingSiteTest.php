<?php

use App\Modules\Applications\Catalog\CatalogImporter;
use App\Modules\Applications\Models\Application;
use App\Modules\Marketing\Models\ContactMessage;
use App\Modules\Marketing\Models\DemoRequest;
use App\Modules\Marketing\Notifications\LeadReceived;
use App\Modules\Marketing\Support\SpamGuard;
use App\Modules\Subscriptions\Models\Plan;
use App\Support\Hosts\PlatformHosts;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Tests\Support\AdminFixtures;

uses(AdminFixtures::class);

beforeEach(function () {
    Notification::fake();
    config(['platform.marketing.support_email' => 'support@milesoftwares.test']);

    $this->retail = Application::query()->forceCreate([
        'code' => 'retail', 'name' => 'Retail', 'category' => 'operations', 'kind' => 'standalone', 'status' => 'available',
        'description' => 'Point of sale and stock.', 'sort_order' => 1,
        'capabilities' => ['marketing' => ['tagline' => 'Sell more, count less.', 'features' => ['Multi-branch stock', 'Offline tills']]],
    ]);
    Application::query()->forceCreate(['code' => 'school', 'name' => 'School', 'category' => 'education', 'kind' => 'standalone', 'status' => 'planned', 'sort_order' => 2]);
    Application::query()->forceCreate(['code' => 'legacy', 'name' => 'Legacy', 'category' => 'operations', 'kind' => 'standalone', 'status' => 'retired']);
    Application::query()->forceCreate(['code' => 'platform', 'name' => 'Platform', 'category' => 'platform', 'kind' => 'platform', 'status' => 'available']);

    $public = Plan::query()->forceCreate(['code' => 'retail-std', 'name' => 'Retail Standard', 'billing_interval' => 'monthly', 'price_minor' => 2500, 'currency' => 'USD', 'trial_days' => 14, 'is_public' => true, 'status' => 'active']);
    $public->applications()->attach($this->retail->id);
    $private = Plan::query()->forceCreate(['code' => 'retail-ent', 'name' => 'Retail Enterprise', 'billing_interval' => 'custom', 'price_minor' => 0, 'currency' => 'USD', 'is_public' => false, 'status' => 'active']);
    $private->applications()->attach($this->retail->id);
    $draft = Plan::query()->forceCreate(['code' => 'retail-new', 'name' => 'Retail Next', 'billing_interval' => 'monthly', 'price_minor' => 100, 'currency' => 'USD', 'is_public' => true, 'status' => 'draft']);
    $draft->applications()->attach($this->retail->id);
});

function site(string $path = ''): string
{
    return PlatformHosts::url(PlatformHosts::root(), $path);
}

/**
 * A human-looking submission: the form was rendered a few seconds ago.
 *
 * @param  array<string, string>  $overrides
 * @return array<string, string>
 */
function humanSubmission(array $overrides = []): array
{
    $token = SpamGuard::issueToken();
    test()->travel(5)->seconds();

    return array_merge([
        'name' => 'Amina Deng',
        'email' => 'Amina@Example.test',
        'company' => 'Manggala Trading',
        'message' => 'We have three branches and want to see stock transfers.',
        SpamGuard::TOKEN_FIELD => $token,
        SpamGuard::HONEYPOT_FIELD => '',
    ], $overrides);
}

it('lists released and upcoming products from the registry', function () {
    $this->get(site())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('public/home')
            ->where('canonical', site())
            ->where('products', fn ($products) => collect($products)->pluck('code')->all() === ['retail', 'school'])
            ->where('products.0.tagline', 'Sell more, count less.'));
});

it('always shows the public site in the light theme', function () {
    $this->withUnencryptedCookie('appearance', 'dark')->get(site())
        ->assertOk()
        ->assertSee('data-forced-appearance="light"', false)
        ->assertDontSee('class="dark"', false);

    $this->withUnencryptedCookie('appearance', 'dark')->get(PlatformHosts::url(PlatformHosts::auth(), 'login'))
        ->assertSee('class="dark"', false)
        ->assertDontSee('data-forced-appearance', false);
});

it('sends a product with a catalog page there, one URL per page', function () {
    // Retail's registry application is described on the Retail ERP page.
    $this->get(site('products/retail'))->assertRedirect(site('erp/retail'))->assertStatus(301);
});

it('shows a product page with only its public active plans', function () {
    // An application with no catalog page keeps its own.
    $this->retail->forceFill(['code' => 'laundry'])->save();

    $this->get(site('products/laundry'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('public/product')
            ->where('product.features', ['Multi-branch stock', 'Offline tills'])
            ->has('plans', 1)
            ->where('plans.0.name', 'Retail Standard')
            ->where('plans.0.price', 'USD 25.00'));
});

it('has no public page for the platform, retired or unknown applications', function (string $code) {
    $this->get(site("products/{$code}"))->assertNotFound();
})->with(['platform', 'legacy', 'nothing']);

it('prices only public active plans', function () {
    $this->get(site('pricing'))->assertInertia(fn (AssertableInertia $page) => $page
        ->has('plans', 1)
        ->where('plans.0.code', 'retail-std'));
});

it('publishes a sitemap and robots rules', function () {
    $this->get(site('sitemap.xml'))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/xml')
        ->assertSee(site('erp/retail'), false)
        ->assertDontSee(site('products/retail'), false)
        ->assertSee(site('start'), false)
        ->assertDontSee(site('demo'), false)
        ->assertSee(site('pricing'), false)
        ->assertDontSee('products/platform', false);

    $this->get(site('robots.txt'))->assertOk()->assertSee('Sitemap: '.site('sitemap.xml'), false);
    $this->get(PlatformHosts::url(PlatformHosts::app(), 'robots.txt'))->assertSee('Disallow: /', false);
    $this->get(PlatformHosts::url(PlatformHosts::admin(), 'robots.txt'))->assertSee('Disallow: /', false);
});

it('offers a free trial of released and beta applications only', function () {
    config(['platform.marketing.trial_days' => 60]);

    $this->get(site('start'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('public/start')
            ->where('trialDays', 60)
            ->where('selected', null)
            ->where('products', fn ($products) => collect($products)->pluck('code')->all() === ['retail']));

    $this->get(site('start?app=retail'))->assertInertia(fn (AssertableInertia $page) => $page->where('selected', 'retail'));
    $this->get(site('start?app=school'))->assertInertia(fn (AssertableInertia $page) => $page->where('selected', null));
});

it('sends old demo links to the free trial', function () {
    $this->get(site('demo'))->assertRedirect(site('start'))->assertStatus(301);
    $this->post(site('demo'), humanSubmission())->assertMethodNotAllowed();

    expect(DemoRequest::query()->count())->toBe(0);
});

it('stores a contact message and emails it to support', function () {
    $this->post(site('contact'), humanSubmission(['subject' => 'Partnership']))->assertRedirect(site('thanks'));

    $lead = ContactMessage::query()->sole();
    expect($lead->subject)->toBe('Partnership')
        ->and($lead->status)->toBe('new')
        ->and($lead->email)->toBe('amina@example.test');

    Notification::assertSentTo(new AnonymousNotifiable, LeadReceived::class, fn (LeadReceived $mail, $channels, $notifiable) => $notifiable->routes['mail'] === 'support@milesoftwares.test' && $mail->leadId === $lead->id);
});

it('puts the message in the email and replies to the visitor', function () {
    $mail = (new LeadReceived('contact message', 'lead-1', 'Amina', 'amina@example.test', 'Amina Pharmacy', null, 'Partnership', "Hello,\n\nwe would like to talk."))
        ->toMail(new AnonymousNotifiable);

    expect($mail->subject)->toBe('Partnership · Amina')
        ->and($mail->replyTo)->toBe([['amina@example.test', 'Amina']])
        ->and($mail->introLines)->toContain('Subject: Partnership')
        ->and((string) $mail->render())->toContain('we would like to talk.');
});

it('shows a visitor\'s links in the support email as plain text, not clickable', function () {
    $mail = (new LeadReceived('contact message', 'lead-1', 'Amina', 'amina@example.test', null, null, null, "win at [click](https://evil.example/x) or https://bare.example\n<b>bold</b>"))
        ->toMail(new AnonymousNotifiable);
    $html = (string) $mail->render();

    expect($html)->not->toContain('href="https://evil.example')
        ->and($html)->not->toContain('href="https://bare.example')
        ->and($html)->toContain('https://bare.example')
        ->and($html)->not->toContain('<b>bold</b>');
});

it('retries mail that a server refuses for now, with growing waits', function () {
    $mail = new LeadReceived('contact message', 'lead-1', 'Amina', 'amina@example.test', null);

    expect($mail->tries)->toBe(5)->and($mail->backoff)->toBe([60, 300, 900, 3600]);
});

it('limits the mail-sending sign-up and reset routes', function (string $route, array $input) {
    foreach (range(1, 3) as $ignored) {
        $this->post(route($route), $input)->assertStatus(302);
    }

    $this->post(route($route), $input)->assertStatus(429);
})->with([
    'password reset' => ['password.email', ['email' => 'victim@example.test']],
]);

it('does not email the visitor back', function () {
    $this->post(site('contact'), humanSubmission(['subject' => 'Partnership']))->assertRedirect(site('thanks'));

    Notification::assertCount(1);
});

it('quietly files bot submissions as spam', function (Closure $tamper) {
    $response = $this->post(site('contact'), $tamper(humanSubmission()));

    $response->assertRedirect(site('thanks'));
    expect(ContactMessage::query()->sole()->status)->toBe('spam');
    Notification::assertNothingSent();
})->with([
    'honeypot filled' => [fn (array $input) => [...$input, SpamGuard::HONEYPOT_FIELD => 'https://spam.example']],
    'forged token' => [fn (array $input) => [...$input, SpamGuard::TOKEN_FIELD => 'not-a-real-token']],
    'link in the subject' => [fn (array $input) => [...$input, 'subject' => 'Win a prize https://share.google/x']],
    'link in the name' => [fn (array $input) => [...$input, 'name' => 'www.spam.example']],
    'too many links' => [fn (array $input) => [...$input, 'message' => 'http://a.test http://b.test http://c.test http://d.test']],
]);

it('treats instant submissions as automated', function () {
    $this->post(site('contact'), [
        'name' => 'Bot', 'email' => 'bot@example.test', SpamGuard::TOKEN_FIELD => SpamGuard::issueToken(),
    ])->assertRedirect(site('thanks'));

    expect(ContactMessage::query()->sole()->status)->toBe('spam');
    Notification::assertNothingSent();
});

it('treats day-old forms as automated', function () {
    $input = humanSubmission();
    $this->travel(2)->days();

    $this->post(site('contact'), $input);

    expect(ContactMessage::query()->sole()->status)->toBe('spam');
});

it('validates genuine submissions', function () {
    $this->post(site('contact'), humanSubmission(['email' => 'not-an-email', 'name' => '']))
        ->assertSessionHasErrors(['email', 'name']);

    expect(ContactMessage::query()->count())->toBe(0);
});

it('rate limits each address', function () {

    foreach (range(1, 5) as $i) {
        $this->post(site('contact'), humanSubmission(['email' => "person{$i}@example.test"]))->assertRedirect();
    }

    $this->post(site('contact'), humanSubmission())->assertStatus(429);
    expect(ContactMessage::query()->count())->toBe(5);
});

it('shows leads to sales staff only', function () {
    $this->post(site('contact'), humanSubmission());

    $this->actingAs($this->staffWith(['sales'])->user)
        ->get($this->adminUrl('/leads'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->has('contactMessages', 1));

    $this->actingAs($this->staffWith(['support_agent'])->user)->get($this->adminUrl('/leads'))->assertForbidden();
});

it('lets sales move a lead along or restore false spam', function () {
    $this->post(site('contact'), [...humanSubmission(), SpamGuard::HONEYPOT_FIELD => 'x']);
    $lead = ContactMessage::query()->sole();

    $this->actingAs($this->staffWith(['sales'])->user)
        ->put($this->adminUrl("/leads/contact/{$lead->id}"), ['status' => 'new'])
        ->assertRedirect();

    expect($lead->refresh()->status)->toBe('new');
});

it('publishes marketing copy edited in the registry', function () {
    $this->actingAs($this->staffWith(['catalog_admin'])->user)
        ->put($this->adminUrl("/applications/{$this->retail->id}"), [
            'name' => 'Retail',
            'status' => 'available',
            'sort_order' => 1,
            'tagline' => 'Every branch, one stock count.',
            'features' => "Stock transfers\n\n  Daily cash-up  \nLoyalty points",
        ])
        ->assertSessionHasNoErrors();

    $this->get(site())->assertInertia(fn (AssertableInertia $page) => $page
        ->where('products.0.tagline', 'Every branch, one stock count.')
        ->where('products.0.features', ['Stock transfers', 'Daily cash-up', 'Loyalty points']));
});

it('serves the products, platform, coming-soon, about, services and legal pages', function (string $path, string $component) {
    $this->get(site($path))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component($component)
            ->where('canonical', site($path)));
})->with([
    ['products', 'public/products'],
    ['platform', 'public/platform'],
    ['coming-soon', 'public/coming-soon'],
    ['about', 'public/about'],
    ['services', 'public/services'],
    ['privacy', 'public/privacy'],
    ['privacy/mataem-plus', 'public/privacy-mataem-plus'],
    ['privacy/miles-pharmacy', 'public/privacy-miles-pharmacy'],
    ['privacy/miles-logbook', 'public/privacy-miles-logbook'],
    ['terms', 'public/terms'],
]);

describe('desktop downloads', function () {
    beforeEach(function () {
        $this->downloads = storage_path('framework/testing/downloads');
        @mkdir($this->downloads, 0777, true);
        $this->files = ['Miles Pharmacy Setup 1.1.0.exe', 'Miles Pharmacy Setup 1.0.0.exe', 'Miles Retail 1.0.0.apk'];
        foreach ($this->files as $file) {
            file_put_contents("{$this->downloads}/{$file}", 'MZ installer');
        }
        config(['platform.downloads.path' => $this->downloads]);
    });

    afterEach(function () {
        foreach ($this->files as $file) {
            @unlink("{$this->downloads}/{$file}");
        }
    });

    it('lists every app, with a download only for the installers on the server', function () {
        $this->get(site('downloads'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('public/downloads')
                ->where('canonical', site('downloads'))
                ->has('apps', 5)
                ->where('apps.0.code', 'pharmacy')
                ->where('apps.0.platform', 'windows')
                ->where('apps.0.url', site('download/pharmacy'))
                ->where('apps.0.size', 12)
                ->where('apps.1.url', null)
                ->where('apps.3.code', 'retail-android')
                ->where('apps.3.platform', 'android')
                ->where('apps.3.url', site('download/retail-android'))
                ->where('apps.2.url', null));
    });

    it('lists the release notes, with older versions still on the server', function () {
        $this->get(site('downloads'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('apps.0.releases.0.version', '1.1.0')
            ->where('apps.0.releases.0.url', null)
            ->where('apps.0.releases.1.version', '1.0.0')
            ->where('apps.0.releases.1.url', site('download/pharmacy/1.0.0'))
            ->has('apps.0.releases.1.changes'));
    });

    it('sends the installer under its own name', function (string $path, string $file, string $type) {
        $response = $this->get(site($path))->assertOk();

        expect($response->headers->get('Content-Disposition'))->toContain($file)
            ->and($response->headers->get('Content-Type'))->toBe($type);
    })->with([
        ['download/pharmacy', 'Miles Pharmacy Setup 1.1.0.exe', 'application/vnd.microsoft.portable-executable'],
        ['download/pharmacy/1.1.0', 'Miles Pharmacy Setup 1.1.0.exe', 'application/vnd.microsoft.portable-executable'],
        ['download/pharmacy/1.0.0', 'Miles Pharmacy Setup 1.0.0.exe', 'application/vnd.microsoft.portable-executable'],
        ['download/retail-android', 'Miles Retail 1.0.0.apk', 'application/vnd.android.package-archive'],
    ]);

    it('has no download for an installer that is not there or an unknown app', function (string $path) {
        $this->get(site($path))->assertNotFound();
    })->with(['download/restaurant', 'download/nothing', 'download/pharmacy/0.9.0', 'download/pharmacy-android']);
});

it('moves the old industries and solutions pages to the products page', function (string $path) {
    $this->get(site($path))->assertMovedPermanently()->assertRedirect(site('products'));
})->with(['industries', 'solutions']);

it('lists every product of the brief on the products page', function () {
    $this->get(site('products'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('catalog', function ($catalog) {
            $slugs = fn (string $category) => collect($catalog)->where('category', $category)->pluck('slug')->values()->all();

            return $slugs('erp') === ['pharmacy', 'retail', 'restaurant', 'school', 'ngo', 'logistics']
                && $slugs('application') === ['finance', 'petrol', 'projects', 'monitoring-evaluation', 'hr', 'payroll', 'procurement', 'assets', 'logbook', 'inventory', 'crm', 'booking'];
        }));
});

it('moves the old category pages to their section of the products page', function (string $path, string $section) {
    $this->get(site($path))->assertMovedPermanently()->assertRedirect(site('products').'#'.$section);
})->with([
    ['erp', 'erp'],
    ['apps', 'apps'],
]);

it('says how every catalog product runs and is licensed', function () {
    $platforms = ['web', 'desktop', 'android', 'ios'];
    $connectivity = ['online', 'offline_sync', 'offline'];
    $licensing = ['subscription', 'one_time', 'quotation'];

    $this->get(site('pricing'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('catalog', fn ($catalog) => collect($catalog)->every(fn ($entry) => $entry['offering']['platforms'] !== []
            && array_diff($entry['offering']['platforms'], $platforms) === []
            && array_diff($entry['offering']['connectivity'], $connectivity) === []
            && array_diff($entry['offering']['licensing'], $licensing) === []
            && is_array($entry['offering']['desktop'])
            && is_array($entry['offering']['mobile']))));
});

it('shows the restaurant ERP as coming soon until the registry releases it', function () {
    $this->get(site('erp/restaurant'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('public/restaurant')
        ->where('product.status', 'coming_soon')
        ->where('product.trial', null)
        ->where('plans', []));
});

it('shows Booking as early access with a free trial once its catalog is registered', function () {
    $catalog = json_decode((string) file_get_contents(dirname(base_path()).'/booking-app/platform/catalog.json'), true, flags: JSON_THROW_ON_ERROR);
    app(CatalogImporter::class)->import($catalog);

    expect(Application::query()->where('code', 'booking')->value('trial_enabled'))->toBeTrue();

    $this->get(site('apps/booking'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('product.name', 'Meeting Hall Booking')
        ->where('product.status', 'early_access')
        ->where('product.trial', 'booking'));
});

it('shows only unreleased catalog products on the coming-soon page', function () {
    $this->get(site('coming-soon'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('catalog', fn ($catalog) => collect($catalog)->every(fn ($entry) => $entry['status'] === 'coming_soon' && $entry['trial'] === null)
            && collect($catalog)->pluck('slug')->contains('logistics')));
});

it('gives Pharmacy ERP its own page, with its catalog words and plans', function () {
    $this->get(site('erp/pharmacy'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('public/pharmacy')
        ->where('product.name', 'Pharmacy ERP')
        ->has('plans')
        ->where('canonical', site('erp/pharmacy')));

    // The other ERPs keep the shared page.
    $this->get(site('erp/retail'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('public/landing'));
});

it('links Finance to the apps it connects with, by their own name, icon and page', function () {
    $this->get(site('apps/finance'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('public/finance')
        ->where('product.connections.links.0.slug', 'pharmacy')
        ->where('product.connections.links.0.name', 'Pharmacy ERP')
        ->where('product.connections.links.0.icon', 'pill')
        ->where('product.connections.links.0.url', '/erp/pharmacy')
        ->where('product.connections.links.6.url', '/apps/projects'));
});

it('gives each catalog product its own page, and 404s anything else', function () {
    $this->get(site('apps/finance'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('public/finance')
        ->where('product.name', 'Finance & Accounting')
        ->where('canonical', site('apps/finance')));

    $this->get(site('apps/projects'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('public/landing')
        ->where('product.name', 'Project Management')
        ->where('product.status', 'coming_soon')
        ->where('canonical', site('apps/projects')));

    $this->get(site('apps/nothing'))->assertNotFound();
    $this->get(site('erp/finance'))->assertNotFound();
});

it('lists the new pages in the sitemap', function () {
    $this->get(site('sitemap.xml'))
        ->assertSee(site('products'), false)
        ->assertSee(site('erp/pharmacy'), false)
        ->assertSee(site('apps/assets'), false)
        ->assertSee(site('platform'), false)
        ->assertSee(site('coming-soon'), false)
        ->assertSee(site('about'), false)
        ->assertSee(site('services'), false)
        ->assertSee(site('privacy'), false)
        ->assertSee(site('terms'), false)
        ->assertDontSee(site('solutions'), false)
        ->assertDontSee(site('industries'), false);
});

it('fills in the contact subject from the link, trimmed and capped', function () {
    $this->get(site('contact?subject=Waitlist:%20School'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('subject', 'Waitlist: School'));

    $this->get(site('contact?subject='.str_repeat('a', 300)))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('subject', str_repeat('a', 120)));

    $this->get(site('contact'))->assertInertia(fn (AssertableInertia $page) => $page->where('subject', null));
});
