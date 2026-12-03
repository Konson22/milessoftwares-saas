<?php

use App\Logbook\Models\AssetMovement;
use App\Logbook\Models\AssetTransfer;
use App\Logbook\Models\Branch;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\ResourceAssignment;
use App\Logbook\Models\Verification;
use Illuminate\Support\Facades\Artisan;

/*
 * The sales demonstration (logbook:asset-demo): it seeds a fresh workspace
 * through the app's own services, refuses one that already has assets, and
 * a dry run leaves nothing behind.
 */

beforeEach(function () {
    $this->team = team();
    $this->org = test()->platform()->organization('acme')['id'];
});

it('dry-runs, then seeds a demonstration workspace once', function () {
    $code = Artisan::call('logbook:asset-demo', ['organization' => $this->org, '--slug' => 'acme', '--dry-run' => true]);
    expect($code)->toBe(0, Artisan::output());
    expect(inTenant(fn () => LogResource::query()->count()))->toBe(0);

    $this->artisan('logbook:asset-demo', ['organization' => $this->org, '--slug' => 'acme'])->assertSuccessful();
    inTenant(function () {
        expect(Branch::query()->count())->toBe(3)
            ->and(LogResource::query()->where('kind', 'asset')->count())->toBe(38)
            ->and(ResourceAssignment::query()->where('role', 'custodian')->where('assignment_type', 'office')->count())->toBe(15)
            ->and(ResourceAssignment::query()->where('role', 'custodian')->where('assignment_type', 'staff')->whereNull('ends_on')->count())->toBe(13)
            ->and(AssetTransfer::query()->pluck('status')->sort()->values()->all())->toBe(['completed', 'in_transit', 'requested'])
            ->and(AssetMovement::query()->where('path', 'store_to_staff')->exists())->toBeFalse()
            ->and(Verification::query()->count())->toBe(1);
    });

    $this->artisan('logbook:asset-demo', ['organization' => $this->org, '--slug' => 'acme'])->assertFailed();
});
