<?php

namespace App\Http\Controllers;

use App\Logbook\AuditTrail;
use App\Logbook\Backups;
use App\Logbook\Member;
use App\Logbook\Models\Backup;
use App\Logbook\Tasks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Miles\PlatformClient\Tenancy\CurrentTenant;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Backups (ADR-0039 E2, RFP brief §30): monitoring for managers and
 * auditors; managers back up now, verify by restoring, and download the
 * archive (the organization's complete export of its records and
 * documents, brief §30 ownership), every download audited.
 */
class BackupController extends Controller
{
    public function index(): Response
    {
        abort_unless(self::views(), 403);

        return Inertia::render('backups/index', [
            'backups' => Backup::query()->latest('started_at')->paginate(25)->through(fn (Backup $b) => [
                'id' => $b->id, 'reference' => $b->reference, 'trigger' => $b->trigger, 'status' => $b->status,
                'size' => $b->size, 'files' => $b->files, 'rows' => $b->counts !== null ? array_sum($b->counts) : null, 'error' => $b->error,
                'startedAt' => $b->started_at->toIso8601String(), 'finishedAt' => $b->finished_at?->toIso8601String(),
                'verification' => $b->verification, 'verifiedAt' => $b->verified_at?->toIso8601String(), 'restoreSeconds' => $b->restore_seconds,
                'problems' => $b->verification_details['problems'] ?? [], 'by' => $b->created_by !== null ? Tasks::name($b->created_by) : 'Scheduled',
            ]),
            'settings' => [
                'enabled' => (bool) config('logbook.backups.enabled'), 'time' => config('logbook.backups.time'),
                'retentionDays' => (int) config('logbook.backups.retention_days'), 'keep' => (int) config('logbook.backups.keep'),
                'ownKey' => is_string(config('logbook.backups.key')) && config('logbook.backups.key') !== '',
            ],
            'canManage' => self::manages(),
        ]);
    }

    public function store(): RedirectResponse
    {
        abort_unless(self::manages(), 403);
        $backup = Backups::create(app(CurrentTenant::class)->require()->id, $this->user(), 'manual');
        AuditTrail::record('backup.created', $backup, $this->user(), ['status' => $backup->status]);

        return back()->with($backup->status === 'succeeded' ? 'success' : 'error',
            $backup->status === 'succeeded' ? "{$backup->reference} made. Verify it to prove it restores." : "The backup failed: {$backup->error}");
    }

    public function verify(string $backup): RedirectResponse
    {
        abort_unless(self::manages(), 403);
        $backup = Backups::verify(Backup::query()->findOrFail($backup));
        AuditTrail::record('backup.verified', $backup, $this->user(), ['result' => $backup->verification, 'seconds' => $backup->restore_seconds]);

        return back()->with($backup->verification === 'passed' ? 'success' : 'error', $backup->verification === 'passed'
            ? "{$backup->reference} restored into an isolated database in {$backup->restore_seconds}s: every record and document matched."
            : "{$backup->reference} did not restore cleanly: ".implode(' ', $backup->verification_details['problems'] ?? []));
    }

    public function download(string $backup): StreamedResponse
    {
        abort_unless(self::manages(), 403);
        $backup = Backup::query()->where('status', 'succeeded')->findOrFail($backup);
        AuditTrail::record('backup.downloaded', $backup, $this->user(), ['size' => $backup->size]);

        return Storage::disk($backup->disk)->download((string) $backup->path, "{$backup->reference}.zip");
    }

    public static function views(?Member $member = null): bool
    {
        $member ??= Member::current();

        return $member->can('logbook.manage') || $member->can('logbook.audit.view');
    }

    public static function manages(?Member $member = null): bool
    {
        return ($member ?? Member::current())->can('logbook.manage');
    }
}
