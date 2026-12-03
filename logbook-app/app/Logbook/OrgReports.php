<?php

namespace App\Logbook;

use App\Logbook\Models\AssetMovement;
use App\Logbook\Models\Branch;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Person;
use App\Logbook\Models\ResourceAssignment;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\Models\ResourceSubcategory;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The organization, assignment and movement reports of ADR-0040 O5 (brief
 * §21), part of the reporting centre. Filters: branch (the asset's
 * accountable branch) and subject (the office, store or staff member a
 * statement is about), beside the centre's from/to/status/search. Like
 * every centre report they read the records inside the viewer's reach.
 * Money is totalled per currency only; currencies are never added up.
 */
final class OrgReports
{
    /**
     * @return array<string, array{group: string, title: string, columns: array<string, string>, rows: Closure, subject?: string}>
     */
    public static function reports(): array
    {
        $date = fn (?CarbonImmutable $d): ?string => $d?->toDateString();
        $branchNames = fn (): array => Branch::query()->pluck('name', 'id')->all();
        $assignmentColumns = ['asset' => 'Asset', 'subcategory' => 'Subcategory', 'holder' => 'Assigned to', 'accountable' => 'Accountable custodian',
            'branch' => 'Branch', 'from' => 'Since', 'due' => 'Due back', 'condition' => 'Condition'];
        $assignmentRow = function (ResourceAssignment $a) use ($date, $branchNames): array {
            static $branches = null, $subs = null;
            $branches ??= $branchNames();
            $subs ??= ResourceSubcategory::query()->pluck('name', 'id')->all();

            return [
                'asset' => $a->resource->label(), 'subcategory' => $subs[(string) $a->resource->subcategory_id] ?? null, 'holder' => $a->holder(),
                'accountable' => $a->assignment_type === 'staff' ? $a->holder() : $a->accountable?->name,
                'branch' => $branches[(string) $a->resource->branch_id] ?? null, 'from' => $date($a->starts_on), 'due' => $date($a->expected_return_on),
                'to' => $date($a->ends_on), 'condition' => LogResource::CONDITIONS[$a->resource->condition ?? ''] ?? null,
                'type' => Movements::SIDES[$a->assignment_type ?? ''] ?? null,
            ];
        };
        $assetColumns = ['asset' => 'Asset', 'category' => 'Category', 'subcategory' => 'Subcategory', 'branch' => 'Branch', 'location' => 'Location',
            'condition' => 'Condition', 'status' => 'Status'];

        return [
            // Organization.
            'branch_summary' => ['group' => 'Organization', 'title' => 'Branch summary',
                'columns' => ['branch' => 'Branch', 'offices' => 'Offices', 'stores' => 'Stores', 'staff' => 'Staff', 'assets' => 'Assets in use',
                    'office' => 'Assigned to offices', 'person' => 'Assigned to staff', 'unallocated' => 'Unallocated', 'transit' => 'In transit', 'repair' => 'Under repair'],
                'rows' => function (array $f) {
                    [$assets, $assignment, $statuses] = self::snapshot($f);
                    $rows = [];
                    foreach (Branch::query()->orderByDesc('is_main')->orderBy('name')->get() as $b) {
                        if (! MemberScopes::reachesBranch($b->id) || (($f['branch'] ?? null) !== null && $f['branch'] !== $b->id)) {
                            continue;
                        }
                        $mine = $assets->where('branch_id', $b->id);
                        $type = fn (array $types) => $mine->filter(fn (LogResource $a) => in_array($assignment[$a->id], $types, true))->count();
                        $state = fn (string $s) => $mine->filter(fn (LogResource $a) => ($statuses[$a->id] ?? null) === $s)->count();
                        $rows[] = [
                            'branch' => $b->name.($b->is_main ? ' (main)' : ''),
                            'offices' => Location::query()->where('branch_id', $b->id)->whereIn('kind', ['office', 'room'])->count(),
                            'stores' => Location::query()->where('branch_id', $b->id)->where('kind', 'store')->count(),
                            'staff' => Person::query()->where('branch_id', $b->id)->whereNotIn('employment_status', Person::GONE)->count(),
                            'assets' => $mine->count(), 'office' => $type(['office']), 'person' => $type(['staff']), 'unallocated' => $type(['unallocated', 'store']),
                            'transit' => $state('in_transit'), 'repair' => $state('under_repair'),
                        ];
                    }

                    return $rows;
                }],
            'office_summary' => ['group' => 'Organization', 'title' => 'Office summary',
                'columns' => ['office' => 'Office', 'branch' => 'Branch', 'type' => 'Office type', 'responsible' => 'Responsible', 'assigned' => 'Assigned to the office',
                    'staffAssets' => 'Staff assets kept there', 'staff' => 'Staff based there'],
                'rows' => function (array $f) use ($branchNames) {
                    [$assets, $assignment, , $custody] = self::snapshot($f);
                    $branches = $branchNames();

                    return Location::query()->with(['parent.parent', 'responsible'])->whereIn('kind', ['office', 'room'])
                        ->when($f['branch'] ?? null, fn ($q, $b) => $q->where('branch_id', $b))->orderBy('name')->get()
                        ->filter(fn (Location $l) => $l->branch_id === null || MemberScopes::reachesBranch($l->branch_id))
                        ->map(fn (Location $l) => [
                            'office' => $l->path(), 'branch' => $branches[(string) $l->branch_id] ?? null, 'type' => Location::OFFICE_TYPES[$l->office_type ?? ''] ?? null,
                            'responsible' => $l->responsible?->name,
                            'assigned' => $custody->filter(fn (ResourceAssignment $c) => $c->assignment_type === 'office' && $c->location_id === $l->id)->count(),
                            'staffAssets' => $assets->filter(fn (LogResource $a) => $a->location_id === $l->id && $assignment[$a->id] === 'staff')->count(),
                            'staff' => Person::query()->where('office_id', $l->id)->whereNotIn('employment_status', Person::GONE)->count(),
                        ])->values()->all();
                }],
            'department_summary' => ['group' => 'Organization', 'title' => 'Department summary',
                'columns' => ['department' => 'Department', 'assets' => 'Assets in use', 'person' => 'Assigned to staff', 'office' => 'Assigned to offices', 'unallocated' => 'Unallocated', 'staff' => 'Staff'],
                'rows' => function (array $f) {
                    [$assets, $assignment] = self::snapshot($f);
                    $rows = [];
                    foreach (Departments::names() as $id => $name) {
                        $mine = $assets->where('department_id', $id);
                        $type = fn (array $types) => $mine->filter(fn (LogResource $a) => in_array($assignment[$a->id], $types, true))->count();
                        $rows[] = ['department' => $name, 'assets' => $mine->count(), 'person' => $type(['staff']), 'office' => $type(['office']),
                            'unallocated' => $type(['unallocated', 'store']),
                            'staff' => Person::query()->where('department_id', $id)->whereNotIn('employment_status', Person::GONE)->count()];
                    }

                    return $rows;
                }],
            'staff_summary' => ['group' => 'Organization', 'title' => 'Staff summary',
                'columns' => ['staff' => 'Staff member', 'job' => 'Job title', 'branch' => 'Branch', 'office' => 'Office', 'status' => 'Status',
                    'held' => 'Assets held personally', 'accountable' => 'Accountable for (offices)', 'overdue' => 'Overdue returns'],
                'rows' => function (array $f) use ($branchNames) {
                    [, , , $custody] = self::snapshot($f);
                    $branches = $branchNames();
                    $today = Assignments::today();

                    return Person::query()->with('office')->whereNotIn('employment_status', Person::GONE)
                        ->when($f['branch'] ?? null, fn ($q, $b) => $q->where('branch_id', $b))->orderBy('name')->get()
                        ->filter(fn (Person $p) => $p->branch_id === null || MemberScopes::reachesBranch($p->branch_id))
                        ->map(function (Person $p) use ($custody, $branches, $today) {
                            $held = $custody->filter(fn (ResourceAssignment $c) => ($c->person_id !== null && $c->person_id === $p->id) || ($p->user_id !== null && $c->user_id === $p->user_id));

                            return [
                                'staff' => $p->name, 'job' => $p->job_title, 'branch' => $branches[(string) $p->branch_id] ?? null, 'office' => $p->office?->name,
                                'status' => Person::LABELS[$p->employment_status] ?? $p->employment_status, 'held' => $held->count(),
                                'accountable' => $custody->where('accountable_person_id', $p->id)->count(),
                                'overdue' => $held->filter(fn (ResourceAssignment $c) => $c->expected_return_on !== null && $c->expected_return_on->toDateString() < $today)->count(),
                            ];
                        })->values()->all();
                }],

            // Assets.
            'assets_by_subcategory' => ['group' => 'Asset reports', 'title' => 'Assets by subcategory',
                'columns' => ['category' => 'Category', 'subcategory' => 'Subcategory', 'assets' => 'Assets in use', 'person' => 'Assigned to staff', 'office' => 'Assigned to offices', 'unallocated' => 'Unallocated'],
                'rows' => function (array $f) {
                    [$assets, $assignment] = self::snapshot($f);
                    $categories = ResourceCategory::query()->pluck('name', 'id')->all();
                    $subs = ResourceSubcategory::query()->get()->keyBy('id');
                    $rows = [];
                    foreach ($assets->groupBy(fn (LogResource $a) => $a->category_id.'|'.$a->subcategory_id) as $group) {
                        $first = $group->first();
                        $type = fn (array $types) => $group->filter(fn (LogResource $a) => in_array($assignment[$a->id], $types, true))->count();
                        $rows[] = ['category' => $categories[(string) $first?->category_id] ?? 'No category', 'subcategory' => ($subs->get((string) $first?->subcategory_id)->name ?? 'None'),
                            'assets' => $group->count(), 'person' => $type(['staff']), 'office' => $type(['office']), 'unallocated' => $type(['unallocated', 'store'])];
                    }
                    usort($rows, fn ($a, $b) => [$a['category'], $a['subcategory']] <=> [$b['category'], $b['subcategory']]);

                    return $rows;
                }],
            'asset_value' => ['group' => 'Asset reports', 'title' => 'Asset value by currency',
                'columns' => ['category' => 'Category', 'currency' => 'Currency', 'assets' => 'Assets with a cost', 'total' => 'Purchase cost (this currency only)', 'missing' => 'Assets without a cost'],
                'rows' => function (array $f) {
                    [$assets] = self::snapshot($f);
                    $categories = ResourceCategory::query()->pluck('name', 'id')->all();
                    $rows = [];
                    // Brief §21: amounts in different currencies are never added together.
                    foreach ($assets->groupBy(fn (LogResource $a) => (string) $a->category_id) as $category => $group) {
                        foreach ($group->whereNotNull('purchase_cost')->groupBy(fn (LogResource $a) => (string) $a->purchase_currency) as $currency => $priced) {
                            $rows[] = ['category' => $categories[$category] ?? 'No category', 'currency' => $currency !== '' ? $currency : 'Not stated', 'assets' => $priced->count(),
                                'total' => number_format((float) $priced->sum(fn (LogResource $a) => (float) $a->purchase_cost), 2, '.', ''),
                                'missing' => $group->whereNull('purchase_cost')->count()];
                        }
                    }

                    return $rows;
                }],

            // Assignment.
            'assigned_to_offices' => ['group' => 'Assignment', 'title' => 'Assets assigned to offices', 'columns' => $assignmentColumns, 'subject' => 'office',
                'rows' => fn (array $f) => self::current($f)->where('assignment_type', 'office')->when($f['subject'] ?? null, fn ($q, $s) => $q->where('location_id', $s))
                    ->get()->map($assignmentRow)->values()->all()],
            'assigned_to_staff' => ['group' => 'Assignment', 'title' => 'Assets assigned to staff', 'columns' => $assignmentColumns, 'subject' => 'staff',
                'rows' => fn (array $f) => self::forStaff(self::current($f)->where('assignment_type', 'staff'), $f['subject'] ?? null)->get()->map($assignmentRow)->values()->all()],
            'staff_statement' => ['group' => 'Assignment', 'title' => 'Staff asset statement', 'subject' => 'staff',
                'columns' => ['asset' => 'Asset', 'subcategory' => 'Subcategory', 'type' => 'Assignment', 'holder' => 'Held by', 'accountable' => 'Accountable', 'from' => 'From', 'to' => 'Until', 'due' => 'Due back', 'condition' => 'Condition'],
                // Everything they held, and every office asset they answer for, current and past.
                'rows' => function (array $f) use ($assignmentRow) {
                    $person = ($f['subject'] ?? null) !== null ? Person::query()->whereKey($f['subject'])->first() : null;
                    if ($person === null) {
                        return [];
                    }

                    return self::all($f)->where(fn (Builder $q) => $q->where('person_id', $person->id)->orWhere('accountable_person_id', $person->id)
                        ->when($person->user_id !== null, fn ($w) => $w->orWhere('user_id', $person->user_id)))
                        ->orderByDesc('starts_on')->get()->map($assignmentRow)->values()->all();
                }],
            'office_statement' => ['group' => 'Assignment', 'title' => 'Office asset statement', 'subject' => 'office',
                'columns' => ['relation' => 'How it is there', 'asset' => 'Asset', 'subcategory' => 'Subcategory', 'holder' => 'Assigned to', 'accountable' => 'Accountable custodian', 'from' => 'Since', 'condition' => 'Condition'],
                // Brief §7: assets assigned to the office apart from staff assets kept in it.
                'rows' => function (array $f) use ($assignmentRow) {
                    $office = $f['subject'] ?? null;
                    if ($office === null) {
                        return [];
                    }
                    $assigned = self::current($f)->where('assignment_type', 'office')->where('location_id', $office)->get()
                        ->map(fn (ResourceAssignment $a) => ['relation' => 'Assigned to the office', ...$assignmentRow($a)]);
                    $kept = self::current($f)->where('assignment_type', 'staff')->whereHas('resource', fn ($q) => $q->where('location_id', $office))->get()
                        ->map(fn (ResourceAssignment $a) => ['relation' => 'Staff asset kept here', ...$assignmentRow($a)]);

                    return $assigned->concat($kept)->values()->all();
                }],
            'unallocated_assets' => ['group' => 'Assignment', 'title' => 'Unallocated assets', 'columns' => $assetColumns,
                'rows' => function (array $f) {
                    [$assets, $assignment, $statuses] = self::snapshot($f);

                    return self::assetRows($assets->filter(fn (LogResource $a) => in_array($assignment[$a->id], ['unallocated', 'store'], true)), $statuses);
                }],
            'store_inventory' => ['group' => 'Assignment', 'title' => 'Store inventory', 'columns' => ['store' => 'Store'] + $assetColumns, 'subject' => 'store',
                'rows' => function (array $f) {
                    [$assets, $assignment, $statuses, $custody] = self::snapshot($f);
                    $stores = Location::query()->where('kind', 'store')->pluck('name', 'id');
                    $in = $assets->filter(function (LogResource $a) use ($assignment, $custody, $stores, $f) {
                        $store = $assignment[$a->id] === 'store' ? $custody->get($a->id)?->location_id : ($assignment[$a->id] === 'unallocated' ? $a->location_id : null);

                        return $store !== null && $stores->has($store) && (($f['subject'] ?? null) === null || $f['subject'] === $store);
                    });

                    return array_map(fn (array $row) => ['store' => $stores[$row['_store']] ?? null, ...array_diff_key($row, ['_store' => true])],
                        self::assetRows($in, $statuses, fn (LogResource $a) => $assignment[$a->id] === 'store' ? (string) $custody->get($a->id)?->location_id : (string) $a->location_id));
                }],
            'custodian_accountability' => ['group' => 'Assignment', 'title' => 'Custodian accountability',
                'columns' => ['custodian' => 'Custodian', 'personal' => 'Held personally', 'offices' => 'Accountable for (offices)', 'overdue' => 'Overdue returns', 'flagged' => 'Policy flags'],
                'rows' => function (array $f) {
                    [, , , $custody] = self::snapshot($f);
                    $today = Assignments::today();
                    $rows = [];
                    foreach ($custody as $c) {
                        $who = $c->assignment_type === 'staff' ? $c->holder() : $c->accountable?->name;
                        if ($who === null) {
                            continue;
                        }
                        $rows[$who] ??= ['custodian' => $who, 'personal' => 0, 'offices' => 0, 'overdue' => 0, 'flagged' => 0];
                        $rows[$who][$c->assignment_type === 'staff' ? 'personal' : 'offices']++;
                        $rows[$who]['overdue'] += $c->expected_return_on !== null && $c->expected_return_on->toDateString() < $today ? 1 : 0;
                        $rows[$who]['flagged'] += $c->flagged_at !== null ? 1 : 0;
                    }
                    ksort($rows);

                    return array_values($rows);
                }],

            // Movements.
            'office_to_office' => ['group' => 'Movement', 'title' => 'Office-to-office movements', 'columns' => self::MOVE_COLUMNS,
                'rows' => fn (array $f) => self::moves($f, fn (Builder $q) => $q->where('path', 'office_to_office'))],
            'staff_to_staff' => ['group' => 'Movement', 'title' => 'Staff-to-staff reassignments', 'columns' => self::MOVE_COLUMNS,
                'rows' => fn (array $f) => self::moves($f, fn (Builder $q) => $q->where('path', 'staff_to_staff'))],
            'inter_branch' => ['group' => 'Movement', 'title' => 'Inter-branch transfers', 'columns' => self::MOVE_COLUMNS,
                'rows' => fn (array $f) => self::moves($f, fn (Builder $q) => $q->whereNotNull('from_branch_id')->whereNotNull('to_branch_id')->whereColumn('from_branch_id', '!=', 'to_branch_id'))],
        ];
    }

