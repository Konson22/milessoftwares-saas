<?php

namespace App\Http\Controllers;

use App\Logbook\Access;
use App\Logbook\AssetAvailability;
use App\Logbook\BookingPolicies;
use App\Logbook\Departments;
use App\Logbook\Models\BookingPolicy;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\LogSheet;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\ResourceCategories;
use App\Models\WorkspaceMember;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Booking rules per category and asset, and what the asset page and the
 * calendar see of an asset's availability (ADR-0036 phase 1).
 */
class BookingPolicyController extends Controller
{
    public function index(): Response
    {
        abort_unless(BookingPolicies::configures(), 403);
        $policies = BookingPolicy::query()->with('resource:id,code,name')->get();
        $byCategory = $policies->whereNotNull('category_id')->keyBy('category_id');
        $counts = LogResource::query()->where('kind', 'asset')->whereNotIn('lifecycle_stage', ['disposed', 'retired'])
            ->toBase()->select(['category_id as k'])->selectRaw('count(*) as n')->groupBy('category_id')->pluck('n', 'k');

        return Inertia::render('resources/booking', [
            'categories' => ResourceCategories::all(false)->map(fn (ResourceCategory $c) => [
                'id' => $c->id, 'name' => $c->name, 'assets' => (int) ($counts[$c->id] ?? 0),
                'policy' => ($p = $byCategory->get($c->id)) !== null ? BookingPolicies::present($p) : null,
            ])->values()->all(),
            'assets' => $policies->whereNotNull('log_resource_id')->filter(fn (BookingPolicy $p) => $p->resource !== null)
                ->sortBy(fn (BookingPolicy $p) => $p->resource?->code)
                ->map(fn (BookingPolicy $p) => ['id' => $p->log_resource_id, 'label' => $p->resource?->label(), 'policy' => BookingPolicies::present($p)])
                ->values()->all(),
            'options' => self::options(),
        ]);
    }

    public function updateCategory(Request $request, string $category): RedirectResponse
    {
        $category = ResourceCategory::query()->findOrFail($category);
        BookingPolicies::save($category, $request->all(), $this->user());

        return back()->with('success', "Booking rule for {$category->name} saved.");
    }

    public function destroyCategory(string $category): RedirectResponse
    {
        $category = ResourceCategory::query()->findOrFail($category);
        BookingPolicies::remove($category, $this->user());

        return back()->with('success', "{$category->name} is no longer booked.");
    }

    public function updateAsset(Request $request, string $resource): RedirectResponse
    {
        $resource = LogResource::query()->where('kind', 'asset')->findOrFail($resource);
        BookingPolicies::save($resource, $request->all(), $this->user());

        return back()->with('success', "Booking rule for {$resource->label()} saved.");
    }

    public function destroyAsset(string $resource): RedirectResponse
    {
        $resource = LogResource::query()->findOrFail($resource);
        BookingPolicies::remove($resource, $this->user());

        return back()->with('success', "{$resource->label()} follows its category's rule again.");
    }

    /** Holds on one asset over a period (the calendar, phase 2), within reach of the viewer. */
    public function availability(Request $request, string $resource): JsonResponse
    {
        abort_unless(AssetAvailability::views(), 403);
        $resource = LogResource::query()->findOrFail($resource);
        $from = AssetAvailability::moment($request->query('from').' 00:00') ?? CarbonImmutable::now()->startOfDay();
        $to = AssetAvailability::moment($request->query('to').' 00:00') ?? $from->addDays(31);
        if ($to->lte($from) || $from->diffInDays($to) > 92) {
            abort(422, 'Ask for at most three months.');
        }

        return response()->json(['holds' => AssetAvailability::redact(AssetAvailability::timeline($resource, $from, $to))]);
    }

    /**
     * The asset page's Bookings tab: whether it can be used now, what holds
     * it in the next 30 days, and its booking rule. Null without access.
     *
     * @return array<string, mixed>|null
     */
    public static function forAsset(LogResource $resource): ?array
    {
        if ($resource->kind !== 'asset' || ! AssetAvailability::views()) {
            return null;
        }
        $summary = AssetAvailability::summary($resource);
        $own = BookingPolicy::query()->where('log_resource_id', $resource->id)->first();
        $category = $own === null && $resource->category_id !== null ? BookingPolicy::query()->where('category_id', $resource->category_id)->first() : null;
        $configures = BookingPolicies::configures();

        return [
            'free' => $summary['free'],
            'reasons' => $summary['reasons'],
            'holds' => AssetAvailability::redact($summary['holds']),
            'rule' => [
                'from' => $own !== null ? 'asset' : ($category !== null ? 'category' : null),
                'category' => $resource->category?->name,
                'policy' => ($p = $own ?? $category) !== null ? BookingPolicies::present($p) : null,
            ],
            'checkouts' => CheckoutController::forAsset($resource),
            'canConfigure' => $configures,
            'options' => $configures ? self::options() : null,
        ];
    }

    /** @return array<string, mixed> */
    private static function options(): array
    {
        $names = Departments::names();

        return [
            'usages' => array_map(fn ($v, $l) => ['value' => $v, 'label' => $l], array_keys(BookingPolicy::USAGES), BookingPolicy::USAGES),
            'departments' => array_map(fn ($v, $l) => ['value' => $v, 'label' => $l], array_keys($names), $names),
            'roles' => array_map(fn ($v, $l) => ['value' => $v, 'label' => $l], array_keys(BookingPolicies::roleNames()), BookingPolicies::roleNames()),
            'sheets' => LogSheet::query()->orderBy('code')->get(['id', 'code', 'name'])
                ->map(fn (LogSheet $s) => ['value' => $s->id, 'label' => "{$s->code} · {$s->name}"])->values()->all(),
            'members' => WorkspaceMember::options(),
        ];
    }
}
