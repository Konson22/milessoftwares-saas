<?php

namespace App\Logbook;

use App\Logbook\Models\Entry;
use App\Logbook\Models\Logbook;
use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\ScheduleOccurrence;
use App\Logbook\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The department and session reports (ADR-0037 A13). A department is the
 * Central department its logbooks belong to; logbooks of the whole
 * workspace are one row of their own. Everything is counted through the
 * member's own reach (Reports::query, Schedules::visible,
 * Exceptions::visible, Tasks::visible).
 */
final class DepartmentReports
{
    /**
     * @param  array<string, mixed>  $filters
     * @return array{rows: list<array<string, mixed>>, totals: array<string, int|float|null>}
     */
    public static function departments(array $filters): array
    {
        $tz = Workspace::current()->timezone ?? 'UTC';
        $books = Access::logbooks()->when($filters['logbook'] ?? null, fn (Builder $q, $id) => $q->whereKey($id))
            ->where('status', 'active')->get(['id', 'department_id']);
        $deptOf = $books->mapWithKeys(fn (Logbook $l) => [$l->id => (string) ($l->department_id ?? '')])->all();
        $names = Departments::names();
        $blank = ['logbooks' => 0, 'sheets' => 0, 'entries' => 0, 'awaiting' => 0, 'returned' => 0, 'expected' => 0, 'onTime' => 0, 'late' => 0, 'missed' => 0,
            'openExceptions' => 0, 'critical' => 0, 'overdueTasks' => 0];
        /** @var array<string, array<string, int>> $rows department ('' for the whole workspace) => figures */
        $rows = [];
        foreach ($deptOf as $dept) {
            $rows[$dept] ??= $blank;
            $rows[$dept]['logbooks']++;
        }
        foreach (Access::sheets()->whereIn('logbook_id', array_keys($deptOf))->where('status', 'active')->pluck('logbook_id') as $book) {
            $rows[$deptOf[$book]]['sheets']++;
        }

        $entries = Reports::query($filters)->whereIn('logbook_id', array_keys($deptOf))->reorder()->toBase()
            ->selectRaw('logbook_id, status, count(*) as n')->groupBy('logbook_id', 'status')->get();
        foreach ($entries as $e) {
            $r = &$rows[$deptOf[$e->logbook_id]];
            $r['entries'] += (int) $e->n;
            $r['awaiting'] += $e->status === 'submitted' ? (int) $e->n : 0;
            $r['returned'] += $e->status === 'returned' ? (int) $e->n : 0;
            unset($r);
        }

        $now = CarbonImmutable::now();
        foreach (AssetReports::occurrences($filters)->whereIn('logbook_id', array_keys($deptOf))->where('status', '!=', 'excused')
            ->where(fn (Builder $q) => $q->where('due_at', '<=', $now)->orWhereNotNull('log_entry_id'))
            ->select(['logbook_id', 'status', 'timeliness'])->cursor() as $o) {
            /** @var ScheduleOccurrence $o */
            $r = &$rows[$deptOf[$o->logbook_id]];
            $r['expected']++;
            $r['onTime'] += $o->timeliness === 'on_time' ? 1 : 0;
            $r['late'] += $o->timeliness === 'late' ? 1 : 0;
            $r['missed'] += $o->status === 'missed' ? 1 : 0;
            unset($r);
        }

        $exceptions = Exceptions::visible()->whereIn('logbook_id', array_keys($deptOf))->whereIn('status', LogException::OPEN)
            ->when($filters['from'] ?? null, fn (Builder $q, $d) => $q->where('created_at', '>=', CarbonImmutable::parse($d, $tz)->startOfDay()->utc()))
            ->when($filters['to'] ?? null, fn (Builder $q, $d) => $q->where('created_at', '<', CarbonImmutable::parse($d, $tz)->addDay()->startOfDay()->utc()))
            ->toBase()->selectRaw("logbook_id, count(*) as n, sum(case when severity = 'critical' then 1 else 0 end) as c")->groupBy('logbook_id')->get();
        foreach ($exceptions as $x) {
            $rows[$deptOf[$x->logbook_id]]['openExceptions'] += (int) $x->n;
            $rows[$deptOf[$x->logbook_id]]['critical'] += (int) $x->c;
        }
        $tasks = Tasks::visible()->whereIn('logbook_id', array_keys($deptOf))->whereIn('status', Task::OPEN)->where('due_at', '<', $now)
            ->toBase()->selectRaw('logbook_id, count(*) as n')->groupBy('logbook_id')->get();
        foreach ($tasks as $t) {
            $rows[$deptOf[$t->logbook_id]]['overdueTasks'] += (int) $t->n;
        }

        $rate = fn (array $r) => $r['expected'] > 0 ? (int) round($r['onTime'] / $r['expected'] * 100) : null;
        $out = [];
        $totals = $blank;
        foreach ($rows as $key => $r) {
            $out[] = ['department' => $key === '' ? null : $key, 'label' => $key === '' ? 'Whole workspace' : ($names[$key] ?? 'Unknown department'), ...$r, 'compliance' => $rate($r)];
            foreach ($r as $k => $n) {
                $totals[$k] += $n;
            }
        }
        usort($out, fn (array $a, array $b) => [$a['department'] === null, $a['label']] <=> [$b['department'] === null, $b['label']]);

        return ['rows' => $out, 'totals' => [...$totals, 'compliance' => $rate($totals)]];
    }

