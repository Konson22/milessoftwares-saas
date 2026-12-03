<?php

namespace App\Logbook;

use App\Logbook\Models\Backup;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * An organization's backups (ADR-0039 E2, RFP brief §30).
 *
 * A backup is one AES-256 encrypted ZIP: every table that holds the
 * organization's records (one JSON object per line), the users those
 * records name, every document it stored, and a manifest with row counts,
 * record ids and SHA-256 checksums. verify() restores it into an isolated
 * SQLite database built from the app's own migrations and compares
 * everything, timing the restore; restoreInto() is the same restore aimed
 * at a database an operator names (disaster recovery), never one that
 * already holds the organization's records.
 */
final class Backups
{
    public const FORMAT = 1;

    /** Tables never backed up: Central plumbing, phone push tokens (secrets, re-registered), the backups themselves. */
    private const SKIP = ['platform_outbox', 'platform_provisioned_tenants', 'platform_webhook_events', 'log_push_devices', 'log_backups'];

    /**
     * The organization's tables, in an order that inserts parents first.
     *
     * @return list<string>
     */
    public static function tables(?string $connection = null): array
    {
        $schema = Schema::connection($connection);
        $tables = collect($schema->getTables())->pluck('name')
            ->filter(fn ($t) => ! in_array($t, self::SKIP, true) && $schema->hasColumn($t, 'organization_id'))
            ->sort()->values()->all();
        // Parents first: workspaces and members, then the rest (foreign keys are off during a restore anyway).
        usort($tables, fn ($a, $b) => [self::rank($a), $a] <=> [self::rank($b), $b]);

        return $tables;
    }

