<?php

use App\Logbook\BookingReports;
use App\Logbook\Models as M;
use App\Logbook\ReportCenter;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Miles\PlatformClient\Tenancy\CurrentTenant;

/*
 * Every page of the app, opened by the workspace owner over each demo
 * seed, answers without a server error. Route parameters come from the
 * seeded records or the fixed values below.
 */

it('opens every page over the asset demo without a server error', function () {
    team();
    $this->artisan('assets:asset-demo', ['organization' => test()->platform()->organization('acme')['id'], '--slug' => 'acme'])->assertSuccessful();

    [$failures, $visited] = openEveryPage();

    expect($failures)->toBe([], 'Server errors:'.PHP_EOL.implode(PHP_EOL, $failures))->and($visited)->toBeGreaterThan(100);
});

it('opens every page over the logbook demo without a server error', function () {
    actingAsRole('assets_manager', name: 'Owner');
    $this->artisan('assets:demo-data', ['organization' => inTenant(fn () => app(CurrentTenant::class)->id()), '--days' => 3])->assertSuccessful();

    [$failures, $visited] = openEveryPage();

    expect($failures)->toBe([], 'Server errors:'.PHP_EOL.implode(PHP_EOL, $failures))->and($visited)->toBeGreaterThan(100);
});

// Route parameters are plain ids; the record each one names.
const MODELS = [
    'entry' => M\Entry::class, 'attachment' => M\Attachment::class, 'logbook' => M\Logbook::class, 'sheet' => M\LogSheet::class,
    'person' => M\Person::class, 'report' => M\ReportDefinition::class, 'investigation' => M\Investigation::class, 'task' => M\Task::class,
    'file' => M\WorkFile::class, 'exception' => M\LogException::class, 'maintenance' => M\Maintenance::class, 'backup' => M\Backup::class,
    'batch' => M\ImportBatch::class, 'branch' => M\Branch::class, 'handover' => M\AssetHandover::class, 'policy' => M\AssetPolicy::class,
    'verification' => M\Verification::class, 'rental' => M\RentalAgreement::class, 'notification' => M\Notification::class,
    'resource' => M\LogResource::class, 'id' => M\AssetRequest::class, 'track' => M\Track::class,
];

/**
 * Opens every GET page as the owner; a route whose record is not seeded is passed over.
 *
 * @return array{0: list<string>, 1: int}
 */
function openEveryPage(): array
{
    // Exports are rate limited per member; this walk would trip it.
    test()->withoutMiddleware([ThrottleRequests::class, ThrottleRequestsWithRedis::class]);
    test()->actingAsMember('acme', owner: true, user: test()->platformUser(['name' => 'Workspace Owner']));
    $fixed = ['format' => ['csv', 'pdf'], 'kind' => ['office', 'store'], 'page' => ['gps-devices'], 'section' => BookingReports::SECTIONS];
    $failures = [];
    $visited = 0;

    $routes = collect(Route::getRoutes()->getRoutes())->filter(fn (RoutingRoute $r) => in_array('GET', $r->methods(), true)
        && str_starts_with($r->uri(), 'assets/')
        && ! preg_match('#^assets/(api|platform|auth)/|/a/\{token\}|/photo$|/download$#', $r->uri()));

    foreach ($routes as $route) {
        $options = [[]];
        foreach ($route->parameterNames() as $name) {
            $values = $fixed[$name] ?? null;
            if ($name === 'report' && ! str_contains($route->uri(), 'saved/')) {
                $values = str_contains($route->uri(), 'center/') ? array_keys(ReportCenter::reports()) : ['assets', 'compliance', 'departments', 'sessions'];
            }
            if ($values === null && isset(MODELS[$name])) {
                $id = inTenant(fn () => (MODELS[$name])::query()->value('id'));
                $values = $id === null ? null : [(string) $id];
            }
            if ($values === null) {
                continue 2;
            }
            $options = collect($options)->flatMap(fn ($o) => array_map(fn ($v) => $o + [$name => $v], $values))->all();
        }

        foreach ($options as $params) {
            $path = preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => (string) $params[$m[1]], substr($route->uri(), strlen('assets/')));
            $visited++;
            $response = test()->get(p($path));
            if ($response->getStatusCode() >= 500) {
                $failures[] = "{$path}: ".$response->getStatusCode().' '.mb_substr((string) ($response->exception?->getMessage() ?? ''), 0, 400);
            }
        }
    }

    return [$failures, $visited];
}
