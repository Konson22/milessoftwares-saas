<?php

namespace App\Logbook;

use App\Logbook\Models\Entry;
use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\LogSheet;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\MaintenanceIssue;
use App\Logbook\Models\SheetThreshold;
use App\Models\User;
use App\Models\WorkspaceMember;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Thresholds (ADR-0037 A7): warning and critical bands for a sheet's
 * number field. The most specific one applies to an entry: its asset's,
 * then its asset's type or category, then the whole sheet's; without
 * one, the field's own normal range (ADR-0026) as before.
 *
 * - A reading in the warning band (outside warn_min..warn_max) raises an
 *   exception at the field's severity; past a critical limit
 *   (critical_min..critical_max), a critical one.
 * - Automatic actions run when the band reaches act_on: the asset is
 *   restricted or taken out of service, a maintenance request is opened
 *   with the issue linked, and the people named are told. Each entry and
 *   field acts once (its exception is raised once).
 */
final class Thresholds
{
    public const BANDS = ['warning' => 'Warning', 'critical' => 'Critical'];

    public const MAX_NOTIFY = 10;

    /** The threshold that applies to an entry's field, if any. */
    public static function for(Entry $entry, string $field): ?SheetThreshold
    {
        return self::forAsset($entry->log_sheet_id, $field, $entry->resource_id);
    }

    /** The threshold for a field on one asset (or, with none, the sheet-wide one). */
    public static function forAsset(string $sheetId, string $field, ?string $resourceId): ?SheetThreshold
    {
        $rows = SheetThreshold::query()->where('log_sheet_id', $sheetId)->where('field', $field)->where('active', true)->get();
        if ($rows->isEmpty()) {
            return null;
        }
        $resource = $resourceId !== null ? LogResource::query()->find($resourceId) : null;

        return $rows->first(fn (SheetThreshold $t) => $resource !== null && $t->resource_id === $resource->id)
            ?? $rows->first(fn (SheetThreshold $t) => $resource !== null && $t->resource_id === null && $t->resource_type !== null && ResourceCategories::matches($resource, $t->resource_type))
            ?? $rows->first(fn (SheetThreshold $t) => $t->resource_id === null && $t->resource_type === null);
    }

    /** The band a number falls in: critical, warning or null (normal). */
    public static function band(SheetThreshold $t, float $value): ?string
    {
        $out = fn (?string $min, ?string $max) => ($min !== null && $value < (float) $min) || ($max !== null && $value > (float) $max);

        return match (true) {
            $out($t->critical_min, $t->critical_max) => 'critical',
            $out($t->warn_min, $t->warn_max) => 'warning',
            default => null,
        };
    }

    /** What was expected, as the exception says it. */
    public static function expected(SheetThreshold $t, string $band): string
    {
        [$min, $max] = $band === 'critical' ? [$t->critical_min, $t->critical_max] : [$t->warn_min, $t->warn_max];
        $range = match (true) {
            $min !== null && $max !== null => self::number($min).' to '.self::number($max),
            $min !== null => 'at least '.self::number($min),
            default => 'at most '.self::number((string) $max),
        };

        return ($band === 'critical' ? 'Critical limits ' : 'Normal band ').$range;
    }

    /** Whether the band sets off the threshold's actions. */
    public static function acts(SheetThreshold $t, string $band): bool
    {
        return $band === 'critical' || $t->act_on === 'warning';
    }

