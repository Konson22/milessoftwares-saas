<?php

namespace App\Logbook;

use App\Logbook\Models\AssetDisposal;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\RentalItem;
use App\Logbook\Models\ResourceAssignment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Asset disposal (ADR-0034 §8): the only way an asset becomes "disposed".
 * Requested by holders of assets.dispose, approved by holders of
 * assets.dispose.approve other than the requester, then completed by an
 * approver saying when, how and to whom. Completion ends custody and
 * assignments and makes the asset inactive; every record stays.
 */
final class Disposals
{
    public const REQUEST = 'logbook.assets.dispose';

    public const APPROVE = 'logbook.assets.dispose.approve';

    public static function requests(?Member $member = null): bool
    {
        $member ??= Member::current();

        return $member->can(self::REQUEST) || $member->can(self::APPROVE) || $member->can('logbook.manage');
    }

    public static function approves(?Member $member = null): bool
    {
        $member ??= Member::current();

        return $member->can(self::APPROVE) || $member->can('logbook.manage');
    }

    /** @return Builder<AssetDisposal> */
    public static function visible(): Builder
    {
        $member = Member::current();
        $query = AssetDisposal::query();

        // ADR-0039 B3/D4: within the member's branch reach, and always what they asked for.
        return self::requests($member) || $member->can('logbook.assets.manage') || $member->can('logbook.audit.view') || $member->can('logbook.reports.view')
            ? $query->where(fn (Builder $q) => $q->whereIn('resource_id', Assets::visible($member)->select('id'))->orWhere('requested_by', $member->id))
            : $query->where('requested_by', $member->id);
    }

    public static function find(string $id): AssetDisposal
    {
        return self::visible()->findOrFail($id);
    }

