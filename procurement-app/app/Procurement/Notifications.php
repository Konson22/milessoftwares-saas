<?php

namespace App\Procurement;

use App\Jobs\RunInWorkspace;
use App\Mail\ProcurementNotice;
use App\Models\User;
use App\Models\WorkspaceMember;
use App\Procurement\Models\Notification;
use App\Procurement\Models\NotificationSetting;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Miles\PlatformClient\Api\NotVisible;
use Miles\PlatformClient\Api\PlatformApi;
use Miles\PlatformClient\Api\PlatformUnavailable;
use Miles\PlatformClient\PlatformConfig;
use Miles\PlatformClient\Tenancy\CurrentTenant;

/**
 * The notification engine (ADR-0041 Phase 2), after Logbook's (ADR-0026 §2.8).
 *
 * - A recipient is told only while Central says they hold Procurement access
 *   here and, when given, the permission the notice is about: read when the
 *   notice is made, on the queue after the change commits.
 * - Nobody is told about what they did themselves.
 * - One notification per recipient and dedupe key: a repeated event or
 *   reminder adds nothing.
 * - Text is a number and a title, never prices or bid contents.
 * - Important notices are also emailed unless the person turned that
 *   category off.
 */
final class Notifications
{
    /** Members looked at when a notice goes to everyone holding a permission. */
    public const MAX_BROADCAST = 200;

    /**
     * @param  array{category: string, event: string, title: string, body?: string|null, link: string, dedupe: string, email?: bool}  $notice
     *
     * @throws PlatformUnavailable
     */
    public static function notify(string $userId, array $notice, ?string $permission = null, ?string $actorId = null): ?Notification
    {
        if ($userId === $actorId) {
            return null;
        }
        $dedupe = mb_substr($notice['dedupe'], 0, 160);
        if (Notification::query()->where('user_id', $userId)->where('dedupe_key', $dedupe)->exists()) {
            return null;
        }
        if (! self::holds($userId, $permission)) {
            return null;
        }

        try {
            // A savepoint: a duplicate raced in does not spoil the caller's transaction.
            $notification = DB::transaction(fn () => Notification::query()->create([
                'user_id' => $userId,
                'category' => $notice['category'],
                'event' => $notice['event'],
                'title' => mb_substr($notice['title'], 0, 160),
                'body' => isset($notice['body']) ? mb_substr((string) $notice['body'], 0, 300) : null,
                'link' => $notice['link'],
                'dedupe_key' => $dedupe,
                'created_at' => now(),
            ]));
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        if (($notice['email'] ?? false) && self::wantsEmail($userId, $notice['category'])) {
            self::email($notification);
        }

        return $notification;
    }

    /**
     * Notifies without failing the caller: a notice that cannot be checked
     * against Central is logged and dropped.
     *
     * @param  array{category: string, event: string, title: string, body?: string|null, link: string, dedupe: string, email?: bool}  $notice
     */
    public static function tell(string $userId, array $notice, ?string $permission = null, ?string $actorId = null): void
    {
        try {
            self::notify($userId, $notice, $permission, $actorId);
        } catch (PlatformUnavailable $e) {
            Log::warning('Procurement notice not sent: Central unavailable', ['event' => $notice['event'], 'message' => $e->getMessage()]);
        }
    }

    /**
     * As tell(), saying whether a notice was made.
     *
     * @param  array{category: string, event: string, title: string, body?: string|null, link: string, dedupe: string, email?: bool}  $notice
     */
    public static function notifyQuietly(string $userId, array $notice, ?string $permission = null): bool
    {
        try {
            return self::notify($userId, $notice, $permission) !== null;
        } catch (PlatformUnavailable $e) {
            Log::warning('Procurement notice not sent: Central unavailable', ['event' => $notice['event'], 'message' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * After the change commits, and on the queue: the Central calls that
     * check each recipient never hold the change's locks or slow the page.
     *
     * @param  class-string  $class
     * @param  list<scalar|null>  $args
     */
    public static function later(string $class, string $method, array $args): void
    {
        $organizationId = app(CurrentTenant::class)->require()->id;
        DB::afterCommit(fn () => RunInWorkspace::dispatch($organizationId, $class, $method, $args));
    }

    /**
     * Members (who have opened Procurement here) holding a permission.
     *
     * @return list<string> user ids
     */
    public static function holders(string $permission): array
    {
        $ids = [];
        $members = WorkspaceMember::query()->orderByDesc('last_seen_at')->limit(self::MAX_BROADCAST)->pluck('user_id');
        foreach ($members as $userId) {
            try {
                if (self::holds((string) $userId, $permission)) {
                    $ids[] = (string) $userId;
                }
            } catch (PlatformUnavailable $e) {
                Log::warning('Procurement notice recipients incomplete: Central unavailable', ['message' => $e->getMessage()]);

                return $ids;
            }
        }

        return $ids;
    }

    /**
     * Holds Procurement access here (and the permission, when given), as
     * Central says now.
     *
     * @throws PlatformUnavailable
     */
    public static function holds(string $userId, ?string $permission): bool
    {
        if (Auth::id() === $userId && Auth::check()) {
            return $permission === null || Gate::allows($permission);
        }
        try {
            $access = app(PlatformApi::class)->effectiveAccess(app(CurrentTenant::class)->require()->id, $userId);
        } catch (NotVisible) {
            return false;
        }

        return $access->allowed && ($permission === null || $access->has($permission));
    }

    /** A person's email choice for a category; missing means on. */
    public static function wantsEmail(string $userId, string $category): bool
    {
        $setting = NotificationSetting::query()->where('user_id', $userId)->first();

        return (($setting->email ?? [])[$category] ?? true) === true;
    }

    /** Absolute address of a Procurement path in this workspace. */
    public static function url(string $link): string
    {
        $config = app(PlatformConfig::class);
        $scheme = parse_url($config->issuer(), PHP_URL_SCHEME) ?: 'https';
        $slug = app(CurrentTenant::class)->require()->slug;

        return $scheme.'://'.$slug.'.'.$config->rootDomain().'/'.trim($config->path(), '/').'/'.ltrim($link, '/');
    }

    private static function email(Notification $notification): void
    {
        $user = User::query()->find($notification->user_id);
        if ($user === null || filter_var($user->email, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }
        Mail::to($user->email, $user->name)->send(new ProcurementNotice(
            $notification->title,
            $notification->body,
            self::url($notification->link),
            app(CurrentTenant::class)->require()->displayName,
        ));
        $notification->forceFill(['emailed_at' => now()])->save();
    }
}