    /**
     * The automatic actions for an exception just raised, inside the
     * submitting transaction. The restriction is on the exception already.
     */
    public static function act(SheetThreshold $t, LogException $exception, Entry $entry): void
    {
        $author = User::query()->find($entry->created_by);
        if ($exception->restriction !== 'none' && $exception->resource_id !== null && $author !== null) {
            AssetCondition::settle(LogResource::query()->findOrFail($exception->resource_id), $author);
        }
        if ($t->maintenance && $exception->resource_id !== null) {
            $record = Maintenance::query()->create([
                'reference' => References::next(References::MAINTENANCE['sequence'], References::MAINTENANCE['prefix']),
                'resource_id' => $exception->resource_id,
                'kind' => 'corrective',
                'title' => mb_substr($exception->title, 0, 160),
                'description' => "Opened automatically by {$exception->reference}: {$exception->recorded_value} ({$exception->expected}).",
                'priority' => $exception->band === 'critical' ? 'urgent' : 'high',
                'take_out_of_service' => $exception->restriction === 'out_of_service',
                'requested_by' => $entry->created_by,
            ]);
            MaintenanceIssue::query()->create(['maintenance_id' => $record->id, 'exception_id' => $exception->id]);
            AuditTrail::record('maintenance.requested', $record, null, ['from' => $exception->reference, 'automatic' => true]);
            Notifications::later(MaintenanceWork::class, 'notifyApprovers', [$record->id, null, 'maintenance.requested']);
        }
        if (($t->notify ?? []) !== []) {
            Notifications::later(self::class, 'notifyPeople', [$exception->id, $t->id]);
        }
        AuditTrail::record('exception.threshold_actions', $exception, null, array_filter([
            'restriction' => $exception->restriction !== 'none' ? $exception->restriction : null,
            'maintenance' => $t->maintenance ?: null, 'notified' => count($t->notify ?? []) ?: null,
        ]));
    }

    public static function notifyPeople(string $exceptionId, string $thresholdId): void
    {
        $exception = LogException::query()->find($exceptionId);
        $t = SheetThreshold::query()->find($thresholdId);
        if ($exception === null || $t === null) {
            return;
        }
        foreach ($t->notify ?? [] as $userId) {
            Notifications::tell($userId, [
                'category' => 'exception', 'event' => 'exception.threshold',
                'title' => ($exception->band === 'critical' ? 'Critical: ' : 'Warning: ').$exception->title,
                'body' => trim($exception->recorded_value.' · '.$exception->expected),
                'subject_type' => 'exception', 'subject_id' => $exception->id, 'link' => "exceptions/{$exception->id}",
                'dedupe' => "exception:{$exception->id}:threshold:{$userId}", 'email' => $exception->band === 'critical',
            ]);
        }
    }

