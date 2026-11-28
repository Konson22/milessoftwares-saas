<?php

namespace App\Logbook;

use App\Logbook\Models\LogResource;
use App\Logbook\Models\Reminder;
use App\Logbook\Models\WorkFile;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Asset documents (ADR-0034 §21): a document file on the asset with its
 * type, reference, issue and expiry dates. An expiry is reminded 30 days
 * and 7 days before, and on the day, to the asset's responsible person
 * and the asset managers.
 */
final class AssetDocuments
{
    public const TYPES = [
        'registration' => 'Registration', 'insurance' => 'Insurance', 'licence' => 'Licence or permit', 'road_worthiness' => 'Road-worthiness or inspection certificate',
        'warranty' => 'Warranty', 'purchase' => 'Purchase invoice or receipt', 'manual' => 'Manual', 'contract' => 'Contract', 'other' => 'Other',
    ];

    /** Before expiry, in minutes: 30 days, 7 days, the day itself. */
    private const REMIND = ['before:43200', 'before:10080', 'due'];

    /** @param  array<string, mixed>  $data  doc_type, doc_reference, issued_on, expires_on */
    public static function describe(WorkFile $file, array $data, User $by): WorkFile
    {
        abort_unless($file->resource_id !== null && $file->kind === 'document', 404);
        abort_unless(Gate::forUser($by)->allows('manage-assets'), 403, 'Documents of an asset are kept by the people who manage assets.');
        $type = is_string($data['doc_type'] ?? null) && $data['doc_type'] !== '' ? $data['doc_type'] : null;
        if ($type !== null && ! array_key_exists($type, self::TYPES)) {
            throw ValidationException::withMessages(['doc_type' => 'Choose one of the document types.']);
        }
        $issued = self::date($data['issued_on'] ?? null);
        $expires = self::date($data['expires_on'] ?? null);
        if ($issued !== null && $expires !== null && $expires->lt($issued)) {
            throw ValidationException::withMessages(['expires_on' => 'It cannot expire before it was issued.']);
        }

        return DB::transaction(function () use ($file, $data, $by, $type, $issued, $expires) {
            $file->forceFill([
                'doc_type' => $type,
                'doc_reference' => is_string($data['doc_reference'] ?? null) && trim($data['doc_reference']) !== '' ? mb_substr(trim($data['doc_reference']), 0, 80) : null,
                'issued_on' => $issued?->toDateString(),
                'expires_on' => $expires?->toDateString(),
            ])->save();
            $resource = LogResource::query()->findOrFail($file->resource_id);
            // Reminders at 08:00 in the workspace's time zone.
            $at = $expires !== null ? CarbonImmutable::parse($expires->toDateString().' 08:00', Workspace::current()->timezone ?? 'UTC')->utc() : null;
            Reminders::cancel('document', $file->id);
            if ($at !== null && $at->isFuture()) {
                Reminders::plan('document', $file->id, self::REMIND, null, $at);
            }
            AuditTrail::record('resource.document', $resource, $by, [
                'file' => $file->name, 'type' => $type !== null ? self::TYPES[$type] : null, 'expires_on' => $expires?->toDateString(),
            ]);

            return $file;
        });
    }

    public static function remind(Reminder $reminder): string
    {
        $file = WorkFile::query()->find($reminder->subject_id);
        if ($file === null || $file->resource_id === null || $file->expires_on === null) {
            return 'skipped: done';
        }
        $resource = LogResource::query()->find($file->resource_id);
        if ($resource === null || in_array($resource->lifecycle_stage, ['disposed', 'retired'], true)) {
            return 'skipped: done';
        }
        $what = ($file->doc_type !== null ? self::TYPES[$file->doc_type] : 'A document').' of '.$resource->label();
        $title = $reminder->kind === 'due' ? "{$what} expires today" : "{$what} expires in ".Reminders::relative(-$reminder->offset_minutes);
        $sent = 0;
        $to = array_unique(array_filter([$resource->responsible_id, ...Notifications::holders('logbook.assets.manage')]));
        foreach ($to as $userId) {
            $sent += Notifications::notify((string) $userId, [
                'category' => 'asset', 'event' => 'document.expiry.'.$reminder->kind, 'title' => $title,
                'body' => trim(($file->doc_reference ?? '').' · '.$file->expires_on->toDateString(), ' ·'),
                'subject_type' => 'resource', 'subject_id' => $resource->id, 'link' => "resources/{$resource->id}",
                'dedupe' => "reminder:{$reminder->id}", 'email' => true,
            ]) !== null ? 1 : 0;
        }

        return $sent > 0 ? 'sent' : 'skipped: nobody';
    }

    /** @return array<string, mixed> */
    public static function row(WorkFile $file, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();

        return [
            ...WorkFiles::row($file),
            'docType' => $file->doc_type, 'docReference' => $file->doc_reference,
            'issuedOn' => $file->issued_on?->toDateString(), 'expiresOn' => $file->expires_on?->toDateString(),
            'expiry' => match (true) {
                $file->expires_on === null => null,
                $file->expires_on->lt($today) => 'expired',
                $file->expires_on->lte($today->addDays(30)) => 'soon',
                default => 'valid',
            },
        ];
    }

    private static function date(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && $value !== '' ? CarbonImmutable::parse($value)->startOfDay() : null;
    }
}