    /**
     * Closed sessions summed by asset and by person: how many, time less
     * pauses, usage per unit and estimated fuel.
     *
     * @param  array<string, mixed>  $filters
     * @return array{byAsset: list<array<string, mixed>>, byPerson: list<array<string, mixed>>}
     */
    public static function sessionSummary(array $filters): array
    {
        $byAsset = [];
        $byPerson = [];
        $add = function (array &$group, string $key, string $label, Entry $e) {
            $group[$key] ??= ['key' => $key, 'label' => $label, 'sessions' => 0, 'minutes' => 0, 'paused' => 0, 'km' => 0.0, 'hours' => 0.0, 'fuel' => 0.0];
            $g = &$group[$key];
            $paused = (int) $e->paused_seconds;
            $g['sessions']++;
            $g['minutes'] += max(0, intdiv((int) $e->activity_started_at->diffInSeconds($e->activity_ended_at, true) - $paused, 60));
            $g['paused'] += intdiv($paused, 60);
            $c = is_array($e->calculation) && isset($e->calculation['method']) ? $e->calculation : null;
            if ($c !== null && is_numeric($c['quantity'] ?? null)) {
                $g[$c['unit'] === 'km' ? 'km' : 'hours'] += (float) $c['quantity'];
            }
            $g['fuel'] += $c !== null && is_numeric($c['estimated_l'] ?? null) ? (float) $c['estimated_l'] : 0.0;
        };
        $entries = Reports::query($filters)->whereNotNull('activity_started_at')->whereNotNull('activity_ended_at')->reorder()
            ->select(['id', 'resource_id', 'created_by', 'held_by', 'activity_started_at', 'activity_ended_at', 'paused_seconds', 'calculation'])
            ->limit(Reports::SUMMARY_LIMIT)->get();
        $assets = LogResource::query()->whereIn('id', $entries->pluck('resource_id')->filter()->unique())->get()->keyBy('id');
        $people = User::query()->whereIn('id', $entries->pluck('created_by')->merge($entries->pluck('held_by'))->filter()->unique())->pluck('name', 'id');
        foreach ($entries as $e) {
            /** @var Entry $e */
            $asset = (string) ($e->resource_id ?? '');
            $add($byAsset, $asset, $asset === '' ? 'No asset' : ($assets->get($asset)?->label() ?? 'Unknown asset'), $e);
            $person = $e->held_by ?? $e->created_by;
            $add($byPerson, $person, (string) ($people[$person] ?? 'Unknown'), $e);
        }
        $done = fn (array $g) => array_values(array_map(fn (array $r) => [...$r, 'km' => round($r['km'], 1), 'hours' => round($r['hours'], 1), 'fuel' => round($r['fuel'], 1)],
            collect($g)->sortByDesc('minutes')->all()));

        return ['byAsset' => $done($byAsset), 'byPerson' => $done($byPerson)];
    }
}