    /**
     * Creates or changes a threshold.
     *
     * @param  array<string, mixed>  $data
     */
    public static function save(LogSheet $sheet, ?SheetThreshold $t, array $data, User $by): SheetThreshold
    {
        $errors = [];
        $fields = Fields::byName($sheet->publishedVersion->fields ?? []);
        $field = is_string($data['field'] ?? null) ? ($fields[$data['field']] ?? null) : null;
        if ($field === null || ! in_array($field['type'], Fields::NUMERIC, true)) {
            $errors['field'] = 'Choose a number field of the published template.';
        }
        $num = function (string $key) use ($data, &$errors): ?string {
            $v = $data[$key] ?? null;
            if ($v === null || $v === '') {
                return null;
            }
            if (! is_numeric($v)) {
                $errors[$key] = 'A number.';

                return null;
            }

            return (string) (float) $v;
        };
        $bounds = ['warn_min' => $num('warn_min'), 'warn_max' => $num('warn_max'), 'critical_min' => $num('critical_min'), 'critical_max' => $num('critical_max')];
        if (array_filter($bounds, fn ($v) => $v !== null) === []) {
            $errors['warn_min'] = 'Set at least one limit.';
        }
        foreach ([['warn_min', 'warn_max'], ['critical_min', 'critical_max']] as [$lo, $hi]) {
            if ($bounds[$lo] !== null && $bounds[$hi] !== null && (float) $bounds[$lo] > (float) $bounds[$hi]) {
                $errors[$hi] = 'Below the minimum.';
            }
        }
        // Critical limits sit outside the warning band.
        if ($bounds['critical_min'] !== null && $bounds['warn_min'] !== null && (float) $bounds['critical_min'] > (float) $bounds['warn_min']) {
            $errors['critical_min'] = 'The critical minimum is at or below the warning minimum.';
        }
        if ($bounds['critical_max'] !== null && $bounds['warn_max'] !== null && (float) $bounds['critical_max'] < (float) $bounds['warn_max']) {
            $errors['critical_max'] = 'The critical maximum is at or above the warning maximum.';
        }
        $resourceId = is_string($data['resource_id'] ?? null) && $data['resource_id'] !== '' ? $data['resource_id'] : null;
        $type = $resourceId === null && is_string($data['resource_type'] ?? null) && trim($data['resource_type']) !== '' ? mb_substr(trim($data['resource_type']), 0, 48) : null;
        if ($resourceId !== null && ! LogResource::query()->whereKey($resourceId)->exists()) {
            $errors['resource_id'] = 'Choose an asset of this workspace.';
        }
        $actOn = in_array($data['act_on'] ?? 'critical', ['warning', 'critical'], true) ? (string) ($data['act_on'] ?? 'critical') : 'critical';
        $restrict = is_string($data['restrict'] ?? null) && array_key_exists($data['restrict'], LogException::RESTRICTIONS) ? $data['restrict'] : 'none';
        $notify = array_values(array_unique(array_filter((array) ($data['notify'] ?? []), 'is_string')));
        if (count($notify) > self::MAX_NOTIFY) {
            $errors['notify'] = 'At most '.self::MAX_NOTIFY.' people.';
        } elseif ($notify !== [] && count(array_filter($notify, fn (string $u) => WorkspaceMember::query()->ofUser($u)->exists())) !== count($notify)) {
            $errors['notify'] = 'Choose people of this workspace.';
        }
        $maintenance = (bool) ($data['maintenance'] ?? false);
        if (($maintenance || $restrict !== 'none') && $resourceId === null && Recording::subjectField($sheet->publishedVersion) === null) {
            $errors['maintenance'] = 'This log sheet names no asset: there is nothing to maintain or restrict.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        assert(is_array($field));

        return DB::transaction(function () use ($sheet, $t, $field, $bounds, $resourceId, $type, $actOn, $restrict, $notify, $maintenance, $data, $by) {
            $creating = $t === null;
            $t ??= new SheetThreshold(['log_sheet_id' => $sheet->id, 'created_by' => $by->id]);
            $t->fill([
                'field' => $field['name'], 'resource_id' => $resourceId, 'resource_type' => $type, ...$bounds,
                'act_on' => $actOn, 'restrict' => $restrict, 'notify' => $notify ?: null, 'maintenance' => $maintenance,
                'active' => array_key_exists('active', $data) ? (bool) $data['active'] : true,
            ])->save();
            AuditTrail::record($creating ? 'sheet.threshold_added' : 'sheet.threshold_changed', $sheet, $by, ['field' => $field['label'], 'for' => self::scope($t)]);

            return $t;
        });
    }

    public static function remove(LogSheet $sheet, SheetThreshold $t, User $by): void
    {
        $label = Fields::byName($sheet->publishedVersion->fields ?? [])[$t->field]['label'] ?? $t->field;
        $t->delete();
        AuditTrail::record('sheet.threshold_removed', $sheet, $by, ['field' => $label, 'for' => self::scope($t)]);
    }

    /** Who a threshold is for, as people read it. */
    public static function scope(SheetThreshold $t): string
    {
        return match (true) {
            $t->resource_id !== null => LogResource::query()->find($t->resource_id)?->label() ?? 'An asset',
            $t->resource_type !== null => $t->resource_type.' assets',
            default => 'Every asset',
        };
    }

    /**
     * The sheet's thresholds, for its page.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function present(LogSheet $sheet): array
    {
        $fields = Fields::byName($sheet->publishedVersion->fields ?? []);

        return SheetThreshold::query()->where('log_sheet_id', $sheet->id)->orderBy('field')->orderByRaw('resource_id is null, resource_type is null')->get()
            ->map(fn (SheetThreshold $t) => [
                'id' => $t->id, 'field' => $t->field, 'fieldLabel' => $fields[$t->field]['label'] ?? $t->field, 'unit' => $fields[$t->field]['unit'] ?? null,
                'resourceId' => $t->resource_id, 'resourceType' => $t->resource_type, 'scope' => self::scope($t),
                'warnMin' => self::number($t->warn_min), 'warnMax' => self::number($t->warn_max),
                'criticalMin' => self::number($t->critical_min), 'criticalMax' => self::number($t->critical_max),
                'actOn' => $t->act_on, 'restrict' => $t->restrict, 'maintenance' => $t->maintenance,
                'notify' => $t->notify ?? [], 'notifyNames' => array_map(fn (string $u) => Tasks::name($u), $t->notify ?? []), 'active' => $t->active,
            ])->values()->all();
    }

    private static function number(?string $v): ?string
    {
        return $v === null ? null : rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
    }
}