    public static function create(string $organizationId, ?User $by, string $trigger = 'manual'): Backup
    {
        $disk = (string) config('logbook.backups.disk', 'local');
        // Run inside the organization's tenant context: the record is stamped with it.
        $backup = Backup::query()->create([
            'reference' => self::reference($organizationId), 'trigger' => $trigger,
            'status' => 'running', 'disk' => $disk, 'started_at' => now(), 'created_by' => $by?->id,
        ]);
        $work = self::tempDir();
        try {
            $zipPath = $work.'/backup.zip';
            $zip = new ZipArchive;
            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('The archive could not be created.');
            }
            $manifest = ['format' => self::FORMAT, 'organization_id' => $organizationId, 'reference' => $backup->reference,
                'created_at' => now()->toIso8601String(), 'app' => config('app.name'), 'tables' => [], 'files' => []];
            $userIds = [];
            foreach (self::tables() as $table) {
                $file = $work.'/'.$table.'.jsonl';
                $out = fopen($file, 'w');
                assert($out !== false);
                $ids = [];
                $count = 0;
                $key = Schema::hasColumn($table, 'id') ? 'id' : null;
                $query = DB::table($table)->where('organization_id', $organizationId);
                foreach ($key !== null ? $query->orderBy($key)->lazyById(500, $key) : $query->orderBy('organization_id')->lazy(500) as $row) {
                    $row = (array) $row;
                    fwrite($out, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
                    $count++;
                    if ($key !== null) {
                        $ids[] = (string) $row[$key];
                    }
                    foreach (['user_id', 'created_by', 'updated_by', 'uploaded_by', 'decided_by', 'executed_by', 'requested_by'] as $column) {
                        if (isset($row[$column]) && is_string($row[$column])) {
                            $userIds[$row[$column]] = true;
                        }
                    }
                }
                fclose($out);
                self::add($zip, $file, "tables/{$table}.jsonl");
                $manifest['tables'][$table] = ['rows' => $count, 'sha256' => hash_file('sha256', $file), 'ids' => $ids === [] ? null : hash('sha256', implode(',', $ids))];
            }
            // The users the records name, so a restore into an empty database is complete.
            $users = $work.'/users.jsonl';
            $out = fopen($users, 'w');
            assert($out !== false);
            foreach (array_chunk(array_keys($userIds), 500) as $chunk) {
                foreach (DB::table('users')->whereIn('id', $chunk)->get(['id', 'name', 'email', 'created_at', 'updated_at']) as $u) {
                    fwrite($out, json_encode((array) $u, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
                }
            }
            fclose($out);
            self::add($zip, $users, 'users.jsonl');
            $manifest['users_sha256'] = hash_file('sha256', $users);
            // Every document the organization stored.
            $files = Storage::disk(Attachments::DISK);
            foreach ($files->allFiles("logbook/{$organizationId}") as $path) {
                $local = $files->path($path);
                self::add($zip, $local, 'files/'.$path);
                $manifest['files'][$path] = hash_file('sha256', $local);
            }
            $zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $zip->setEncryptionName('manifest.json', ZipArchive::EM_AES_256, self::key());
            if (! $zip->close()) {
                throw new RuntimeException('The archive could not be written.');
            }
            $target = "logbook-backups/{$organizationId}/{$backup->reference}.zip";
            $stream = fopen($zipPath, 'r');
            assert($stream !== false);
            try {
                Storage::disk($disk)->put($target, $stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
            $backup->forceFill([
                'status' => 'succeeded', 'path' => $target, 'size' => filesize($zipPath), 'sha256' => hash_file('sha256', $zipPath),
                'counts' => array_map(fn ($t) => $t['rows'], $manifest['tables']), 'files' => count($manifest['files']), 'finished_at' => now(),
            ])->save();
        } catch (Throwable $e) {
            $backup->forceFill(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 2000), 'finished_at' => now()])->save();
        } finally {
            self::removeDir($work);
        }

        return $backup;
    }

    /**
     * The restoration test (brief §30): the archive restored into an
     * isolated SQLite database made by the app's migrations, then every
     * table's rows and ids, every document's checksum and every document a
     * record points to, compared with the manifest.
     */
    public static function verify(Backup $backup): Backup
    {
        $started = microtime(true);
        $work = self::tempDir();
        $details = ['tables' => [], 'problems' => []];
        try {
            $manifest = self::open($backup, $work);
            $database = $work.'/restore.sqlite';
            touch($database);
            $connection = 'logbook_restore_'.Str::lower(Str::random(8));
            config(["database.connections.{$connection}" => ['driver' => 'sqlite', 'database' => $database, 'prefix' => '', 'foreign_key_constraints' => false]]);
            try {
                // The live default connection may hold an open transaction; the migrator switches to the isolated one.
                Artisan::call('migrate', ['--database' => $connection, '--force' => true]);
                self::load($manifest, $work, $connection, $backup->organization_id);
                foreach ($manifest['tables'] as $table => $expected) {
                    $table = (string) $table;
                    if (! Schema::connection($connection)->hasTable($table)) {
                        $details['problems'][] = "Table {$table} does not exist in this version.";

                        continue;
                    }
                    $rows = DB::connection($connection)->table($table)->where('organization_id', $backup->organization_id);
                    $count = $rows->count();
                    $ids = Schema::connection($connection)->hasColumn($table, 'id')
                        ? hash('sha256', implode(',', (clone $rows)->orderBy('id')->pluck('id')->map(fn ($id) => (string) $id)->all())) : null;
                    $ok = $count === $expected['rows'] && ($expected['ids'] === null || $count === 0 || $ids === $expected['ids']);
                    $details['tables'][$table] = ['expected' => $expected['rows'], 'restored' => $count, 'ok' => $ok];
                    if (! $ok) {
                        $details['problems'][] = "{$table}: {$count} rows restored of {$expected['rows']}.";
                    }
                }
                // Every document a record points to is in the archive, intact.
                foreach (self::referencedFiles($connection, $backup->organization_id) as $path) {
                    if (! isset($manifest['files'][$path])) {
                        $details['problems'][] = "Document missing from the backup: {$path}.";
                    }
                }
            } finally {
                DB::purge($connection);
                config(["database.connections.{$connection}" => null]);
            }
            foreach ($manifest['files'] as $path => $sha) {
                $file = $work.'/files/'.$path;
                if (! is_file($file) || hash_file('sha256', $file) !== $sha) {
                    $details['problems'][] = "Document damaged in the backup: {$path}.";
                }
            }
            $details['files'] = count($manifest['files']);
        } catch (Throwable $e) {
            $details['problems'][] = $e->getMessage();
        } finally {
            self::removeDir($work);
        }
        $seconds = (int) ceil(microtime(true) - $started);
        $backup->forceFill([
            'verification' => $details['problems'] === [] ? 'passed' : 'failed', 'verification_details' => $details,
            'verified_at' => now(), 'restore_seconds' => $seconds,
        ])->save();

        return $backup;
    }

    /**
     * Disaster recovery: the backup restored into the named connection,
     * which must not already hold this organization's records.
     *
     * @return array<string, int> table => rows restored
     */
    public static function restoreInto(Backup $backup, string $connection): array
    {
        if (DB::connection($connection)->table('log_resources')->where('organization_id', $backup->organization_id)->exists()
            || DB::connection($connection)->table('log_entries')->where('organization_id', $backup->organization_id)->exists()) {
            throw new RuntimeException('That database already holds this organization\'s records: restore into an empty one.');
        }
        $work = self::tempDir();
        try {
            $manifest = self::open($backup, $work);
            $counts = self::load($manifest, $work, $connection, $backup->organization_id);
            // Documents back onto the disk, never replacing one already there.
            $disk = Storage::disk(Attachments::DISK);
            foreach (array_keys($manifest['files']) as $path) {
                $path = (string) $path;
                if (! $disk->exists($path)) {
                    $stream = fopen($work.'/files/'.$path, 'r');
                    assert($stream !== false);
                    $disk->put($path, $stream);
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
            }

            return $counts;
        } finally {
            self::removeDir($work);
        }
    }

    /** Older than the retention period are removed, always keeping the newest few. */
    public static function prune(string $organizationId): int
    {
        $keep = max(1, (int) config('logbook.backups.keep', 7));
        $before = CarbonImmutable::now()->subDays(max(1, (int) config('logbook.backups.retention_days', 30)));
        $kept = Backup::query()->withoutGlobalScopes()->where('organization_id', $organizationId)->where('status', 'succeeded')
            ->orderByDesc('started_at')->limit($keep)->pluck('id');
        $old = Backup::query()->withoutGlobalScopes()->where('organization_id', $organizationId)->where('status', 'succeeded')
            ->where('started_at', '<', $before)->whereNotIn('id', $kept)->get();
        foreach ($old as $b) {
            if ($b->path !== null) {
                Storage::disk($b->disk)->delete($b->path);
            }
            $b->forceFill(['status' => 'pruned', 'path' => null])->save();
        }

        return $old->count();
    }

    // ---- archive ----

    /** @return array<string, mixed> the manifest, with the archive extracted into $work */
    private static function open(Backup $backup, string $work): array
    {
        if ($backup->status !== 'succeeded' || $backup->path === null || ! Storage::disk($backup->disk)->exists($backup->path)) {
            throw new RuntimeException('The backup file is not available.');
        }
        $zipPath = $work.'/backup.zip';
        file_put_contents($zipPath, Storage::disk($backup->disk)->readStream($backup->path));
        if (hash_file('sha256', $zipPath) !== $backup->sha256) {
            throw new RuntimeException('The backup file does not match its checksum.');
        }
        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('The backup file cannot be opened.');
        }
        $zip->setPassword(self::key());
        if (! $zip->extractTo($work)) {
            throw new RuntimeException('The backup cannot be decrypted with the configured key.');
        }
        $zip->close();
        $manifest = json_decode((string) file_get_contents($work.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        if (($manifest['format'] ?? null) !== self::FORMAT || ($manifest['organization_id'] ?? null) !== $backup->organization_id) {
            throw new RuntimeException('This archive is not a backup of this organization.');
        }
        foreach ($manifest['tables'] as $table => $t) {
            if (hash_file('sha256', $work."/tables/{$table}.jsonl") !== $t['sha256']) {
                throw new RuntimeException("The backup's {$table} records are damaged.");
            }
        }

        return $manifest;
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return array<string, int>
     */
    private static function load(array $manifest, string $work, string $connection, string $organizationId): array
    {
        $db = DB::connection($connection);
        $schema = Schema::connection($connection);
        /** @var array<string, int> $counts */
        $counts = [];
        $db->transaction(function () use ($manifest, $work, $db, $schema, $organizationId, &$counts) {
            if ($db->getDriverName() === 'pgsql') {
                $db->statement('SET CONSTRAINTS ALL DEFERRED');
            }
            $users = fopen($work.'/users.jsonl', 'r');
            assert($users !== false);
            while (($line = fgets($users)) !== false) {
                $db->table('users')->insertOrIgnore(json_decode($line, true, 512, JSON_THROW_ON_ERROR));
            }
            fclose($users);
            foreach (array_keys($manifest['tables']) as $table) {
                $table = (string) $table;
                if (! $schema->hasTable($table)) {
                    continue;
                }
                $columns = array_flip($schema->getColumnListing($table));
                $in = fopen($work."/tables/{$table}.jsonl", 'r');
                assert($in !== false);
                $batch = [];
                $counts[$table] = 0;
                while (($line = fgets($in)) !== false) {
                    $row = array_intersect_key(json_decode($line, true, 512, JSON_THROW_ON_ERROR), $columns);
                    if (($row['organization_id'] ?? null) !== $organizationId) {
                        continue;
                    }
                    $batch[] = array_map(fn ($v) => is_array($v) ? json_encode($v) : $v, $row);
                    if (count($batch) === 200) {
                        $db->table($table)->insert($batch);
                        $counts[$table] += 200;
                        $batch = [];
                    }
                }
                fclose($in);
                if ($batch !== []) {
                    $db->table($table)->insert($batch);
                    $counts[$table] += count($batch);
                }
            }
        });

        return $counts;
    }

    /** @return list<string> documents the restored records point to */
    private static function referencedFiles(string $connection, string $organizationId): array
    {
        $paths = [];
        foreach (['log_work_files' => 'path', 'log_entry_attachments' => 'path', 'log_import_batches' => 'file_path', 'log_verification_items' => 'photo_path'] as $table => $column) {
            if (Schema::connection($connection)->hasTable($table) && Schema::connection($connection)->hasColumn($table, $column)) {
                foreach (DB::connection($connection)->table($table)->where('organization_id', $organizationId)->whereNotNull($column)->pluck($column) as $p) {
                    $paths[] = (string) $p;
                }
            }
        }

        return $paths;
    }

    private static function add(ZipArchive $zip, string $file, string $name): void
    {
        $zip->addFile($file, $name);
        $zip->setEncryptionName($name, ZipArchive::EM_AES_256, self::key());
    }

    private static function key(): string
    {
        $key = config('logbook.backups.key');

        return is_string($key) && $key !== '' ? $key : hash_hmac('sha256', 'logbook-backups', (string) config('app.key'));
    }

    private static function reference(string $organizationId): string
    {
        $n = Backup::query()->withoutGlobalScopes()->where('organization_id', $organizationId)->count() + 1;

        return 'BK-'.now()->format('Ymd').'-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT);
    }

    private static function rank(string $table): int
    {
        return match ($table) {
            'workspaces' => 0, 'workspace_members' => 1, 'log_branches', 'log_departments' => 2, 'log_people', 'log_locations' => 3, 'log_resource_categories' => 4,
            'log_resource_subcategories' => 5, 'log_resources' => 6, default => 10,
        };
    }

    private static function tempDir(): string
    {
        $dir = storage_path('app/tmp/backup-'.Str::uuid7()->toString());
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('No room to work on the backup.');
        }

        return $dir;
    }

    private static function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        // Best effort: a temporary folder left behind must not hide the backup's own outcome.
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
