<?php

namespace App\Http\Controllers;

use App\Enums\BookingStatus;
use App\Enums\HallStatus;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Hall;
use App\Models\HallBlock;
use App\Models\User;
use App\Reports\BookingReports;
use App\Services\HallAvailability;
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
 * who run halls (administrators, hall managers) see the operations view,
 * scoped to their halls; everyone else sees their own bookings.
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request, HallAvailability $availability): Response
    {
        /** @var User $user */
        $user = $request->user();
        $operations = $user->hasPermission('halls.manage') || $user->hasPermission('approvals.manage_all') || $user->managedHallIds() !== [];

        $hallQuery = Hall::query()->with('schedules')->orderBy('name')
            ->when(! $user->hasPermission('halls.manage') && ! $user->hasPermission('approvals.manage_all') && $operations, fn (Builder $q) => $q->whereKey($user->managedHallIds()));
        $halls = $hallQuery->get();
        $now = $availability->now($halls);
        $hallCards = $halls->map(fn (Hall $h) => Present::hall($h) + ['availability' => $now[$h->id]])->values();

        $common = [
            'mode' => $operations ? 'operations' : 'staff',
            'halls' => $hallCards,
            'today' => Clock::date(now()),
            'canBook' => $user->hasPermission('bookings.create'),
        ];

        if (! $operations) {
            return Inertia::render('dashboard', $common + $this->staff($user, array_values($hallCards->all())));
        }

        return Inertia::render('dashboard', $common + $this->operations($user, $halls));
    }

    /**
     * @param  list<array<string, mixed>>  $halls
     * @return array<string, mixed>
     */
    private function staff(User $user, array $halls): array
    {
        $mine = Booking::query()->with('hall', 'organizer', 'department')
            ->where(fn (Builder $q) => $q->where('organizer_id', $user->id)->orWhere('created_by', $user->id));

        return [
            'stats' => [
                ['key' => 'upcoming', 'label' => 'My upcoming meetings', 'value' => (clone $mine)->where('status', 'approved')->where('starts_at', '>', now())->count()],
                ['key' => 'pending', 'label' => 'My pending requests', 'value' => (clone $mine)->where('status', 'pending')->where('starts_at', '>', now())->count()],
                ['key' => 'available', 'label' => 'Halls available now', 'value' => count(array_filter($halls, fn ($h) => $h['availability']['state'] === 'available'))],
                ['key' => 'completed', 'label' => 'My meetings held this month', 'value' => (clone $mine)->where('status', 'completed')->where('starts_at', '>=', Clock::today()->startOfMonth()->utc())->count()],
            ],
            'upcoming' => (clone $mine)->whereIn('status', ['approved', 'pending'])->where('ends_at', '>', now())->orderBy('starts_at')->limit(8)->get()->map(fn (Booking $b) => Present::booking($b, $user)),
            'notifications' => $user->notifications()->latest()->limit(6)->get()->map(fn (DatabaseNotification $n) => [
                'id' => $n->id, 'title' => $n->data['title'] ?? '', 'message' => $n->data['message'] ?? '',
                'read' => $n->read_at !== null, 'ago' => $n->created_at?->diffForHumans(), 'bookingId' => $n->data['booking_id'] ?? null,
            ]),
        ];
    }

    /**
     * @param  Collection<int, Hall>  $halls
     * @return array<string, mixed>
     */
    private function operations(User $user, $halls): array
    {
        $ids = $halls->pluck('id')->all();
        $today = Clock::today();
        [$dayStart, $dayEnd] = Clock::range($today->toDateString(), $today->toDateString());
        $inHalls = fn () => Booking::query()->whereIn('hall_id', $ids);

        $todays = $inHalls()->with('hall', 'organizer', 'department')->holding()
            ->where('starts_at', '<', $dayEnd)->where('ends_at', '>', $dayStart)->orderBy('starts_at')->get();

        // Reserved utilization this month to date (same formula as Reports).
        $utilization = BookingReports::scopeFor($user) !== null && BookingReports::scopeFor($user)['level'] !== 'own'
            ? (new BookingReports($user, ['from' => $today->startOfMonth()->toDateString(), 'to' => $today->endOfMonth()->toDateString()]))->build('utilization')
            : ['rows' => [], 'totals' => ['utilization' => 0]];

        $availability = app(HallAvailability::class)->now($halls);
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
        $trendRange = $inHalls()->where('starts_at', '>=', $months[0]['start']->utc())->where('starts_at', '<', $today->addWeek()->startOfWeek()->utc())->get(['status', 'starts_at']);
        $trend = fn (array $periods) => array_map(function ($p) use ($trendRange) {
            $in = $trendRange->filter(fn (Booking $b) => $b->starts_at->greaterThanOrEqualTo($p['start']) && $b->starts_at->lessThan($p['end']));

            return [
                'label' => $p['label'],
                'confirmed' => $in->filter(fn (Booking $b) => $b->status->holdsHall())->count(),
                'pending' => $in->where('status', BookingStatus::Pending)->count(),
                'cancelled' => $in->filter(fn (Booking $b) => in_array($b->status, [BookingStatus::Cancelled, BookingStatus::Rejected], true))->count(),
            ];
        }, $periods);

        $activity = AuditLog::query()->where('entity_type', 'booking')->orderByDesc('id')->limit(40)->get()
            ->filter(function (AuditLog $a) use ($ids, $user) {
                if ($user->hasPermission('bookings.view_all') || $user->hasPermission('approvals.manage_all')) {
                    return true;
                }
                $hall = Booking::query()->whereKey($a->entity_id)->value('hall_id');

                return in_array($hall, $ids, true);
            })->take(8)->map(fn (AuditLog $a) => [
                'id' => $a->id, 'action' => $a->action, 'label' => $a->entity_label, 'bookingId' => $a->entity_id,
                'by' => $a->user_name ?? 'System', 'at' => Clock::dateTime($a->created_at), 'ago' => $a->created_at->diffForHumans(),
            ])->values();

        $pendingQuery = $inHalls()->where('status', 'pending')->where('starts_at', '>', now());

        return [
            'stats' => [
                ['key' => 'halls', 'label' => 'Active meeting halls', 'value' => $halls->where('status', HallStatus::Active)->count()],
                ['key' => 'available', 'label' => 'Available now', 'value' => (int) ($counts['available'] ?? 0) + (int) ($counts['reserved_later'] ?? 0)],
                ['key' => 'occupied', 'label' => 'Occupied now', 'value' => (int) ($counts['occupied'] ?? 0)],
                ['key' => 'today', 'label' => "Today's approved bookings", 'value' => $todays->count()],
                ['key' => 'pending', 'label' => 'Pending approval', 'value' => (clone $pendingQuery)->count()],
                ['key' => 'upcoming', 'label' => 'Upcoming meetings (7 days)', 'value' => $inHalls()->where('status', 'approved')->where('starts_at', '>', now())->where('starts_at', '<', now()->addDays(7))->count()],
                ['key' => 'completed', 'label' => 'Completed this month', 'value' => $inHalls()->where('status', 'completed')->where('starts_at', '>=', $today->startOfMonth()->utc())->count()],
                ['key' => 'utilization', 'label' => 'Hall utilization (month)', 'value' => ($utilization['totals']['utilization'] ?? 0).'%'],
            ],
            'schedule' => $todays->map(fn (Booking $b) => Present::booking($b, $user)),
            'upcoming' => $inHalls()->with('hall', 'organizer', 'department')->where('status', 'approved')->where('starts_at', '>=', $dayEnd)->orderBy('starts_at')->limit(6)->get()->map(fn (Booking $b) => Present::booking($b, $user)),
            'pending' => (clone $pendingQuery)->with('hall', 'organizer', 'department')->orderBy('starts_at')->limit(6)->get()->map(fn (Booking $b) => Present::booking($b, $user)),
            'blocks' => HallBlock::query()->with('hall')->active()->whereIn('hall_id', $ids)->where('ends_at', '>', now())->orderBy('starts_at')->limit(5)->get()
                ->map(fn (HallBlock $x) => ['id' => $x->id, 'hall' => $x->hall->name, 'hallId' => $x->hall_id, 'title' => $x->title, 'reason' => $x->reason->label(), 'from' => Clock::dateTime($x->starts_at), 'to' => Clock::dateTime($x->ends_at)]),
            'weekly' => $trend($weeks),
            'monthly' => $trend($months),
            'utilization' => array_map(fn ($row) => ['hall' => $row['hall'], 'utilization' => $row['utilization'], 'reserved' => $row['reserved'], 'available' => $row['available']], $utilization['rows']),
            'activity' => $activity,
        ];
    }
}
