<?php

namespace App\Console\Commands;

use App\Models\Shift;
use App\Models\User;
use App\Models\Workspace;
use App\Petrol\MeteredSales;
use Illuminate\Console\Command;
use Miles\PlatformClient\Api\Organization;
use Miles\PlatformClient\Tenancy\CurrentTenant;

/**
 * Audit 2026-12-07, G9: bills-only shifts approved before metered sales
 * existed never took their cash-sold litres out of stock or into revenue.
 * Lists them (default) or posts them (--apply). Only shifts from --since,
 * the date the station started working bills-only, and only intervals with
 * nothing metered yet. Run without --apply first and read the list.
 */
class MeteredBackfill extends Command
{
    protected $signature = 'petrol:metered-backfill
        {--since= : First business date to look at (YYYY-MM-DD), the day bills-only began}
        {--org= : One organisation id only}
        {--apply : Post the metered sales; without it nothing is written}';

    protected $description = 'Post missing metered sales for approved bills-only shifts (dry run unless --apply)';

    public function handle(MeteredSales $metered, CurrentTenant $tenant): int
    {
        $since = (string) $this->option('since');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $since) !== 1) {
            $this->components->error('Give --since=YYYY-MM-DD: the first day the stations worked bills-only.');

            return self::INVALID;
        }
        $apply = (bool) $this->option('apply');
        $count = 0;
        $workspaces = Workspace::acrossTenants()
            ->when($this->option('org'), fn ($query, $org) => $query->where('organization_id', $org))
            ->get(['organization_id', 'display_name', 'currency', 'timezone']);
        foreach ($workspaces as $workspace) {
            $count += $tenant->run(Organization::fromArray([
                'id' => $workspace->organization_id,
                'slug' => (string) $workspace->organization_id,
                'display_name' => $workspace->display_name,
                'status' => 'active',
                'default_currency' => $workspace->currency,
                'timezone' => $workspace->timezone,
            ]), function () use ($metered, $since, $apply, $workspace) {
                $found = 0;
                $shifts = Shift::query()->where('status', Shift::APPROVED)->whereDate('business_date', '>=', $since)->orderBy('business_date')->get();
                foreach ($shifts as $shift) {
                    $by = User::query()->find($shift->approved_by ?? $shift->opened_by);
                    if ($by === null) {
                        $this->components->warn($shift->number.': no user to record it as, skipped.');

                        continue;
                    }
                    foreach ($metered->backfill($shift, $by, $apply) as $row) {
                        $found++;
                        $this->line(sprintf('%s  %s  %s  %s L  %s %s', $workspace->display_name, $shift->business_date->toDateString(), $shift->number, $row['litres'], $row['currency'], number_format($row['minor'] / 100, 2)));
                    }
                }

                return $found;
            });
        }

        $this->components->info($count === 0
            ? 'Nothing to back-fill.'
            : $count.' metered sale'.($count === 1 ? '' : 's').($apply ? ' posted.' : ' would be posted. Run again with --apply to post them.'));

        return self::SUCCESS;
    }
}
