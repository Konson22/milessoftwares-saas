<?php

namespace App\Logbook;

use App\Logbook\Models\AssetHandover;
use App\Logbook\Models\AssetRequest;
use App\Logbook\Models\Branch;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\OrgDepartment;
use App\Logbook\Models\Person;
use App\Logbook\Models\PolicyException;
use App\Logbook\Models\ResourceAssignment;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\Models\ResourceSubcategory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The main account and branch dashboards (ADR-0040 O5, brief §20).
 *
 * One pass over the assets the member reaches (optionally one branch), so
 * every figure reconciles with the register and no asset is counted twice:
 * each asset has exactly one assignment (staff, office, store, place,
 * department, or none = unallocated) and exactly one derived status; the
 * two are reported apart because an assigned asset may also be under
 * repair. Each figure carries the asset-list filter it stands for.
 */
final class OrgDashboard
{
    /** @return array<string, mixed> */
    public static function build(?string $branchId): array
    {
        $today = Assignments::today();
        /** @var Collection<int, LogResource> $assets */
        $assets = Assets::visible()->where('kind', 'asset')->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))->get();
        $ids = $assets->pluck('id');
        $statuses = AssetStatus::forMany($assets);
        $custody = ResourceAssignment::query()->where('role', 'custodian')->whereIn('log_resource_id', $ids)->whereNull('ended_at')
            ->whereDate('starts_on', '<=', $today)->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today))
            ->get()->keyBy('log_resource_id');
        $kinds = Location::query()->pluck('kind', 'id');

        // One assignment per asset; a store by custody, or unallocated and kept in a store.
        $assignment = [];
        foreach ($assets as $a) {
            $c = $custody->get($a->id);
            $assignment[$a->id] = $c !== null ? ($c->assignment_type ?? 'staff') : 'unallocated';
        }
        $inStore = $assets->filter(fn (LogResource $a) => $assignment[$a->id] === 'store'
            || ($assignment[$a->id] === 'unallocated' && $a->location_id !== null && ($kinds[$a->location_id] ?? null) === 'store'));
        $active = $assets->filter(fn (LogResource $a) => ! in_array($statuses[$a->id] ?? '', ['retired', 'disposed'], true));
        $count = fn (string $status) => count(array_filter($statuses, fn ($s) => $s === $status));
        $assigned = fn (string $type) => $active->filter(fn (LogResource $a) => $assignment[$a->id] === $type)->count();

        $offices = Location::query()->whereIn('kind', ['office', 'room'])->where('active', true)->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId));
        $reach = Assets::visible()->select('id');
        $branchReach = fn ($q, string $column = 'resource_id') => $branchId !== null ? $q->whereIn($column, $ids) : $q->whereIn($column, $reach);

        return [
            'organization' => [
                ['key' => 'branches', 'label' => 'Branches', 'value' => $branchId !== null ? 1 : Branch::query()->where('status', 'active')->count(), 'link' => null],
                ['key' => 'offices', 'label' => 'Offices', 'value' => $offices->count(), 'link' => null],
                ['key' => 'departments', 'label' => 'Departments', 'value' => OrgDepartment::query()->where('status', 'active')
                    ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))->count(), 'link' => null],
                ['key' => 'staff', 'label' => 'Staff', 'value' => Person::query()->whereNotIn('employment_status', Person::GONE)
                    ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))->count(), 'link' => null],
                ['key' => 'assets', 'label' => 'Assets in use', 'value' => $active->count(), 'link' => []],
            ],
            // Who or what holds them (current assets: not retired or disposed).
            'assignment' => [
                ['key' => 'office', 'label' => 'Assigned to offices', 'value' => $assigned('office'), 'link' => ['assignment' => 'office']],
                ['key' => 'staff', 'label' => 'Assigned to staff', 'value' => $assigned('staff'), 'link' => ['assignment' => 'staff']],
                ['key' => 'unallocated', 'label' => 'Unallocated', 'value' => $assigned('unallocated') + $assigned('store'), 'link' => ['assignment' => 'unallocated']],
                ['key' => 'store', 'label' => 'Of which in stores', 'value' => $inStore->intersectByKeys($active)->count(), 'link' => ['assignment' => 'unallocated']],
                ['key' => 'other', 'label' => 'Departments and other places', 'value' => $assigned('department') + $assigned('location'), 'link' => null],
            ],
            // What state they are in (an assigned asset may also be under repair).
            'status' => [
                ['key' => 'in_transit', 'label' => 'In transit', 'value' => $count('in_transit'), 'link' => ['assetStatus' => 'in_transit']],
                ['key' => 'under_repair', 'label' => 'Under repair', 'value' => $count('under_repair'), 'link' => ['assetStatus' => 'under_repair']],
                ['key' => 'damaged', 'label' => 'Damaged', 'value' => $count('damaged'), 'link' => ['assetStatus' => 'damaged']],
                ['key' => 'lost', 'label' => 'Missing', 'value' => $count('lost'), 'link' => ['assetStatus' => 'lost']],
                ['key' => 'retired', 'label' => 'Retired', 'value' => $count('retired'), 'link' => ['assetStatus' => 'retired']],
                ['key' => 'disposed', 'label' => 'Disposed', 'value' => $count('disposed'), 'link' => ['assetStatus' => 'disposed']],
            ],
            'work' => [
                ['key' => 'requests', 'label' => 'Pending requests', 'value' => AssetRequest::query()->whereIn('status', AssetRequest::PENDING)
                    ->when($branchId !== null, fn ($q) => $q->whereIn('department_id', OrgDepartment::query()->where('branch_id', $branchId)->select('id')))->count(), 'link' => 'requests'],
                ['key' => 'approvals', 'label' => 'Waiting for my approval', 'value' => count(Approvals::pending()), 'link' => 'approvals'],
                ['key' => 'returns', 'label' => 'Outstanding returns', 'value' => $branchReach(AssetHandover::query()->where('status', 'awaiting_receipt'), 'log_resource_id')->count(), 'link' => 'handovers'],
                ['key' => 'exceptions', 'label' => 'Active policy exceptions', 'value' => PolicyException::query()->where('status', 'approved')
                    ->whereDate('effective_from', '<=', $today)->whereDate('expires_on', '>=', $today)->count(), 'link' => 'policy-exceptions'],
                ['key' => 'warranties', 'label' => 'Warranties ending in 60 days', 'value' => $active->filter(fn (LogResource $a) => $a->warranty_expires_on !== null
                    && $a->warranty_expires_on->toDateString() >= $today && $a->warranty_expires_on->toDateString() <= CarbonImmutable::parse($today)->addDays(60)->toDateString())->count(),
                    'link' => 'reports/center/warranty_expiry'],
                ['key' => 'maintenance', 'label' => 'Maintenance due in 30 days', 'value' => $branchReach(Maintenance::query()->whereIn('status', Maintenance::OPEN)
                    ->whereNotNull('due_on')->whereDate('due_on', '<=', CarbonImmutable::parse($today)->addDays(30)->toDateString()))->count(), 'link' => 'maintenance'],
            ],
            'breakdowns' => self::breakdowns($active, $assignment, $statuses, $custody),
        ];
    }

    /**
     * @param  Collection<int, LogResource>  $assets
     * @param  array<string, string>  $assignment
     * @param  array<string, string>  $statuses
     * @param  Collection<string, ResourceAssignment>  $custody
     * @return list<array{key: string, title: string, rows: list<array{label: string, value: int, link: array<string, string>|null}>}>
     */
    private static function breakdowns(Collection $assets, array $assignment, array $statuses, Collection $custody): array
    {
        $group = function (string $key, string $title, callable $of, array $names, ?string $filter) use ($assets): array {
            $counts = [];
            foreach ($assets as $a) {
                $k = (string) ($of($a) ?? '');
                $counts[$k] = ($counts[$k] ?? 0) + 1;
            }
            arsort($counts);
            $rows = [];
            foreach ($counts as $k => $n) {
                $rows[] = ['label' => $k === '' ? 'None' : ($names[$k] ?? $k), 'value' => $n, 'link' => $filter !== null && $k !== '' ? [$filter => (string) $k] : null];
            }

            return ['key' => $key, 'title' => $title, 'rows' => $rows];
        };
        $places = Location::query()->with('parent.parent')->get()->mapWithKeys(fn (Location $l) => [$l->id => $l->path()])->all();

        return [
            $group('branch', 'By branch', fn (LogResource $a) => $a->branch_id, Branch::query()->pluck('name', 'id')->all(), 'branch'),
            $group('office', 'By office (assigned to it)', fn (LogResource $a) => ($c = $custody->get($a->id)) !== null && $c->assignment_type === 'office' ? $c->location_id : null, $places, 'office'),
            $group('department', 'By department', fn (LogResource $a) => $a->department_id, Departments::names(), null),
            $group('category', 'By category', fn (LogResource $a) => $a->category_id, ResourceCategory::query()->pluck('name', 'id')->all(), 'category'),
            $group('subcategory', 'By subcategory', fn (LogResource $a) => $a->subcategory_id, ResourceSubcategory::query()->pluck('name', 'id')->all(), null),
            $group('assignment', 'By assignment', fn (LogResource $a) => $assignment[$a->id] === 'store' ? 'unallocated' : $assignment[$a->id],
                ['staff' => 'Staff', 'office' => 'Office', 'unallocated' => 'Unallocated', 'location' => 'Other places', 'department' => 'Department'], 'assignment'),
            $group('status', 'By status', fn (LogResource $a) => $statuses[$a->id] ?? null, AssetStatus::STATUSES, 'assetStatus'),
            $group('condition', 'By condition', fn (LogResource $a) => $a->condition, LogResource::CONDITIONS, null),
            $group('ownership', 'By ownership', fn (LogResource $a) => $a->ownership_type, LogResource::OWNERSHIP, null),
        ];
    }
}