    private const MOVE_COLUMNS = ['when' => 'When', 'asset' => 'Asset', 'movement' => 'Movement', 'from' => 'From', 'to' => 'To',
        'fromBranch' => 'From branch', 'toBranch' => 'To branch', 'condition' => 'Condition', 'reason' => 'Reason', 'reference' => 'Record'];

    /**
     * Choices for a report's subject filter.
     *
     * @return array<int, array{value: string, label: string}>
     */
    public static function subjects(string $kind): array
    {
        if ($kind === 'staff') {
            return Person::query()->whereNotIn('employment_status', Person::GONE)->orderBy('name')->get()
                ->filter(fn (Person $p) => $p->branch_id === null || MemberScopes::reachesBranch($p->branch_id))
                ->map(fn (Person $p) => ['value' => $p->id, 'label' => $p->name])->values()->all();
        }

        return Location::query()->with('parent.parent')->whereIn('kind', $kind === 'store' ? ['store'] : ['office', 'room'])->where('active', true)->orderBy('name')->get()
            ->filter(fn (Location $l) => $l->branch_id === null || MemberScopes::reachesBranch($l->branch_id))
            ->map(fn (Location $l) => ['value' => $l->id, 'label' => $l->path()])->values()->all();
    }

    /**
     * Assets in use within reach (and branch), their one assignment, status and current custody.
     *
     * @param  array<string, string|null>  $f
     * @return array{0: Collection<int, LogResource>, 1: array<string, string>, 2: array<string, string>, 3: Collection<string, ResourceAssignment>}
     */
    private static function snapshot(array $f): array
    {
        $assets = self::assets($f)->get();
        $statuses = AssetStatus::forMany($assets);
        $assets = $assets->filter(fn (LogResource $a) => ! in_array($statuses[$a->id] ?? '', ['retired', 'disposed'], true))->values();
        $custody = self::current($f)->get()->keyBy('log_resource_id');
        $assignment = [];
        foreach ($assets as $a) {
            $assignment[$a->id] = ($c = $custody->get($a->id)) !== null ? ($c->assignment_type ?? 'staff') : 'unallocated';
        }

        return [$assets, $assignment, $statuses, $custody];
    }

