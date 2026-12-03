<?php

use App\Logbook\Backups;
use App\Logbook\Models\AuditEvent;
use App\Logbook\Models\Backup;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\ResourceCategories;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * ADR-0039 E2 (RFP brief §30): encrypted per-organization backups, a real
 * restoration test into an isolated database, retention, monitoring and
 * failure reporting; downloads audited and kept to managers.
 */

beforeEach(function () {
    Storage::fake('local');
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
    $this->it = inTenant(function () {
        ResourceCategories::ensure();

        return ResourceCategory::query()->where('key', 'it')->sole();
    });
    $this->post(p('resources'), ['code' => 'BK-1', 'name' => 'Backed-up laptop', 'type' => 'Laptop', 'category_id' => $this->it->id])->assertSessionHasNoErrors();
    $this->asset = inTenant(fn () => LogResource::query()->where('code', 'BK-1')->sole());
    $this->post(p("resources/{$this->asset->id}/files"), ['kind' => 'document', 'file' => UploadedFile::fake()->create('invoice.pdf', 20, 'application/pdf')])->assertSessionHasNoErrors();
    $this->post(p("resources/{$this->asset->id}/custodian"), ['target_type' => 'user', 'target_id' => $this->team['writer']->id])->assertSessionHasNoErrors();
});

it('backs up an organization encrypted, and proves it by restoring into an isolated database', function () {
    $this->post(p('backups'))->assertSessionHasNoErrors()->assertRedirect();
    $backup = inTenant(fn () => Backup::query()->sole());
    expect($backup->status)->toBe('succeeded')->and($backup->counts['log_resources'])->toBe(1)
        ->and($backup->counts['log_resource_assignments'])->toBe(1)->and($backup->counts['log_audit_events'])->toBeGreaterThan(0)
        ->and($backup->files)->toBe(1)->and($backup->counts)->not->toHaveKey('log_push_devices');

    // Encrypted: the archive's contents cannot be read without the key.
    $zipPath = tempnam(sys_get_temp_dir(), 'bk');
    file_put_contents($zipPath, Storage::disk('local')->get($backup->path));
    $zip = new ZipArchive;
    $zip->open($zipPath);
    expect($zip->getFromName('manifest.json'))->toBeFalse();
    $zip->close();

    $this->post(p("backups/{$backup->id}/verify"))->assertSessionHasNoErrors()->assertRedirect();
    $backup = inTenant(fn () => $backup->fresh());
    expect($backup->verification)->toBe('passed')
        ->and($backup->verification_details['problems'])->toBe([])
        ->and($backup->verification_details['tables']['log_resources'])->toMatchArray(['expected' => 1, 'restored' => 1, 'ok' => true])
        ->and($backup->restore_seconds)->toBeInt();

    // A damaged archive does not pass.
    Storage::disk('local')->put($backup->path, 'not a zip');
    inTenant(fn () => Backups::verify($backup));
    expect(inTenant(fn () => $backup->fresh()->verification))->toBe('failed');
});

it('keeps backups to managers, audits downloads, prunes old ones and reports failures', function () {
    $this->post(p('backups'))->assertRedirect();
    $backup = inTenant(fn () => Backup::query()->sole());
    $this->get(p('backups'))->assertOk()->assertInertia(fn ($page) => $page->has('backups.data', 1));
    $this->get(p("backups/{$backup->id}/download"))->assertOk();
    expect(inTenant(fn () => AuditEvent::query()->where('action', 'backup.downloaded')->count()))->toBe(1);

    // Retention: old ones go, the newest are kept.
    config(['logbook.backups.keep' => 1, 'logbook.backups.retention_days' => 30]);
    inTenant(fn () => $backup->forceFill(['started_at' => now()->subDays(40)])->save());
    $this->post(p('backups'))->assertRedirect();
    expect(inTenant(fn () => Backups::prune($backup->organization_id)))->toBe(1)
        ->and(inTenant(fn () => $backup->fresh()->status))->toBe('pruned');
    Storage::disk('local')->assertMissing($backup->path);

    // A failure is recorded with its reason.
    config(['logbook.backups.disk' => 'no-such-disk']);
    $this->post(p('backups'))->assertRedirect();
    expect(inTenant(fn () => Backup::query()->where('status', 'failed')->count()))->toBe(1);

    as_($this->team['writer'], 'logbook_contributor');
    $this->get(p('backups'))->assertForbidden();
    $this->get(p("backups/{$backup->id}/download"))->assertForbidden();
});

it('backs up on schedule with a restore check, and restores into an empty database for disaster recovery', function () {
    $this->artisan('logbook:backups', ['--verify' => true])->assertSuccessful();
    $backup = inTenant(fn () => Backup::query()->sole());
    expect($backup->trigger)->toBe('scheduled')->and($backup->verification)->toBe('passed');

    // A freshly migrated replacement database.
    $file = storage_path('app/tmp/dr-'.uniqid().'.sqlite');
    @mkdir(dirname($file), 0700, true);
    touch($file);
    config(['database.connections.dr' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => false]]);
    Artisan::call('migrate', ['--database' => 'dr', '--force' => true]);
    $this->artisan('logbook:restore-backup', ['backup' => $backup->reference, '--connection' => 'dr', '--force' => true])->assertSuccessful();
    expect(DB::connection('dr')->table('log_resources')->where('code', 'BK-1')->value('name'))->toBe('Backed-up laptop')
        ->and(DB::connection('dr')->table('log_resource_assignments')->count())->toBe(1);
    // Never over an organization that is already there.
    $this->artisan('logbook:restore-backup', ['backup' => $backup->reference, '--connection' => 'dr', '--force' => true])->assertFailed();
    DB::purge('dr');
    @unlink($file);
});
