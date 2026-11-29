<?php

namespace App\Logbook;

use App\Logbook\Models\Entry;
use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\LogSheet;
use App\Logbook\Models\LogSheetVersion;
use App\Logbook\Models\ScheduleOccurrence;
use App\Logbook\Models\SheetThreshold;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The views of a sheet's records that Reports had not yet (ADR-0037 A13):
 * a calendar of a month (entries, exceptions, and the expected readings
 * met, late or missed), sessions (open and closed, how long, how much
 * used) and one measurement over time with its bands. All read through
 * Reports::query and Schedules::visible: never more than the member may
 * open one by one.
 */
final class SheetViews
{
    public const SESSION_LIMIT = 300;

    public const POINT_LIMIT = 2000;

    /**
     * One month, a row per day.
     *
     * @param  array<string, mixed>  $filters
     * @return array{month: string, days: list<array{day: string, entries: int, exceptions: int, expected: int, completed: int, late: int, missed: int, excused: int, open: int}>}
     */
    public static function calendar(array $filters, ?string $month): array
    {
        $tz = Workspace::current()->timezone ?? 'UTC';
        $start = $month !== null && preg_match('/^\d{4}-\d{2}$/', $month) === 1
            ? CarbonImmutable::parse($month.'-01', $tz) : CarbonImmutable::now($tz)->startOfMonth();
        $end = $start->endOfMonth();
        $period = [...$filters, 'from' => $start->toDateString(), 'to' => $end->toDateString()];

        $days = [];
        for ($d = $start; $d->lte($end); $d = $d->addDay()) {
            $days[$d->toDateString()] = ['day' => $d->toDateString(), 'entries' => 0, 'exceptions' => 0, 'expected' => 0, 'completed' => 0, 'late' => 0, 'missed' => 0, 'excused' => 0, 'open' => 0];
        }
        $flagged = LogException::query()->select('log_entry_id')->whereNotNull('log_entry_id');
        foreach (Reports::query([...$period, 'basis' => 'occurred'])->reorder()->select(['id', 'occurred_at'])->limit(Reports::SUMMARY_LIMIT)->cursor() as $e) {
            /** @var Entry $e */
            $day = $e->occurred_at->setTimezone($tz)->toDateString();
            if (isset($days[$day])) {
                $days[$day]['entries']++;
            }
        }
        foreach (Reports::query([...$period, 'basis' => 'occurred'])->reorder()->whereIn('id', $flagged)->select(['id', 'occurred_at'])->limit(Reports::SUMMARY_LIMIT)->cursor() as $e) {
            /** @var Entry $e */
            $day = $e->occurred_at->setTimezone($tz)->toDateString();
            if (isset($days[$day])) {
                $days[$day]['exceptions']++;
            }
        }
        foreach (AssetReports::occurrences($period)->select(['id', 'occurs_on', 'status', 'timeliness', 'log_entry_id', 'due_at'])->cursor() as $o) {
            /** @var ScheduleOccurrence $o */
            $day = $o->occurs_on->toDateString();
            if (! isset($days[$day])) {
                continue;
            }
            $r = &$days[$day];
            if ($o->status === 'excused') {
                $r['excused']++;
                unset($r);

                continue;
            }
            $r['expected']++;
            match (true) {
                $o->status === 'missed' => $r['missed']++,
                $o->timeliness === 'late' => $r['late']++,
                $o->log_entry_id !== null || $o->status === 'completed' => $r['completed']++,
                default => $r['open']++,
            };
            unset($r);
        }

        return ['month' => $start->format('Y-m'), 'days' => array_values($days)];
    }