    /**
     * @param  array<string, string|null>  $f
     * @return Builder<LogResource>
     */
    private static function assets(array $f): Builder
    {
        return Assets::visible()->where('kind', 'asset')->when($f['branch'] ?? null, fn ($q, $b) => $q->where('branch_id', $b));
    }

    /**
     * Custody of assets in reach, current and past.
     *
     * @param  array<string, string|null>  $f
     * @return Builder<ResourceAssignment>
     */
    private static function all(array $f): Builder
    {
        return ResourceAssignment::query()->where('role', 'custodian')->whereIn('log_resource_id', self::assets($f)->select('id'))
            ->with(['resource:id,code,name,branch_id,subcategory_id,condition,location_id', 'user:id,name', 'person:id,name', 'location.parent', 'accountable:id,name']);
    }

    /**
     * @param  array<string, string|null>  $f
     * @return Builder<ResourceAssignment>
     */
    private static function current(array $f): Builder
    {
        $today = Assignments::today();

        return self::all($f)->whereNull('ended_at')->whereDate('starts_on', '<=', $today)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today));
    }

    /**
     * @param  Builder<ResourceAssignment>  $query
     * @return Builder<ResourceAssignment>
     */
    private static function forStaff(Builder $query, ?string $personId): Builder
    {
        $person = $personId !== null ? Person::query()->whereKey($personId)->first() : null;

        return $person === null ? $query : $query->where(fn ($q) => $q->where('person_id', $person->id)
            ->when($person->user_id !== null, fn ($w) => $w->orWhere('user_id', $person->user_id)));
    }

    /**
     * @param  Collection<int, LogResource>  $assets
     * @param  array<string, string>  $statuses
     * @return list<array<string, mixed>>
     */
    private static function assetRows(Collection $assets, array $statuses, ?Closure $store = null): array
    {
        $categories = ResourceCategory::query()->pluck('name', 'id')->all();
        $subs = ResourceSubcategory::query()->pluck('name', 'id')->all();
        $branches = Branch::query()->pluck('name', 'id')->all();
        $places = Location::query()->with('parent.parent')->get()->mapWithKeys(fn (Location $l) => [$l->id => $l->path()])->all();

        return array_values($assets->sortBy('code')->map(fn (LogResource $a) => [
            'asset' => $a->label(), 'category' => $categories[(string) $a->category_id] ?? null, 'subcategory' => $subs[(string) $a->subcategory_id] ?? null,
            'branch' => $branches[(string) $a->branch_id] ?? null, 'location' => $places[(string) $a->location_id] ?? null,
            'condition' => LogResource::CONDITIONS[$a->condition ?? ''] ?? null, 'status' => AssetStatus::STATUSES[$statuses[$a->id] ?? ''] ?? null,
            ...($store !== null ? ['_store' => $store($a)] : []),
        ])->all());
    }

    /**
     * @param  array<string, string|null>  $f
     * @param  Closure(Builder<AssetMovement>): Builder<AssetMovement>  $where
     * @return list<array<string, mixed>>
     */
    private static function moves(array $f, Closure $where): array
    {
        $branches = Branch::query()->pluck('name', 'id')->all();
        $query = AssetMovement::query()->whereIn('log_resource_id', self::assets($f)->select('id'))->where('kind', '!=', 'correction')->with('resource:id,code,name')
            ->when($f['from'] ?? null, fn ($q, $from) => $q->where('occurred_at', '>=', $from.' 00:00:00'))
            ->when($f['to'] ?? null, fn ($q, $to) => $q->where('occurred_at', '<=', $to.' 23:59:59'));

        return array_values($where($query)->orderByDesc('occurred_at')->limit(ReportCenter::LIMIT)->get()->map(fn (AssetMovement $m) => [
            'when' => $m->occurred_at->toDateString(), 'asset' => $m->resource->label(), 'movement' => AssetMovement::KINDS[$m->kind] ?? $m->kind,
            'from' => trim(($m->from_holder ?? '').($m->from_location !== null ? " ({$m->from_location})" : '')),
            'to' => trim(($m->to_holder ?? '').($m->to_location !== null ? " ({$m->to_location})" : '')),
            'fromBranch' => $branches[(string) $m->from_branch_id] ?? null, 'toBranch' => $branches[(string) $m->to_branch_id] ?? null,
            'condition' => LogResource::CONDITIONS[$m->condition ?? ''] ?? null, 'reason' => $m->reason, 'reference' => $m->source_reference,
        ])->all());
    }
}
