<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Clock;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Inertia\Inertia;
use Inertia\Response;

class NotificationController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $filter = $request->query('filter') === 'unread' ? 'unread' : 'all';
        $query = ($filter === 'unread' ? $user->unreadNotifications() : $user->notifications())->where('organization_id', Tenant::id());

        return Inertia::render('notifications/index', [
            'filter' => $filter,
            'notifications' => $query->latest()->paginate(20)->withQueryString()->through(fn (DatabaseNotification $n) => [
                'id' => $n->id,
                'event' => $n->data['event'] ?? $n->type,
                'title' => $n->data['title'] ?? '',
                'message' => $n->data['message'] ?? '',
                'bookingId' => $n->data['booking_id'] ?? null,
                'read' => $n->read_at !== null,
                'at' => Clock::dateTime($n->created_at),
                'ago' => $n->created_at?->diffForHumans(),
            ]),
        ]);
    }

    public function read(Request $request, string $id): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $notification = $user->notifications()->where('organization_id', Tenant::id())->whereKey($id)->firstOrFail();
        $notification->markAsRead();

        if ($request->boolean('open') && ($bookingId = $notification->data['booking_id'] ?? null)) {
            return redirect()->route('bookings.show', $bookingId);
        }

        return back();
    }

    public function readAll(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->unreadNotifications()->where('organization_id', Tenant::id())->update(['read_at' => now()]);

        return back()->with('success', 'All notifications marked as read.');
    }
}