    /**
     * Sessions: entries with an activity time, open ones first (still being
     * recorded, which only their author or holder can see), then closed.
     *
     * @param  array<string, mixed>  $filters
     * @return array{rows: list<array<string, mixed>>, totals: array{open: int, closed: int, minutes: int, average: int|null, paused: int}, limited: bool}
     */
    public static function sessions(array $filters): array
    {
        $tz = Workspace::current()->timezone ?? 'UTC';
        $query = Reports::query($filters, includeDrafts: true)
            ->whereNotNull('activity_started_at')
            ->where(fn (Builder $q) => $q->where('status', '!=', 'draft')->orWhereNull('activity_ended_at'))
            ->with(['sheet:id,code,name', 'creator:id,name', 'holder:id,name'])
            ->reorder()->orderByRaw('case when activity_ended_at is null then 0 else 1 end')->orderByDesc('activity_started_at');
        $total = (clone $query)->count();
        $entries = $query->limit(self::SESSION_LIMIT)->get();
        $assets = LogResource::query()->whereIn('id', $entries->pluck('resource_id')->filter()->unique())->get()->keyBy('id');

        $rows = [];
        $totals = ['open' => 0, 'closed' => 0, 'minutes' => 0, 'average' => null, 'paused' => 0];
        foreach ($entries as $e) {
            /** @var Entry $e */
            $open = $e->activity_ended_at === null;
            $end = $e->activity_ended_at ?? CarbonImmutable::now();
            $paused = (int) $e->paused_seconds;
            $minutes = max(0, intdiv((int) $e->activity_started_at->diffInSeconds($end, true) - $paused, 60));
            $calc = is_array($e->calculation) && isset($e->calculation['method']) ? $e->calculation : null;
            $rows[] = [
                'id' => $e->id, 'reference' => $e->reference, 'status' => $e->status, 'open' => $open,
                'sheet' => $e->sheet->code.' · '.$e->sheet->name,
                'asset' => $e->resource_id !== null ? $assets->get($e->resource_id)?->label() : null,
                'by' => $e->held_by !== null ? $e->holder->name : $e->creator->name,
                'startedAt' => $e->activity_started_at->setTimezone($tz)->toIso8601String(),
                'endedAt' => $e->activity_ended_at?->setTimezone($tz)->toIso8601String(),
                'minutes' => $minutes, 'pausedMinutes' => intdiv($paused, 60),
                'usage' => $calc !== null && is_numeric($calc['quantity'] ?? null) ? round((float) $calc['quantity'], 2).' '.$calc['unit'] : null,
                'fuel' => $calc !== null && is_numeric($calc['estimated_l'] ?? null) ? round((float) $calc['estimated_l'], 2) : null,
            ];
            if ($open) {
                $totals['open']++;
            } else {
                $totals['closed']++;
                $totals['minutes'] += $minutes;
                $totals['paused'] += intdiv($paused, 60);
            }
        }
        $totals['average'] = $totals['closed'] > 0 ? intdiv($totals['minutes'], $totals['closed']) : null;

        return ['rows' => $rows, 'totals' => $totals, 'limited' => $total > self::SESSION_LIMIT];
    }

