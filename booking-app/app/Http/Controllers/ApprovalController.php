<?php

namespace App\Http\Controllers;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Hall;
use App\Models\User;
use App\Services\Availability;
use App\Services\BookingService;
use App\Support\Clock;
use App\Support\Present;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ApprovalController extends Controller
{
    public function __construct(
        private readonly BookingService $bookings,
        private readonly Availability $availability,
    ) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $all = $user->hasPermission('approvals.manage_all');
        $halls = $user->hasPermission('approvals.manage') ? $user->managedHallIds() : [];
        abort_unless($all || $halls !== [], 403);

        $scope = fn (Builder $q): Builder => $this->scoped($q, $all, $halls);
        $tab = $request->query('tab') === 'decided' ? 'decided' : 'pending';

        $query = $scope(Booking::query())->with('hall.schedules', 'hall.equipment', 'organizer', 'department', 'decider', 'equipment');
        if ($hall = $request->integer('hall')) {
            $query->where('hall_id', $hall);
        }

        if ($tab === 'pending') {
            $query->where('status', BookingStatus::Pending->value)->where('starts_at', '>', now())->orderBy('starts_at');
        } else {
            $query->whereNotNull('decided_at')->where('approval_method', 'manual')->orderByDesc('decided_at');
        }

        $page = $query->paginate(15)->withQueryString();

        return Inertia::render('approvals/index', [
            'tab' => $tab,
            'counts' => [
                'pending' => $scope(Booking::query())->where('status', 'pending')->where('starts_at', '>', now())->count(),
                'expired' => $scope(Booking::query())->where('status', 'pending')->where('starts_at', '<=', now())->count(),
            ],
            'hall' => $request->integer('hall') ?: null,
            'halls' => Hall::query()->when(! $all, fn ($q) => $q->whereKey($halls))->orderBy('name')->get(['id', 'name']),
            'requests' => $page->through(function (Booking $b) use ($user, $tab) {
                $equipment = $b->equipment->mapWithKeys(fn ($e) => [$e->id => (int) $e->pivot->quantity])->all();
                $problems = $tab === 'pending'
                    ? $this->availability->problems($b->hall, $b->starts_at, $b->ends_at, $b->participants, $equipment, $b->id, checkNotice: false, viewer: $user)
                    : [];

                return Present::booking($b, $user) + [
                    'purpose' => $b->purpose,
                    'capacity' => $b->hall->capacity,
                    'problems' => $problems,
                    'competing' => $tab === 'pending' ? $this->availability->pendingOverlaps($b->hall, $b->starts_at, $b->ends_at, $b->id) : 0,
                    'decision' => $tab === 'decided' ? [
                        'status' => $b->status->value,
                        'by' => $b->decider?->name,
                        'at' => Clock::dateTime($b->decided_at),
                        'reason' => $b->decision_reason,
                        'turnaroundHours' => round($b->created_at->diffInMinutes($b->decided_at) / 60, 1),
                    ] : null,
                ];
            }),
        ]);
    }

    public function approve(Request $request, Booking $booking): RedirectResponse
    {
        Gate::authorize('decide', $booking);
        $validated = $request->validate(['note' => ['nullable', 'string', 'max:1000']]);

        /** @var User $user */
        $user = $request->user();
        $this->bookings->approve($user, $booking, $validated['note'] ?? null);

        return back()->with('success', "Booking {$booking->reference} approved. The organizer has been notified.");
    }

    public function reject(Request $request, Booking $booking): RedirectResponse
    {
        Gate::authorize('decide', $booking);
        $validated = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);

        /** @var User $user */
        $user = $request->user();
        $this->bookings->reject($user, $booking, $validated['reason']);

        return back()->with('success', "Booking {$booking->reference} rejected. The organizer has been notified.");
    }

    /**
     * @param  Builder<Booking>  $query
     * @param  list<int>  $halls
     * @return Builder<Booking>
     */
    private function scoped(Builder $query, bool $all, array $halls): Builder
    {
        return $all ? $query : $query->whereIn('hall_id', $halls);
    }
}