    /** @param  array<string, mixed>  $data  method, reason, proposed_on */
    public static function request(LogResource $resource, array $data, User $by): AssetDisposal
    {
        abort_unless(self::requests(), 403, 'You do not request disposals here.');
        $errors = [];
        if ($resource->lifecycle_stage === 'disposed') {
            $errors['method'] = 'This asset is already disposed.';
        }
        $method = is_string($data['method'] ?? null) ? $data['method'] : '';
        if (! array_key_exists($method, AssetDisposal::METHODS)) {
            $errors['method'] = 'Choose how it leaves.';
        }
        $reason = self::text($data['reason'] ?? null);
        if ($reason === null) {
            $errors['reason'] = 'Say why it is disposed of.';
        }
        if (AssetDisposal::query()->where('resource_id', $resource->id)->whereIn('status', AssetDisposal::OPEN)->exists()) {
            $errors['method'] = 'A disposal of this asset is already in progress.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        // ADR-0039 C4: IT equipment holds data unless the requester says otherwise.
        $storesData = array_key_exists('stores_data', $data) && $data['stores_data'] !== null
            ? filter_var($data['stores_data'], FILTER_VALIDATE_BOOL)
            : $resource->category()->value('key') === 'it';

        return DB::transaction(function () use ($resource, $data, $by, $method, $reason, $storesData) {
            $disposal = AssetDisposal::query()->create([
                'reference' => References::next(References::DISPOSALS['sequence'], References::DISPOSALS['prefix']),
                'resource_id' => $resource->id, 'method' => $method, 'reason' => $reason, 'stores_data' => $storesData,
                'proposed_on' => is_string($data['proposed_on'] ?? null) && $data['proposed_on'] !== '' ? $data['proposed_on'] : null,
                'requested_by' => $by->id,
            ]);
            AuditTrail::record('resource.disposal_requested', $resource, $by, ['disposal' => $disposal->reference, 'method' => AssetDisposal::METHODS[$method]]);
            Notifications::later(self::class, 'notify', [$disposal->id, $by->id, 'disposal.requested']);

            return $disposal;
        });
    }

    public static function approve(AssetDisposal $disposal, User $by, ?string $note): AssetDisposal
    {
        return self::decide($disposal, $by, 'approved', self::text($note));
    }

    public static function reject(AssetDisposal $disposal, User $by, ?string $note): AssetDisposal
    {
        return self::decide($disposal, $by, 'rejected', self::text($note) ?? throw ValidationException::withMessages(['decision_note' => 'Say why it is rejected.']));
    }

    /** @param  array<string, mixed>  $data  disposed_on, recipient, value, value_currency, completion_note */
    public static function complete(AssetDisposal $disposal, User $by, array $data): AssetDisposal
    {
        abort_unless(self::approves(), 403, 'Only disposal approvers record the disposal.');
        $on = is_string($data['disposed_on'] ?? null) && $data['disposed_on'] !== '' ? CarbonImmutable::parse($data['disposed_on'])->startOfDay() : CarbonImmutable::today();
        if ($on->isFuture()) {
            throw ValidationException::withMessages(['disposed_on' => 'Record a disposal once it has happened.']);
        }
        $value = isset($data['value']) && $data['value'] !== '' ? round((float) $data['value'], 2) : null;
        $currency = is_string($data['value_currency'] ?? null) && trim($data['value_currency']) !== '' ? strtoupper(trim($data['value_currency'])) : null;
        if ($value !== null && ($value < 0 || $currency === null || preg_match('/^[A-Z]{3}$/', $currency) !== 1)) {
            throw ValidationException::withMessages(['value_currency' => 'Give the amount with its currency.']);
        }

        return DB::transaction(function () use ($disposal, $by, $data, $on, $value, $currency) {
            $disposal = AssetDisposal::query()->whereKey($disposal->id)->lockForUpdate()->firstOrFail();
            if ($disposal->status !== 'approved') {
                throw ValidationException::withMessages(['disposal' => 'Only an approved disposal is completed.']);
            }
            $resource = LogResource::query()->whereKey($disposal->resource_id)->lockForUpdate()->firstOrFail();
            // ADR-0039 C4: a person's custody ends by a received return, not by disposal.
            $held = Assignments::custodianRow($resource->id);
            if ($held !== null && ($held->user_id !== null || $held->person_id !== null) && $disposal->method !== 'lost') {
                throw ValidationException::withMessages(['disposal' => "{$held->holder()} still holds it: record its return first."]);
            }
            $hired = RentalItem::query()->where('log_resource_id', $resource->id)
                ->whereHas('agreement', fn ($q) => $q->whereIn('status', ['reserved', 'active', 'returned']))->with('agreement:id,reference')->first();
            if ($hired !== null) {
                throw ValidationException::withMessages(['disposal' => "It is on rental {$hired->agreement->reference}. Close or cancel that first."]);
            }
            $open = Maintenance::query()->where('resource_id', $resource->id)->whereIn('status', Maintenance::OPEN)->count();
            if ($open > 0) {
                throw ValidationException::withMessages(['disposal' => "Cancel or finish its {$open} open maintenance ".($open === 1 ? 'record' : 'records').' first.']);
            }
            $sanitization = self::sanitization($disposal, $data, $on);
            $disposal->forceFill([
                'status' => 'completed', 'completed_by' => $by->id, 'completed_at' => now(), 'disposed_on' => $on->toDateString(),
                'recipient' => self::text($data['recipient'] ?? null, 200), 'value' => $value, 'value_currency' => $value !== null ? $currency : null,
                'completion_note' => self::text($data['completion_note'] ?? null), 'revision' => $disposal->revision + 1,
                ...$sanitization,
            ])->save();

            // Nobody holds or operates it any more; nothing is deleted.
            foreach (ResourceAssignment::query()->where('log_resource_id', $resource->id)->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>', $on->toDateString()))->get() as $assignment) {
                $assignment->forceFill(['ends_on' => $on->toDateString(), 'ended_at' => now(), 'ended_by' => $by->id])->save();
            }
            Lifecycle::dispose($resource, "{$disposal->reference}: ".AssetDisposal::METHODS[$disposal->method], $by);
            if ($resource->operational_status !== 'inactive') {
                Availability::change($resource, 'inactive', "{$disposal->reference}: disposed", $by);
            }
            AuditTrail::record('resource.disposal_completed', $resource, $by, [
                'disposal' => $disposal->reference, 'method' => AssetDisposal::METHODS[$disposal->method], 'on' => $on->toDateString(),
                'recipient' => $disposal->recipient, 'value' => $value !== null ? number_format($value, 2, '.', '')." {$currency}" : null,
                'sanitization' => $sanitization['sanitization_method'] !== null ? AssetDisposal::SANITIZATION[$sanitization['sanitization_method']] : null,
                'sanitization_reference' => $sanitization['sanitization_reference'],
            ]);

            return $disposal;
        });
    }

    /**
     * Evidence that the data is gone, required when the asset stores data.
     *
     * @param  array<string, mixed>  $data
     * @return array{sanitization_method: string|null, sanitization_reference: string|null, sanitized_on: string|null, sanitized_by: string|null}
     */
    private static function sanitization(AssetDisposal $disposal, array $data, CarbonImmutable $disposedOn): array
    {
        $method = is_string($data['sanitization_method'] ?? null) && $data['sanitization_method'] !== '' ? $data['sanitization_method'] : null;
        $reference = self::text($data['sanitization_reference'] ?? null, 120);
        $by = self::text($data['sanitized_by'] ?? null, 160);
        $on = is_string($data['sanitized_on'] ?? null) && $data['sanitized_on'] !== '' ? $data['sanitized_on'] : null;
        if (! $disposal->stores_data) {
            return ['sanitization_method' => $method, 'sanitization_reference' => $reference, 'sanitized_on' => $on, 'sanitized_by' => $by];
        }
        $errors = [];
        if ($method === null || ! array_key_exists($method, AssetDisposal::SANITIZATION)) {
            $errors['sanitization_method'] = 'This asset stores data: say how the data was removed.';
        } elseif ($method !== 'not_possible') {
            if ($reference === null) {
                $errors['sanitization_reference'] = 'Give the certificate or report reference.';
            }
            if ($by === null) {
                $errors['sanitized_by'] = 'Say who did it.';
            }
            if ($on === null || $on > $disposedOn->toDateString()) {
                $errors['sanitized_on'] = 'Give the day it was done (on or before the disposal).';
            }
        } elseif ($disposal->method !== 'lost') {
            $errors['sanitization_method'] = 'Only a lost or stolen asset is disposed of without removing its data.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['sanitization_method' => $method, 'sanitization_reference' => $reference, 'sanitized_on' => $on, 'sanitized_by' => $by];
    }

    public static function cancel(AssetDisposal $disposal, User $by, ?string $reason): AssetDisposal
    {
        $reason = self::text($reason) ?? throw ValidationException::withMessages(['cancelled_reason' => 'Say why it is cancelled.']);

        return DB::transaction(function () use ($disposal, $by, $reason) {
            $disposal = AssetDisposal::query()->whereKey($disposal->id)->lockForUpdate()->firstOrFail();
            abort_unless($disposal->requested_by === $by->id || self::approves(), 403, 'Only the requester or an approver cancels this.');
            if (! in_array($disposal->status, AssetDisposal::OPEN, true)) {
                throw ValidationException::withMessages(['disposal' => 'This disposal is '.mb_strtolower(AssetDisposal::STATUSES[$disposal->status]).'.']);
            }
            $disposal->forceFill(['status' => 'cancelled', 'cancelled_reason' => $reason, 'revision' => $disposal->revision + 1])->save();
            AuditTrail::record('resource.disposal_cancelled', $disposal->resource()->firstOrFail(), $by, ['disposal' => $disposal->reference, 'reason' => $reason]);

            return $disposal;
        });
    }

    public static function notify(string $disposalId, ?string $actorId, string $event): void
    {
        $disposal = AssetDisposal::query()->with('resource:id,code,name')->find($disposalId);
        if ($disposal === null) {
            return;
        }
        $recipients = $event === 'disposal.requested' ? Notifications::holders(self::APPROVE) : [$disposal->requested_by];
        $title = match ($event) {
            'disposal.requested' => "{$disposal->reference}: disposal of {$disposal->resource->label()} to approve",
            'disposal.approved' => "{$disposal->reference} approved",
            default => "{$disposal->reference} rejected",
        };
        foreach (array_unique($recipients) as $userId) {
            Notifications::tell((string) $userId, [
                'category' => 'asset', 'event' => $event, 'title' => $title, 'body' => AssetDisposal::METHODS[$disposal->method].' · '.$disposal->reason,
                'subject_type' => 'disposal', 'subject_id' => $disposal->id, 'link' => "resources/{$disposal->resource_id}",
                'dedupe' => "disposal:{$disposal->id}:{$event}", 'email' => true,
            ], null, $actorId);
        }
    }

    private static function decide(AssetDisposal $disposal, User $by, string $to, ?string $note): AssetDisposal
    {
        abort_unless(self::approves(), 403, 'Only disposal approvers decide disposals.');

        return DB::transaction(function () use ($disposal, $by, $to, $note) {
            $disposal = AssetDisposal::query()->whereKey($disposal->id)->lockForUpdate()->firstOrFail();
            if ($disposal->status !== 'requested') {
                throw ValidationException::withMessages(['disposal' => 'This disposal was already decided.']);
            }
            if ($disposal->requested_by === $by->id) {
                throw ValidationException::withMessages(['decision_note' => 'Someone other than whoever asked for it decides.']);
            }
            // ADR-0039 D1: configured approval steps; only the last approval approves.
            $resource = $disposal->resource()->firstOrFail();
            if (! ApprovalFlow::decide('disposal', $disposal, $by, $to === 'approved', $note, ['category_id' => $resource->category_id, 'department_id' => $resource->department_id], $resource)['final']) {
                return $disposal;
            }
            $disposal->forceFill(['status' => $to, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note, 'revision' => $disposal->revision + 1])->save();
            AuditTrail::record("resource.disposal_{$to}", $resource, $by, ['disposal' => $disposal->reference, 'note' => $note]);
            Notifications::later(self::class, 'notify', [$disposal->id, $by->id, "disposal.{$to}"]);

            return $disposal;
        });
    }

    private static function text(mixed $value, int $max = 2000): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
