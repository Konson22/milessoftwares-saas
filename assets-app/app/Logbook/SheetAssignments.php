<?php

namespace App\Logbook;

use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\LogSheet;
use App\Logbook\Models\Person;
use App\Logbook\Models\ResourceAssignment;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\Models\Schedule;
use App\Logbook\Models\SheetAssignment;
use App\Logbook\Models\Shift;
use App\Models\User;
use App\Models\WorkspaceMember;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Log sheet assignments and responsibility models (ADR-0037 A9).
 *
 * An assignment says who a sheet is for on which days: people (a person,
 * a department, a position, the custodians or operators of its assets),
 * assets (one, a category, those at a location) or a shift. A schedule's
 * responsibility then says how expected entries are made from them:
 *
 * - shared: one per time; its responsible person completes it if it names
 *   one (today's behaviour), else any assigned person (anyone who writes
 *   on the sheet when nobody is assigned);
 * - individual: one per assigned person, each their own;
 * - asset: one per asset (the schedule's own, else the assigned assets,
 *   else the sheet's linked assets);
 * - department: one per assigned department, met by any member of it;
 * - shift: one per assigned shift (every active shift of the logbook when
 *   none is), met by an entry recorded in that shift.
 *
 * People allowed to write is still decided by logbook access: an
 * assignment narrows who an expected entry is for, never who may write.
 */
final class SheetAssignments
{
    public const RESPONSIBILITIES = [
        'shared' => 'Shared: one expected entry, any assigned person completes it',
        'individual' => 'Individual: each assigned person completes their own',
        'asset' => 'Per asset: one expected entry for each asset',
        'department' => 'Per department: each assigned department completes one',
        'shift' => 'Per shift: one expected entry for each shift',
    ];

    /** @param  array<string, mixed>  $data  target_type, target_id, starts_on, ends_on, note */
    public static function add(LogSheet $sheet, array $data, User $by): SheetAssignment
    {
        abort_unless(Access::manages(), 403, 'Only Logsheet managers assign log sheets.');
        $type = is_string($data['target_type'] ?? null) ? $data['target_type'] : '';
        $id = is_string($data['target_id'] ?? null) && $data['target_id'] !== '' ? $data['target_id'] : null;
        $errors = [];
        if (! array_key_exists($type, SheetAssignment::TYPES)) {
            $errors['target_type'] = 'Choose who or what the sheet is for.';
        } elseif (in_array($type, ['custodian', 'operator'], true)) {
            $id = null;
        } elseif ($id === null || ! self::exists($type, $id, $sheet)) {
            $errors['target_id'] = 'Choose one of this workspace.';
        }
        $starts = self::day($data['starts_on'] ?? null) ?? Assignments::today();
        $ends = self::day($data['ends_on'] ?? null);
        if (($data['ends_on'] ?? null) && $ends === null) {
            $errors['ends_on'] = 'Give the last day as a date.';
        } elseif ($ends !== null && $ends < $starts) {
            $errors['ends_on'] = 'The last day comes after the first.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $same = SheetAssignment::query()->where('log_sheet_id', $sheet->id)->where('target_type', $type)->where('target_id', $id)
            ->whereNull('ended_at')->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $starts))
            ->when($ends !== null, fn ($q) => $q->whereDate('starts_on', '<=', $ends))->exists();
        if ($same) {
            throw ValidationException::withMessages(['target_id' => 'It is already assigned over those days.']);
        }

        return DB::transaction(function () use ($sheet, $type, $id, $starts, $ends, $data, $by) {
            $row = SheetAssignment::query()->create([
                'log_sheet_id' => $sheet->id, 'target_type' => $type, 'target_id' => $id, 'starts_on' => $starts, 'ends_on' => $ends,
                'note' => is_string($data['note'] ?? null) && trim($data['note']) !== '' ? mb_substr(trim($data['note']), 0, 300) : null,
                'created_by' => $by->id,
            ]);
            AuditTrail::record('sheet.assigned', $sheet, $by, ['to' => self::label($row), 'from' => $starts, 'until' => $ends]);

            return $row;
        });
    }

    /** Ends an assignment today (or removes one that has not started): the row stays as history. */
    public static function end(SheetAssignment $row, User $by): SheetAssignment
    {
        abort_unless(Access::manages(), 403, 'Only Logsheet managers assign log sheets.');
        if ($row->ended_at !== null) {
            return $row;
        }
        $today = Assignments::today();
        $last = $row->starts_on->toDateString() > $today ? $row->starts_on->toDateString() : CarbonImmutable::parse($today)->subDay()->toDateString();
        $row->forceFill([
            'ends_on' => max($last, $row->starts_on->toDateString()), 'ended_by' => $by->id, 'ended_at' => now(),
        ])->save();
        AuditTrail::record('sheet.unassigned', LogSheet::query()->findOrFail($row->log_sheet_id), $by, ['to' => self::label($row)]);

        return $row;
    }

    /**
     * Assignments of a sheet in force on a day.
     *
     * @return Collection<int, SheetAssignment>
     */
    public static function onDay(string $sheetId, string $day): Collection
    {
        return SheetAssignment::query()->where('log_sheet_id', $sheetId)->whereDate('starts_on', '<=', $day)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $day))->get();
    }

    /**
     * The people a sheet is assigned to on a day (user ids), in a stable order.
     *
     * @param  Collection<int, SheetAssignment>|null  $rows
     * @return list<string>
     */
    public static function people(string $sheetId, string $day, ?Collection $rows = null): array
    {
        $rows ??= self::onDay($sheetId, $day);
        $ids = [];
        foreach ($rows as $row) {
            $ids = [...$ids, ...match ($row->target_type) {
                'user' => [(string) $row->target_id],
                'department' => self::members('department_id', (string) $row->target_id),
                'position' => self::members('position_id', (string) $row->target_id),
                'custodian', 'operator' => self::keepers($row->target_type, self::assets($sheetId, $day, $rows), $day),
                default => [],
            }];
        }
        $ids = array_values(array_unique(array_filter($ids)));
        sort($ids);

        return $ids;
    }

    /**
     * The assets a sheet is for on a day: assigned ones (an asset, a
     * category, a location), else those linked to the sheet.
     *
     * @param  Collection<int, SheetAssignment>|null  $rows
     * @return list<string>
     */
    public static function assets(string $sheetId, string $day, ?Collection $rows = null): array
    {
        $rows ??= self::onDay($sheetId, $day);
        $named = $rows->whereIn('target_type', SheetAssignment::ASSETS);
        if ($named->isEmpty()) {
            $ids = SheetAssets::linkedIds($sheetId);
        } else {
            $ids = LogResource::query()->where('kind', 'asset')->whereNotIn('lifecycle_stage', ['disposed', 'retired'])
                ->where(function ($q) use ($named) {
                    $q->whereIn('id', $named->where('target_type', 'asset')->pluck('target_id'))
                        ->orWhereIn('category_id', $named->where('target_type', 'category')->pluck('target_id'))
                        ->orWhereIn('location_id', $named->where('target_type', 'location')->pluck('target_id'));
                })->pluck('id')->map(fn ($id) => (string) $id)->all();
        }
        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    /**
     * What a schedule expects on a day, one subject per expected entry.
     *
     * @return list<array{key: string, responsible: string|null, resource: string|null, department: string|null, shift: string|null, assignees: list<string>}>
     */
    public static function subjects(Schedule $schedule, string $day): array
    {
        $rows = self::onDay($schedule->log_sheet_id, $day);
        $people = self::people($schedule->log_sheet_id, $day, $rows);
        $base = ['responsible' => $schedule->responsible_id, 'resource' => $schedule->resource_id, 'department' => null, 'shift' => null];

        return match ($schedule->responsibility ?? 'shared') {
            'individual' => array_map(fn (string $u) => [...$base, 'key' => "u:{$u}", 'responsible' => $u, 'assignees' => []],
                $people !== [] ? $people : ($schedule->responsible_id !== null ? [$schedule->responsible_id] : [])),
            'asset' => array_map(fn (string $r) => [...$base, 'key' => "r:{$r}", 'resource' => $r, 'assignees' => $schedule->responsible_id !== null ? [] : $people],
                $schedule->resource_id !== null ? [$schedule->resource_id] : self::assets($schedule->log_sheet_id, $day, $rows)),
            'department' => array_map(fn (string $d) => [...$base, 'key' => "d:{$d}", 'responsible' => null, 'department' => $d, 'assignees' => self::members('department_id', $d)],
                array_values(array_unique($rows->where('target_type', 'department')->pluck('target_id')->map(fn ($id) => (string) $id)->all()))),
            'shift' => array_map(fn (string $s) => [...$base, 'key' => "s:{$s}", 'shift' => $s, 'assignees' => $schedule->responsible_id !== null ? [] : $people],
                self::shifts($schedule, $rows)),
            default => [[...$base, 'key' => '', 'assignees' => $schedule->responsible_id !== null ? [] : $people]],
        };
    }

    /** "Grace Poni", "Department: Clinic", "The custodians of its assets". */
    public static function label(SheetAssignment $row): string
    {
        $id = (string) $row->target_id;

        return match ($row->target_type) {
            'user' => Tasks::name($id),
            'department' => 'Department: '.(Departments::names()[$id] ?? 'removed'),
            'position' => 'Position: '.(Personnel::positionNames()[$id] ?? 'removed'),
            'location' => 'Assets at '.(Location::query()->find($id)?->path() ?? 'a removed location'),
            'asset' => LogResource::query()->find($id)?->label() ?? 'A removed asset',
            'category' => 'Category: '.(ResourceCategory::query()->whereKey($id)->value('name') ?? 'removed'),
            'shift' => 'Shift: '.(Shift::query()->whereKey($id)->value('name') ?? 'removed'),
            default => SheetAssignment::TYPES[$row->target_type],
        };
    }

    // ---- Internals ----

    /** @return list<string> user ids of people records in a department or position */
    private static function members(string $column, string $id): array
    {
        return array_values(Person::query()->where($column, $id)->whereNotNull('user_id')->whereNotIn('employment_status', Person::INACTIVE)
            ->pluck('user_id')->map(fn ($u) => (string) $u)->all());
    }

    /**
     * @param  list<string>  $assetIds
     * @return list<string>
     */
    private static function keepers(string $role, array $assetIds, string $day): array
    {
        if ($assetIds === []) {
            return [];
        }

        return array_values(ResourceAssignment::query()->whereIn('log_resource_id', $assetIds)->where('role', $role === 'custodian' ? 'custodian' : 'operator')
            ->whereNotNull('user_id')->whereDate('starts_on', '<=', $day)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $day))
            ->pluck('user_id')->map(fn ($u) => (string) $u)->all());
    }

    /**
     * @param  Collection<int, SheetAssignment>  $rows
     * @return list<string>
     */
    private static function shifts(Schedule $schedule, Collection $rows): array
    {
        $named = $rows->where('target_type', 'shift')->pluck('target_id')->map(fn ($id) => (string) $id)->all();
        $ids = $named !== [] ? $named : Shift::query()->where('active', true)
            ->where(fn ($q) => $q->whereNull('logbook_id')->orWhere('logbook_id', $schedule->logbook_id))
            ->pluck('id')->map(fn ($id) => (string) $id)->all();
        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    private static function exists(string $type, string $id, LogSheet $sheet): bool
    {
        return match ($type) {
            'user' => WorkspaceMember::query()->ofUser($id)->exists(),
            'department' => array_key_exists($id, Departments::names()),
            'position' => array_key_exists($id, Personnel::positionNames()),
            'location' => Location::query()->whereKey($id)->where('active', true)->exists(),
            'asset' => LogResource::query()->whereKey($id)->where('kind', 'asset')->exists(),
            'category' => ResourceCategory::query()->whereKey($id)->exists(),
            'shift' => Shift::query()->whereKey($id)->where('active', true)
                ->where(fn ($q) => $q->whereNull('logbook_id')->orWhere('logbook_id', $sheet->logbook_id))->exists(),
            default => false,
        };
    }

    private static function day(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }
}