    /**
     * One number field over time, each reading with its band, and the
     * bands that apply: the asset's threshold when one asset is chosen,
     * else the sheet-wide one, else the field's normal range.
     *
     * @param  array<string, mixed>  $filters
     * @return array{fields: list<array{value: string, label: string}>, field: string|null, unit: string|null, bands: array<string, float|null>|null, source: string|null, points: list<array<string, mixed>>, limited: bool}|null
     */
    public static function measurement(LogSheet $sheet, array $filters, ?string $field): ?array
    {
        $fields = [];
        foreach (LogSheetVersion::query()->where('log_sheet_id', $sheet->id)->where('status', 'published')->orderByDesc('version')->get() as $version) {
            foreach ($version->fields as $f) {
                if (in_array($f['type'], Fields::NUMERIC, true)) {
                    $fields[$f['name']] ??= $f;
                }
            }
        }
        if ($fields === []) {
            return null;
        }
        $name = $field !== null && isset($fields[$field]) ? $field : (string) array_key_first($fields);
        $def = $fields[$name];
        $resource = is_string($filters['resource'] ?? null) ? $filters['resource'] : null;
        $threshold = Thresholds::forAsset($sheet->id, $name, $resource);
        $num = fn ($v) => $v === null || $v === '' ? null : (float) $v;
        [$bands, $source] = match (true) {
            $threshold !== null => [[
                'warnMin' => $num($threshold->warn_min), 'warnMax' => $num($threshold->warn_max),
                'criticalMin' => $num($threshold->critical_min), 'criticalMax' => $num($threshold->critical_max),
            ], 'Threshold: '.Thresholds::scope($threshold)],
            isset($def['expected_min']) || isset($def['expected_max']) => [[
                'warnMin' => $num($def['expected_min'] ?? null), 'warnMax' => $num($def['expected_max'] ?? null), 'criticalMin' => null, 'criticalMax' => null,
            ], 'The field\'s normal range'],
            default => [null, null],
        };

        $tz = Workspace::current()->timezone ?? 'UTC';
        $query = Reports::query([...$filters, 'sheet' => $sheet->id])->reorder()->orderBy('occurred_at')
            ->select(['id', 'reference', 'occurred_at', 'resource_id', 'values']);
        $total = (clone $query)->count();
        $entries = $query->limit(self::POINT_LIMIT)->get();
        $assets = LogResource::query()->whereIn('id', $entries->pluck('resource_id')->filter()->unique())->get()->keyBy('id');
        /** @var array<string, SheetThreshold|null> $perAsset */
        $perAsset = [];
        $points = [];
        foreach ($entries as $e) {
            /** @var Entry $e */
            $v = $e->values[$name] ?? null;
            if (! is_numeric($v)) {
                continue;
            }
            $key = (string) ($e->resource_id ?? '');
            $t = $perAsset[$key] ??= Thresholds::forAsset($sheet->id, $name, $e->resource_id);
            $band = $t !== null ? Thresholds::band($t, (float) $v) : (
                ($bands !== null && $threshold === null && (($bands['warnMin'] !== null && (float) $v < $bands['warnMin']) || ($bands['warnMax'] !== null && (float) $v > $bands['warnMax']))) ? 'warning' : null
            );
            $points[] = [
                'id' => $e->id, 'reference' => $e->reference, 'at' => $e->occurred_at->setTimezone($tz)->toIso8601String(),
                'value' => (float) $v, 'band' => $band, 'asset' => $e->resource_id !== null ? $assets->get($e->resource_id)?->label() : null,
            ];
        }

        return [
            'fields' => array_values(array_map(fn (array $f) => ['value' => $f['name'], 'label' => $f['label'].(isset($f['unit']) && $f['unit'] !== '' ? " ({$f['unit']})" : '')], $fields)),
            'field' => $name, 'unit' => isset($def['unit']) && $def['unit'] !== '' ? (string) $def['unit'] : null,
            'bands' => $bands, 'source' => $source, 'points' => $points, 'limited' => $total > self::POINT_LIMIT,
        ];
    }

    /**
     * The sheet as on paper: a page per week (Monday first), a column per
     * field, a row per entry.
     *
     * @param  array<string, mixed>  $filters
     * @return array{columns: list<array<string, mixed>>, weeks: list<array{from: string, to: string, rows: list<array<string, mixed>>}>}
     */
    public static function paper(LogSheet $sheet, array $filters, int $limit): array
    {
        $tz = Workspace::current()->timezone ?? 'UTC';
        $columns = array_values(array_filter(Reports::columns($sheet), fn (array $f) => ! in_array($f['type'], ['section', 'table', 'file', 'signature', 'location'], true)));
        $entries = Reports::query([...$filters, 'sheet' => $sheet->id])->reorder()->orderBy('occurred_at')
            ->with(['creator:id,name', 'version:id,fields'])->limit($limit)->get();
        $weeks = [];
        foreach ($entries as $e) {
            /** @var Entry $e */
            $at = $e->occurred_at->setTimezone($tz);
            $monday = $at->startOfWeek(CarbonImmutable::MONDAY)->toDateString();
            $weeks[$monday] ??= ['from' => $monday, 'to' => $at->startOfWeek(CarbonImmutable::MONDAY)->addDays(6)->toDateString(), 'rows' => []];
            $people = Entries::people($e->version->fields, $e->values ?? []);
            $out = array_column(Fields::deviations($e->version->fields, $e->values ?? []), null, 'name');
            $weeks[$monday]['rows'][] = [
                'reference' => $e->reference, 'at' => $at->format('D d M H:i'), 'by' => $e->creator->name, 'status' => $e->status,
                'cells' => array_map(fn (array $c) => ['text' => Fields::text($c, $e->values[$c['name']] ?? null, $people), 'out' => isset($out[$c['name']])], $columns),
            ];
        }

        return ['columns' => $columns, 'weeks' => array_values($weeks)];
    }
}
