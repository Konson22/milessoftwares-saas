<?php

namespace App\Console\Commands;

use App\Logbook\Backups;
use App\Logbook\Models\Backup;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

/**
 * Disaster recovery (ADR-0039 E2, RFP brief §30; procedure in
 * docs/runbooks/asset-backups.md): restores one backup into a
 * database connection that does not yet hold the organization's records,
 * such as a freshly migrated replacement server.
 */
class RestoreBackup extends Command
{
    protected $signature = 'logbook:restore-backup {backup : The backup id or reference} {--connection= : The database connection to restore into (default: the default one)} {--force : Do not ask}';

    protected $description = 'Restore an organization from one of its backups into an empty database';

    public function handle(): int
    {
        $key = (string) $this->argument('backup');
        // An id or a reference (BK-…); PostgreSQL refuses a reference compared with the uuid column.
        $backup = Backup::query()->withoutGlobalScopes()->where(Str::isUuid($key) ? 'id' : 'reference', $key)->first();
        if ($backup === null) {
            $this->error('No backup with this id or reference.');

            return self::FAILURE;
        }
        $connection = (string) ($this->option('connection') ?: config('database.default'));
        if (! $this->option('force') && ! $this->confirm("Restore {$backup->reference} of organization {$backup->organization_id} into connection {$connection}?")) {
            return self::FAILURE;
        }
        try {
            $counts = Backups::restoreInto($backup, $connection);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("Restored {$backup->reference}: ".array_sum($counts).' records in '.count($counts).' tables, and its documents.');

        return self::SUCCESS;
    }
}
