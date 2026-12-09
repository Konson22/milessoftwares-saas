<?php

namespace App\Http\Controllers;

use App\Enums\BookingStatus;
use App\Enums\ResourceStatus;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\BookingLine;
use App\Models\Resource;
use App\Models\ResourceBlock;
use App\Models\User;
use App\Reports\BookingReports;
use App\Services\ResourceAvailability;
use App\Support\Clock;
use App\Support\Present;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Every figure here is counted from the database on each visit. People
 * who run resources (administrators, resource managers) see the operations
 * view, scoped to their resources; everyone else sees their own bookings.
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request, ResourceAvailability $availability): Response
    {
        /** @var User $user */
        $user = $request->user();
        $everything = $user->hasPermission('resources.manage') || $user->hasPermission('approvals.manage_all');
        $operations = $everything || $user->managedResourceIds() !== [];

        $resources = Resource::query()->with('type', 'schedules')->orderBy('name')
            ->where('status', '!=', ResourceStatus::Inactive->value)
            ->when(! $everything && $operations, fn (Builder $q) => $q->whereKey($user->managedResourceIds()))
            ->get();
        $now = $availability->now($resources);
        $cards = $resources->map(fn (Resource $r) => Present::resource($r) + ['availability' => $now[$r->id]])->values();

        $common = [
            'mode' => $operations ? 'operations' : 'staff',
            'resources' => $cards,
            'today' => Clock::date(now()),
            'canBook' => $user->hasPermission('bookings.create'),
        ];

        if (! $operations) {
            return Inertia::render('dashboard', $common + $this->staff($user, array_values($cards->all())));
        }

        return Inertia::render('dashboard', $common + $this->operations($user, $resources, $now));
    }

    /**
     * @param  list<array<string, mixed>>  $resources
     * @return array<string, mixed>
     */
    private function staff(User $user, array $resources): array
    {
        $mine = Booking::query()->with('lines.resource.type', 'organizer', 'department')
            ->where(fn (Builder $q) => $q->where('organizer_id', $user->id)->orWhere('created_by', $user->id));

        return [
            'stats' => [
                ['key' => 'upcoming', 'label' => 'My upcoming bookings', 'value' => (clone $mine)->where('status', 'approved')->where('starts_at', '>', now())->count()],
                ['key' => 'pending', 'label' => 'My pending requests', 'value' => (clone $mine)->where('status', 'pending')->where('starts_at', '>', now())->count()],
                ['key' => 'available', 'label' => 'Resources available now', 'value' => count(array_filter($resources, fn ($r) => $r['availability']['state'] === 'available'))],
                ['key' => 'completed', 'label' => 'My bookings completed this month', 'value' => (clone $mine)->where('status', 'completed')->where('starts_at', '>=', Clock::today()->startOfMonth()->utc())->count()],
            ],
            'upcoming' => (clone $mine)->whereIn('status', ['approved', 'pending'])->where('ends_at', '>', now())->orderBy('starts_at')->limit(8)->get()->map(fn (Booking $b) => Present::booking($b, $user)),
            'notifications' => $user->notifications()->latest()->limit(6)->get()->map(fn (DatabaseNotification $n) => [
                'id' => $n->id, 'title' => $n->data['title'] ?? '', 'message' => $n->data['message'] ?? '',
                'read' => $n->read_at !== null, 'ago' => $n->created_at?->diffForHumans(), 'bookingId' => $n->data['booking_id'] ?? null,
            ]),
        ];
    }

    /**
     * @param  Collection<int, \App\Models\Resource>  $resources
     * @param  array<int, array<string, mixed>>  $availability
     * @return array<string, mixed>
     */
    private function operations(User $user, Collection $resources, array $availability): array
    {
        $ids = array_values(array_map('intval', $resources->modelKeys()));
        $today = Clock::today();
        [$dayStart, $dayEnd] = Clock::range($today->toDateString(), $today->toDateString());
        $everything = $user->hasPermission('resources.manage') || $user->hasPermission('approvals.manage_all');
        $inScope = fn () => $everything ? Booking::query() : Booking::query()->forResources($ids);
        $with = ['lines.resource.type', 'organizer', 'department'];

        $todays = $inScope()->with($with)->holding()
            ->where('starts_at', '<', $dayEnd)->where('ends_at', '>', $dayStart)->orderBy('starts_at')->get();

        // Reserved utilization this month to date (same formula as Reports).
        $utilization = BookingReports::scopeFor($user) !== null && BookingReports::scopeFor($user)['level'] !== 'own'
            ? (new BookingReports($user, ['from' => $today->startOfMonth()->toDateString(), 'to' => $today->endOfMonth()->toDateString()]))->build('utilization')
            : ['rows' => [], 'totals' => ['utilization' => 0]];

        $counts = collect($availability)->countBy('state');

        // Weekly trend: last 8 weeks. Monthly: last 6 months. By booking date.
        $weeks = [];
        for ($i = 7; $i >= 0; $i--) {
            $start = $today->startOfWeek()->subWeeks($i);
            $weeks[] = ['start' => $start, 'end' => $start->addWeek(), 'label' => $start->format('j M')];
        }
        $months = [];
        for ($i = 5; $i >= 0; $i--) {
            $start = $today->startOfMonth()->subMonthsNoOverflow($i);
            $months[] = ['start' => $start, 'end' => $start->addMonthNoOverflow(), 'label' => $start->format('M Y')];
        }
        $trendRange = $inScope()->where('starts_at', '>=', $months[0]['start']->utc())->where('starts_at', '<', $today->addWeek()->startOfWeek()->utc())->get(['status', 'starts_at']);
        $trend = fn (array $periods) => array_map(function ($p) use ($trendRange) {
            $in = $trendRange->filter(fn (Booking $b) => $b->starts_at->greaterThanOrEqualTo($p['start']) && $b->starts_at->lessThan($p['end']));

            return [
                'label' => $p['label'],
                'confirmed' => $in->filter(fn (Booking $b) => $b->status->holdsResources())->count(),
                'pending' => $in->where('status', BookingStatus::Pending)->count(),
                'cancelled' => $in->filter(fn (Booking $b) => in_array($b->status, [BookingStatus::Cancelled, BookingStatus::Rejected, BookingStatus::Expired], true))->count(),
            ];
        }, $periods);

        $activity = AuditLog::query()->where('entity_type', 'booking')->orderByDesc('id')->limit(40)->get()
            ->filter(function (AuditLog $a) use ($ids, $user) {
                if ($user->hasPermission('bookings.view_all') || $user->hasPermission('approvals.manage_all')) {
                    return true;
                }

                return BookingLine::query()->where('booking_id', $a->entity_id)->whereIn('resource_id', $ids)->exists();
            })->take(8)->map(fn (AuditLog $a) => [
                'id' => $a->id, 'action' => $a->action, 'label' => $a->entity_label, 'bookingId' => $a->entity_id,
                'by' => $a->user_name ?? 'System', 'at' => Clock::dateTime($a->created_at), 'ago' => $a->created_at->diffForHumans(),
            ])->values();

        $pendingQuery = $inScope()->where('status', 'pending')->where('starts_at', '>', now());

        return [
            'stats' => [
                ['key' => 'resources', 'label' => 'Active resources', 'value' => $resources->where('status', ResourceStatus::Active)->count()],
                ['key' => 'available', 'label' => 'Available now', 'value' => (int) ($counts['available'] ?? 0) + (int) ($counts['reserved_later'] ?? 0)],
                ['key' => 'occupied', 'label' => 'Occupied now', 'value' => (int) ($counts['occupied'] ?? 0)],
                ['key' => 'today', 'label' => "Today's approved bookings", 'value' => $todays->count()],
                ['key' => 'pending', 'label' => 'Pending approval', 'value' => (clone $pendingQuery)->count()],
                ['key' => 'upcoming', 'label' => 'Upcoming bookings (7 days)', 'value' => $inScope()->where('status', 'approved')->where('starts_at', '>', now())->where('starts_at', '<', now()->addDays(7))->count()],
                ['key' => 'completed', 'label' => 'Completed this month', 'value' => $inScope()->where('status', 'completed')->where('starts_at', '>=', $today->startOfMonth()->utc())->count()],
                ['key' => 'utilization', 'label' => 'Utilization (month)', 'value' => ($utilization['totals']['utilization'] ?? 0).'%'],
            ],
            'schedule' => $todays->map(fn (Booking $b) => Present::booking($b, $user)),
            'upcoming' => $inScope()->with($with)->where('status', 'approved')->where('starts_at', '>=', $dayEnd)->orderBy('starts_at')->limit(6)->get()->map(fn (Booking $b) => Present::booking($b, $user)),
            'pending' => (clone $pendingQuery)->with($with)->orderBy('starts_at')->limit(6)->get()->map(fn (Booking $b) => Present::booking($b, $user)),
            'blocks' => ResourceBlock::query()->with('resource')->active()->whereIn('resource_id', $ids)->where('ends_at', '>', now())->orderBy('starts_at')->limit(5)->get()
                ->map(fn (ResourceBlock $x) => ['id' => $x->id, 'resource' => $x->resource->describeQuantity($x->unitsOf($x->resource)), 'resourceId' => $x->resource_id, 'title' => $x->title, 'reason' => $x->reason->label(), 'from' => Clock::dateTime($x->starts_at), 'to' => Clock::dateTime($x->ends_at)]),
            'weekly' => $trend($weeks),
            'monthly' => $trend($months),
            'utilization' => array_map(fn ($row) => ['resource' => $row['resource'], 'utilization' => $row['utilization'], 'reserved' => $row['reserved'], 'available' => $row['available']], $utilization['rows']),
            'activity' => $activity,
        ];
    }
}
