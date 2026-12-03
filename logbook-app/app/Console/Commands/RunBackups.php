<?php

namespace App\Console\Commands;

use App\Logbook\Backups;
use App\Logbook\Notifications;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Console\Command;
use Miles\PlatformClient\Api\NotVisible;
use Miles\PlatformClient\Api\PlatformApi;
use Miles\PlatformClient\Api\PlatformUnavailable;
use Miles\PlatformClient\Tenancy\CurrentTenant;

/**
 * The scheduled backups (ADR-0039 E2, RFP brief §30): one encrypted backup
 * per organization, old ones pruned by the retention settings, managers
 * told when one fails. Exits non-zero when any failed, for the scheduler's
 * own monitoring.
 */
class RunBackups extends Command
{
    protected $signature = 'logbook:backups {--workspace= : One organization id only} {--verify : Also prove each new backup restores}';

    protected $description = 'Back up every organization, prune old backups, report failures';

    public function handle(PlatformApi $platform, CurrentTenant $tenant): int
    {
        if (! config('logbook.backups.enabled') && $this->option('workspace') === null) {
            $this->info('Scheduled backups are off (LOGBOOK_BACKUPS=false).');

            return self::SUCCESS;
        }
        $ids = Workspace::query()->withoutGlobalScopes()->select('organization_id')
            ->union(WorkspaceMember::query()->withoutGlobalScopes()->select('organization_id'))
            ->pluck('organization_id')->unique()
            ->when($this->option('workspace'), fn ($c, $id) => $c->filter(fn ($org) => $org === $id))
            ->values();

        $failed = 0;
        foreach ($ids as $organizationId) {
            try {
                $organization = $platform->organization((string) $organizationId);
            } catch (NotVisible) {
                continue;
            } catch (PlatformUnavailable $e) {
                // Backups do not need Central: the organization's own records are enough.
                $this->warn("Central unavailable for {$organizationId}; backing up anyway: {$e->getMessage()}");
                $organization = null;
            }
            $run = function () use ($organizationId, &$failed) {
                $backup = Backups::create((string) $organizationId, null, 'scheduled');
                if ($backup->status === 'succeeded' && $this->option('verify')) {
                    $backup = Backups::verify($backup);
                }
                $pruned = Backups::prune((string) $organizationId);
                $ok = $backup->status === 'succeeded' && $backup->verification !== 'failed';
                if (! $ok) {
                    $failed++;
                    foreach (Notifications::holders('logbook.manage') as $userId) {
                        Notifications::tell((string) $userId, [
                            'category' => 'asset', 'event' => 'backup.failed',
                            'title' => "Backup {$backup->reference} failed",
                            'body' => $backup->error ?? implode(' ', $backup->verification_details['problems'] ?? []),
                            'subject_type' => 'backup', 'subject_id' => $backup->id, 'link' => 'backups', 'dedupe' => "backup:{$backup->id}",
                        ]);
                    }
                }
                $this->line("{$organizationId}: {$backup->reference} {$backup->status}".($backup->verification !== null ? ", restore {$backup->verification}" : '').", {$pruned} pruned");
            };
            if ($organization !== null) {
                $tenant->run($organization, $run);
            } else {
                $this->error("{$organizationId}: skipped, the organization could not be loaded.");
                $failed++;
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
