<?php

namespace App\Http\Controllers;

use App\Enums\BookingStatus;
use App\Enums\LineApproval;
use App\Models\Booking;
use App\Models\BookingLine;
use App\Models\Resource;
use App\Models\User;
use App\Services\Availability;
use App\Services\BookingPlan;
use App\Services\BookingService;
use App\Support\Clock;
use App\Support\Present;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Requests waiting for the person's decision. A booking may take several
 * resources run by different people: each decides the lines of the
 * resources they run, and the booking is approved when none is left.
 */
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
        $resources = $user->hasPermission('approvals.manage') ? $user->managedResourceIds() : [];
        abort_unless($all || $resources !== [], 403);

        $tab = $request->query('tab') === 'decided' ? 'decided' : 'pending';
        // Pending: bookings with a line still waiting that this person decides.
        $pendingScope = fn (Builder $q): Builder => $q->where('status', BookingStatus::Pending->value)
            ->whereHas('lines', fn (Builder $l) => $l->where('approval', LineApproval::Pending->value)
                ->when(! $all, fn (Builder $m) => $m->whereIn('resource_id', $resources)));
        $scope = fn (Builder $q): Builder => $all ? $q : $q->whereHas('lines', fn (Builder $l) => $l->whereIn('resource_id', $resources));

        $query = Booking::query()->with('lines.resource.type', 'lines.resource.schedules', 'organizer', 'department', 'decider');
        if ($resource = $request->integer('resource')) {
            $query->forResources([$resource]);
        }

        if ($tab === 'pending') {
            $pendingScope($query)->where('starts_at', '>', now())->orderBy('starts_at');
        } else {
            $scope($query)->whereNotNull('decided_at')->where('approval_method', 'manual')->orderByDesc('decided_at');
        }

        $page = $query->paginate(15)->withQueryString();

        return Inertia::render('approvals/index', [
            'tab' => $tab,
            'counts' => [
                'pending' => $pendingScope(Booking::query())->where('starts_at', '>', now())->count(),
                // Requests nobody decided in time, over the last 30 days
                // (including any the expiry job has not reached yet).
                'expired' => $scope(Booking::query())->where('starts_at', '>=', now()->subDays(30))
                    ->where(fn (Builder $q) => $q->where('status', BookingStatus::Expired->value)
                        ->orWhere(fn (Builder $p) => $p->where('status', BookingStatus::Pending->value)->where('starts_at', '<=', now())))->count(),
            ],
            'resource' => $request->integer('resource') ?: null,
            'resources' => Resource::query()->when(! $all, fn ($q) => $q->whereKey($resources))->orderBy('name')->get(['id', 'name']),
            'requests' => $page->through(function (Booking $b) use ($user, $tab) {
                $problems = [];
                $competing = 0;
                if ($tab === 'pending') {
                    $plan = new BookingPlan($b->starts_at, $b->ends_at, BookingService::linesOfBooking($b), $b->lines->pluck('resource')->keyBy('id')->toBase(), $b->participants);
                    $problems = $this->availability->problems($plan, $b->id, checkNotice: false, viewer: $user);
                    $competing = $this->availability->pendingOverlaps($plan, $b->id);
                }

                return Present::booking($b, $user) + [
                    'purpose' => $b->purpose,
                    'lines' => $b->lines->map(fn (BookingLine $l) => [
                        'id' => $l->id,
                        'name' => $l->resource->describeQuantity($l->quantity),
                        'seats' => $l->resource->seats,
                        'approval' => $l->approval->value,
                        'approvalLabel' => $l->approval->label(),
                        'mine' => $l->approval === LineApproval::Pending && BookingService::canDecide($user, $l),
                    ])->values(),
                    'problems' => $problems,
                    'competing' => $competing,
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
        $approved = $this->bookings->approve($user, $booking, $validated['note'] ?? null);

        return back()->with('success', $approved
            ? "Booking {$booking->reference} approved. The organizer has been notified."
            : "Your part of {$booking->reference} is approved. It waits for the other resource managers.");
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
}
