<?php

namespace App\Logbook;

use App\Logbook\Models\Location;
use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\Models\Verification;
use App\Logbook\Models\VerificationItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Physical verification counts (ADR-0034 §19).
 *
 * - Started by holders of assets.verify for a location (and the places
 *   under it), a department and/or a category: every current asset there
 *   is expected.
 * - Each asset is checked as found, missing, damaged or found elsewhere;
 *   an asset that turns up but was not expected is added (by code or QR).
 * - Closing reconciles: the counts are kept, a missing or damaged asset
 *   raises one issue each, and assets found elsewhere move to the place
 *   they were seen when the closer chooses so. Nothing else changes.
 */
final class Verifications
{
    public const VERIFY = 'logbook.assets.verify';

    public static function verifies(?Member $member = null): bool
    {
        $member ??= Member::current();

        return $member->can(self::VERIFY) || $member->can('logbook.assets.manage') || $member->can('logbook.manage');
    }

    /** @return Builder<Verification> */
    public static function visible(): Builder
    {
        $member = Member::current();
        abort_unless(self::verifies($member) || $member->can('logbook.audit.view') || $member->can('logbook.reports.view'), 403);

        return Verification::query();
    }

    /** @param  array<string, mixed>  $data  title, location_id, department_id, category_id, notes */
    public static function start(array $data, User $by): Verification
    {
        abort_unless(self::verifies(), 403, 'You do not run verification counts here.');
        $errors = [];
        $title = self::text($data['title'] ?? null, 160);
        if ($title === null) {
            $errors['title'] = 'Name the count.';
        }
        $location = is_string($data['location_id'] ?? null) && $data['location_id'] !== '' ? Location::query()->find($data['location_id']) : null;
        $department = is_string($data['department_id'] ?? null) && $data['department_id'] !== '' ? $data['department_id'] : null;
        $category = is_string($data['category_id'] ?? null) && $data['category_id'] !== '' ? ResourceCategory::query()->find($data['category_id']) : null;
        if (is_string($data['location_id'] ?? null) && $data['location_id'] !== '' && $location === null) {
            $errors['location_id'] = 'Choose a location of this workspace.';
        }
        if ($department !== null && ! array_key_exists($department, Departments::names())) {
            $errors['department_id'] = 'Choose one of the workspace departments.';
        }
        if ($location === null && $department === null && $category === null) {
            $errors['location_id'] = 'Choose where, which department or which category to count.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($data, $by, $title, $location, $department, $category) {
            $session = Verification::query()->create([
                'reference' => References::next(References::VERIFICATIONS['sequence'], References::VERIFICATIONS['prefix']),
                'title' => $title, 'location_id' => $location?->id, 'department_id' => $department, 'category_id' => $category?->id,
                'notes' => self::text($data['notes'] ?? null), 'started_by' => $by->id,
            ]);
            $places = $location !== null ? self::under($location->id) : null;
            $assets = LogResource::query()->where('kind', 'asset')->whereNotIn('lifecycle_stage', ['disposed', 'retired'])
                ->when($places !== null, fn (Builder $q) => $q->whereIn('location_id', $places))
                ->when($department !== null, fn (Builder $q) => $q->where('department_id', $department))
                ->when($category !== null, fn (Builder $q) => $q->where('category_id', $category->id))
                ->pluck('id');
            foreach ($assets as $id) {
                VerificationItem::query()->create(['verification_id' => $session->id, 'resource_id' => $id, 'expected' => true]);
            }
            AuditTrail::record('verification.started', $session, $by, ['assets' => $assets->count()]);

            return $session;
        });
    }

    /** @param  array<string, mixed>  $data  result, condition, seen_location_id, note */
    public static function check(Verification $session, VerificationItem $item, array $data, User $by): VerificationItem
    {
        self::mustBeOpen($session);
        $result = is_string($data['result'] ?? null) ? $data['result'] : '';
        if (! array_key_exists($result, Verification::RESULTS)) {
            throw ValidationException::withMessages(['result' => 'Choose found, missing, damaged or found elsewhere.']);
        }
        $condition = is_string($data['condition'] ?? null) && $data['condition'] !== '' ? $data['condition'] : null;
        if ($condition !== null && ! array_key_exists($condition, LogResource::CONDITIONS)) {
            throw ValidationException::withMessages(['condition' => 'Choose one of the conditions offered.']);
        }
        $seen = is_string($data['seen_location_id'] ?? null) && $data['seen_location_id'] !== '' ? $data['seen_location_id'] : null;
        if ($result === 'elsewhere' && ($seen === null || ! Location::query()->whereKey($seen)->exists())) {
            throw ValidationException::withMessages(['seen_location_id' => 'Say where it was found.']);
        }
        $note = self::text($data['note'] ?? null, 500);
        if (in_array($result, ['missing', 'damaged'], true) && $note === null) {
            throw ValidationException::withMessages(['note' => $result === 'missing' ? 'Say where you looked.' : 'Describe the damage.']);
        }
        $item->forceFill([
            'result' => $result, 'condition' => $result === 'missing' ? null : $condition, 'seen_location_id' => $result === 'elsewhere' ? $seen : null,
            'note' => $note, 'checked_by' => $by->id, 'checked_at' => now(),
        ])->save();

        return $item;
    }

    /** An asset found during the count that was not expected there. */
    public static function addFound(Verification $session, string $codeOrToken, User $by): VerificationItem
    {
        self::mustBeOpen($session);
        $term = trim($codeOrToken);
        $resource = LogResource::query()->where('code', $term)->orWhere('qr_token', $term)->orWhere('barcode', $term)->first();
        if ($resource === null) {
            throw ValidationException::withMessages(['code' => 'No asset has this code, barcode or label.']);
        }
        $item = VerificationItem::query()->where('verification_id', $session->id)->where('resource_id', $resource->id)->first();
        if ($item !== null) {
            return $item;
        }

        return VerificationItem::query()->create([
            'verification_id' => $session->id, 'resource_id' => $resource->id, 'expected' => false,
            'result' => 'found', 'checked_by' => $by->id, 'checked_at' => now(),
        ]);
    }

    /** Reconciles and closes the count (see the class comment). */
    public static function close(Verification $session, User $by, bool $moveFound, ?string $notes): Verification
    {
        return DB::transaction(function () use ($session, $by, $moveFound, $notes) {
            $session = Verification::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            self::mustBeOpen($session);
            $items = $session->items()->with('resource')->get();
            $unchecked = $items->whereNull('result')->count();
            if ($unchecked > 0) {
                throw ValidationException::withMessages(['verification' => "{$unchecked} ".($unchecked === 1 ? 'asset is' : 'assets are').' not checked yet. Mark each found, missing, damaged or found elsewhere.']);
            }
            $summary = ['expected' => $items->where('expected', true)->count(), 'unexpected' => $items->where('expected', false)->count()];
            foreach (array_keys(Verification::RESULTS) as $result) {
                $summary[$result] = $items->where('result', $result)->count();
            }
            foreach ($items as $item) {
                if (in_array($item->result, ['missing', 'damaged'], true) && $item->exception_id === null) {
                    $issue = LogException::query()->create([
                        'reference' => References::next(References::EXCEPTIONS['sequence'], References::EXCEPTIONS['prefix']),
                        'title' => mb_substr(($item->result === 'missing' ? 'Missing at verification: ' : 'Damaged at verification: ').$item->resource->label(), 0, 160),
                        'description' => "{$session->reference} · {$session->title}: {$item->note}",
                        'source' => 'manual', 'severity' => $item->result === 'missing' ? 'high' : 'medium',
                        'category' => $item->result === 'missing' ? 'missing' : 'damage',
                        'resource_id' => $item->resource_id, 'raised_by' => $by->id,
                    ]);
                    AuditTrail::record('exception.raised', $issue, $by, ['verification' => $session->reference]);
                    Notifications::later(Exceptions::class, 'notifyRaised', [$issue->id, $by->id]);
                    $item->forceFill(['exception_id' => $issue->id])->save();
                }
                if ($item->condition !== null && $item->condition !== $item->resource->condition) {
                    $item->resource->forceFill(['condition' => $item->condition])->save();
                }
                if ($moveFound && $item->result === 'elsewhere' && $item->seen_location_id !== null && $item->seen_location_id !== $item->resource->location_id) {
                    $from = $item->resource->location?->path();
                    $item->resource->forceFill(['location_id' => $item->seen_location_id])->save();
                    $item->resource->unsetRelation('location');
                    AuditTrail::record('resource.location_changed', $item->resource, $by, ['from' => $from, 'to' => $item->resource->location?->path(), 'verification' => $session->reference]);
                }
                AuditTrail::record('resource.verified', $item->resource, $by, ['verification' => $session->reference, 'result' => Verification::RESULTS[$item->result ?? ''] ?? $item->result]);
            }
            $session->forceFill([
                'status' => 'closed', 'closed_by' => $by->id, 'closed_at' => now(), 'summary' => $summary,
                'notes' => self::text($notes) ?? $session->notes,
            ])->save();
            AuditTrail::record('verification.closed', $session, $by, $summary);

            return $session;
        });
    }

    /** @return list<string> the location and every place under it */
    public static function under(string $locationId): array
    {
        $ids = [$locationId];
        $frontier = [$locationId];
        while ($frontier !== []) {
            $frontier = Location::query()->whereIn('parent_id', $frontier)->pluck('id')->map(fn ($id) => (string) $id)->all();
            $ids = [...$ids, ...$frontier];
        }

        return array_values(array_unique($ids));
    }

    private static function mustBeOpen(Verification $session): void
    {
        abort_unless(self::verifies(), 403, 'You do not run verification counts here.');
        if ($session->status !== 'open') {
            throw ValidationException::withMessages(['verification' => 'This count is closed.']);
        }
    }

    private static function text(mixed $value, int $max = 5000): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
