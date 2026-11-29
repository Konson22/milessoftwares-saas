<?php

namespace App\Logbook;

use App\Http\Controllers\ReportController;
use App\Logbook\Models\ReportDefinition;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Saved report definitions (ADR-0037 A13): a view of Reports with its
 * filters, kept under a name. A rolling period (last 7 days, this
 * month…) is worked out each time it is opened; a fixed one keeps its
 * own dates. Shared ones are listed for every reader of reports, but
 * opening one only ever runs the reader's own reach: sharing a report
 * never shares records. Only its author or a Logbook manager changes or
 * removes it.
 */
final class SavedReports
{
    public const PERIODS = [
        'fixed' => 'The dates in its filters', 'today' => 'Today', 'last_7' => 'The last 7 days', 'last_30' => 'The last 30 days',
        'this_week' => 'This week', 'this_month' => 'This month', 'last_month' => 'Last month', 'this_year' => 'This year',
    ];

    /** @return Builder<ReportDefinition> the definitions a member sees: their own and shared ones */
    public static function visible(?User $user = null): Builder
    {
        $id = ($user ?? auth()->user())?->getAuthIdentifier();

        return ReportDefinition::query()->where(fn (Builder $q) => $q->where('created_by', $id)->orWhere('shared', true));
    }

    public static function canChange(ReportDefinition $d, User $user): bool
    {
        return $d->created_by === $user->id || Gate::allows('logbook.manage');
    }

    /**
     * @param  array<string, mixed>  $data  name, view, filters, period, options, shared
     */
    public static function save(?ReportDefinition $d, array $data, User $by): ReportDefinition
    {
        $valid = Validator::make($data, [
            'name' => ['required', 'string', 'max:120'],
            'view' => ['required', Rule::in(ReportController::VIEWS)],
            'filters' => ['nullable', 'array'],
            'period' => ['required', Rule::in(array_keys(self::PERIODS))],
            'options' => ['nullable', 'array'],
            'options.month' => ['nullable', 'date_format:Y-m'],
            'options.field' => ['nullable', 'string', 'max:64'],
            'shared' => ['boolean'],
        ], ['name.required' => 'Give the report a name.'])->validate();
        // Only known filters are kept, each checked as the page checks it.
        $filters = Validator::make(is_array($valid['filters'] ?? null) ? $valid['filters'] : [], Reports::rules())->validate();
        $filters = array_filter($filters, fn ($v) => $v !== null && $v !== '' && $v !== false);
        if ($valid['period'] !== 'fixed') {
            unset($filters['from'], $filters['to']);
        }
        $options = array_filter(is_array($valid['options'] ?? null) ? array_intersect_key($valid['options'], array_flip(['month', 'field'])) : [], fn ($v) => $v !== null && $v !== '');

        $d ??= new ReportDefinition(['created_by' => $by->id]);
        $new = ! $d->exists;
        $d->fill([
            'name' => trim((string) $valid['name']), 'view' => $valid['view'], 'filters' => $filters, 'period' => $valid['period'],
            'options' => $options === [] ? null : $options, 'shared' => (bool) ($valid['shared'] ?? false),
        ])->save();
        AuditTrail::record($new ? 'report.saved' : 'report.updated', $d, $by, ['name' => $d->name, 'view' => $d->view, 'shared' => $d->shared]);

        return $d;
    }

    public static function remove(ReportDefinition $d, User $by): void
    {
        AuditTrail::record('report.removed', $d, $by, ['name' => $d->name]);
        $d->delete();
    }

    /**
     * The Reports query that opens a definition today.
     *
     * @return array<string, mixed>
     */
    public static function query(ReportDefinition $d, ?CarbonImmutable $now = null): array
    {
        $today = ($now ?? CarbonImmutable::now())->setTimezone(Workspace::current()->timezone ?? 'UTC')->startOfDay();
        [$from, $to] = match ($d->period) {
            'today' => [$today, $today],
            'last_7' => [$today->subDays(6), $today],
            'last_30' => [$today->subDays(29), $today],
            'this_week' => [$today->startOfWeek(CarbonImmutable::MONDAY), $today],
            'this_month' => [$today->startOfMonth(), $today],
            'last_month' => [$today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()],
            'this_year' => [$today->startOfYear(), $today],
            default => [null, null],
        };
        $filters = $d->filters ?? [];
        if ($from !== null && $to !== null) {
            $filters['from'] = $from->toDateString();
            $filters['to'] = $to->toDateString();
        }

        return [...$filters, ...($d->options ?? []), ...($d->view === 'overview' ? [] : ['view' => $d->view]), 'saved' => $d->id];
    }

    /** @return list<array<string, mixed>> for the Reports page */
    public static function present(User $user): array
    {
        return array_values(self::visible($user)->with('creator:id,name')->orderBy('name')->get()->map(fn (ReportDefinition $d) => [
            'id' => $d->id, 'name' => $d->name, 'view' => $d->view, 'period' => $d->period, 'periodLabel' => self::PERIODS[$d->period] ?? $d->period,
            'shared' => $d->shared, 'mine' => $d->created_by === $user->id, 'by' => $d->creator->name, 'canChange' => self::canChange($d, $user),
            'filters' => $d->filters ?? [], 'options' => $d->options ?? [],
        ])->all());
    }
}
