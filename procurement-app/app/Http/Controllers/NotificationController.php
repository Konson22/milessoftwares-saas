<?php

namespace App\Http\Controllers;

use App\Procurement\Models\Notification;
use App\Procurement\Models\NotificationSetting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Miles\PlatformClient\PlatformConfig;

/**
 * The member's notifications (ADR-0041 Phase 2): their own only, in this
 * workspace (tenant scope). Opening one marks it read and goes to its
 * record, where access is checked again.
 */
class NotificationController extends Controller
{
    public function index(Request $request): Response
    {
        $unread = $request->boolean('unread');
        $me = $this->user()->id;
        $setting = NotificationSetting::query()->where('user_id', $me)->first();

        return Inertia::render('notifications/index', [
            'unreadOnly' => $unread,
            'notifications' => Notification::query()->where('user_id', $me)
                ->when($unread, fn ($q) => $q->whereNull('read_at'))
                ->latest('created_at')->limit(100)->get()
                ->map(fn (Notification $n) => [
                    'id' => $n->id, 'category' => $n->category, 'title' => $n->title, 'body' => $n->body,
                    'read' => $n->read_at !== null, 'emailed' => $n->emailed_at !== null, 'at' => self::time($n->created_at),
                ])->values()->all(),
            'unread' => Notification::query()->where('user_id', $me)->whereNull('read_at')->count(),
            'email' => collect(Notification::CATEGORIES)->map(fn (string $c) => [
                'category' => $c, 'label' => Notification::CATEGORY_LABELS[$c], 'on' => (($setting->email ?? [])[$c] ?? true) === true,
            ])->values()->all(),
        ]);
    }

    public function open(string $notification): RedirectResponse
    {
        $notification = Notification::query()->where('user_id', $this->user()->id)->findOrFail($notification);
        if ($notification->read_at === null) {
            $notification->forceFill(['read_at' => now()])->save();
        }

        return redirect('/'.trim(app(PlatformConfig::class)->path(), '/').'/'.ltrim($notification->link, '/'));
    }

    public function readAll(): RedirectResponse
    {
        Notification::query()->where('user_id', $this->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return back()->with('success', 'All notifications marked read.');
    }

    public function settings(Request $request): RedirectResponse
    {
        $rules = [];
        foreach (Notification::CATEGORIES as $category) {
            $rules["email.{$category}"] = ['required', 'boolean'];
        }
        $data = $request->validate($rules);
        NotificationSetting::query()->updateOrCreate(['user_id' => $this->user()->id], ['email' => array_map('boolval', $data['email'])]);

        return back()->with('success', 'Email choices saved.');
    }
}
