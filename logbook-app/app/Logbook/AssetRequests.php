<?php

namespace App\Logbook;

use App\Logbook\Models\AssetAllocation;
use App\Logbook\Models\AssetCheckout;
use App\Logbook\Models\AssetRequest;
use App\Logbook\Models\AssetRequestLine;
use App\Logbook\Models\AssetReservation;
use App\Logbook\Models\BookingPolicy;
use App\Logbook\Models\Dispatch;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Person;
use App\Logbook\Models\ReservationExtension;
use App\Logbook\Models\ResourceCategory;
use App\Models\User;
use App\Models\WorkspaceMember;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Miles\PlatformClient\Access\CurrentAccess;

/**
 * Internal asset requests, allocation and extensions (ADR-0036 phase 2).
 *
 * - A member asks for specific assets, or a number from a category, for a
 *   period and a purpose: a draft, then submitted. Booking rules decide
 *   what may be asked for (usage, departments, roles, durations, how far
 *   ahead); a rule that needs no approval approves it on submission.
 * - An approver (never the requester) reviews it, asks for more
 *   information, approves or rejects with a reason. Approval holds
 *   nothing and moves no custody.
 * - An allocator gives assets for each line through the one availability
 *   service: each becomes a confirmed, exclusive hold. Replacing an asset
 *   or taking it back keeps the earlier allocation, with its reason.
 * - Extensions are asked for and approved; the hold moves only then.
 * - Holds that need no handover complete at their end; others wait for
 *   check-out (phase 3) and expire unused. The request closes when all
 *   its holds are over.
 */
final class AssetRequests
{
    public const CREATE = 'logbook.requests.create';

    public const APPROVE = 'logbook.requests.approve';

    public const ALLOCATE = 'logbook.requests.allocate';

    public const VIEW_DEPARTMENT = 'logbook.requests.view_department';

    public static function creates(?Member $member = null): bool
    {
        return ($member ?? Member::current())->can(self::CREATE) || self::allocates($member);
    }

    public static function approves(?Member $member = null): bool
    {
        $member ??= Member::current();

        return $member->can(self::APPROVE) || $member->can(Access::MANAGE);
    }

    public static function allocates(?Member $member = null): bool
    {
        $member ??= Member::current();

        return $member->can(self::ALLOCATE) || $member->can('logbook.assets.manage') || $member->can(Access::MANAGE);
    }

    /** Sees every request: approvers, allocators, report readers and auditors. */
    public static function seesAll(?Member $member = null): bool
    {
        $member ??= Member::current();

        return self::approves($member) || self::allocates($member) || $member->can('logbook.reports.view') || $member->can('logbook.audit.view');
    }

    /** @return Builder<AssetRequest> */
    public static function visible(?Member $member = null): Builder
    {
        $member ??= Member::current();
        $query = AssetRequest::query();
        if (self::seesAll($member)) {
            return $query;
        }
        $departments = $member->reach(self::VIEW_DEPARTMENT);
        if ($member->can(self::VIEW_DEPARTMENT) && $departments === null) {
            return $query;
        }

        return $query->where(fn (Builder $q) => $q->where('requested_by', $member->id)
            ->orWhereIn('department_id', $departments ?? [])
            ->orWhereHas('allocations', fn (Builder $a) => $a->where('operator_id', $member->id)));
    }

    public static function find(string $id): AssetRequest
    {
        return self::visible()->findOrFail($id);
    }

    // ---- The request ----

    /**
     * Creates a draft, or changes one (draft or sent back for information).
     *
     * @param  array<string, mixed>  $data  purpose, project, destination, location_id, starts_at, ends_at, priority,
     *                                      requirements, operator_needed, department_id, lines: [{resource_id|category_id, quantity, note}]
     */
    public static function save(?AssetRequest $request, array $data, User $by): AssetRequest
    {
        abort_unless(self::creates(), 403, 'You do not request assets here.');
        [$fields, $lines] = self::input($data);

        return DB::transaction(function () use ($request, $fields, $lines, $by) {
            $revision = $fields['revision'];
            unset($fields['revision']);
            if ($request === null) {
                $request = AssetRequest::query()->create([
                    ...$fields,
                    'reference' => References::next(References::REQUESTS['sequence'], References::REQUESTS['prefix']),
                    'requested_by' => $by->id, 'status' => 'draft',
                ]);
                AuditTrail::record('request.created', $request, $by, ['period' => self::period($request)]);
            } else {
                $request = self::lock($request, $revision);
                if ($request->requested_by !== $by->id || ! in_array($request->status, ['draft', 'needs_info'], true)) {
                    throw ValidationException::withMessages(['request' => 'Only the requester changes a draft, or one sent back for more information.']);
                }
                $request->fill($fields);
                $changed = array_keys($request->getDirty());
                $request->revision++;
                $request->save();
                $request->lines()->delete();
                AuditTrail::record('request.changed', $request, $by, ['fields' => $changed]);
            }
            foreach ($lines as $i => $line) {
                AssetRequestLine::query()->create([...$line, 'request_id' => $request->id, 'sort' => $i]);
            }

            return $request;
        });
    }

    /** Sends a draft (or an answered request) to the approvers. */
    public static function submit(AssetRequest $request, User $by, ?string $answer = null): AssetRequest
    {
        return DB::transaction(function () use ($request, $by, $answer) {
            $request = self::lock($request, null);
            if ($request->requested_by !== $by->id) {
                throw ValidationException::withMessages(['request' => 'Only the requester sends it.']);
            }
            if (! in_array($request->status, ['draft', 'needs_info'], true)) {
                throw ValidationException::withMessages(['request' => 'It was already sent.']);
            }
            if ($request->ends_at->lte(now())) {
                throw ValidationException::withMessages(['ends_at' => 'The period is over. Change the dates first.']);
            }
            $lines = $request->lines()->with(['resource', 'category'])->get();
            if ($lines->isEmpty()) {
                throw ValidationException::withMessages(['lines' => 'Say which assets, or how many of which kind.']);
            }
            $errors = [];
            $approval = false;
            foreach ($lines as $line) {
                $policy = $line->resource !== null ? BookingPolicies::for($line->resource) : self::categoryPolicy($line->category_id);
                $what = $line->resource !== null ? $line->resource->label() : ($line->category->name ?? 'This line');
                foreach (self::policyErrors($policy, $request, true) as $error) {
                    $errors[] = "{$what}: {$error}";
                }
                $approval = $approval || $policy === null || $policy->approval_required;
            }
            if ($errors !== []) {
                throw ValidationException::withMessages(['lines' => implode(' ', $errors)]);
            }
            $resubmitted = $request->status === 'needs_info';
            $answer = self::text($answer, 2000);
            $request->forceFill(['status' => 'submitted', 'submitted_at' => now(), 'revision' => $request->revision + 1])->save();
            AuditTrail::record($resubmitted ? 'request.resubmitted' : 'request.submitted', $request, $by, ['answer' => $answer]);
            if (! $approval) {
                $request->forceFill(['status' => 'approved', 'decided_at' => now(), 'decision_note' => 'No approval needed under the booking rules.'])->save();
                AuditTrail::record('request.auto_approved', $request, null);
                Notifications::later(self::class, 'notify', [$request->id, $by->id, 'request.approved']);
            } else {
                Notifications::later(self::class, 'notify', [$request->id, $by->id, 'request.submitted']);
            }

            return $request;
        });
    }

    public static function review(AssetRequest $request, User $by): AssetRequest
    {
        return self::decide($request, $by, ['submitted'], 'under_review', null, 'request.review_started');
    }

    public static function askInfo(AssetRequest $request, User $by, ?string $question): AssetRequest
    {
        $question = self::text($question, 2000) ?? throw ValidationException::withMessages(['reason' => 'Say what you need to know.']);

        return self::decide($request, $by, AssetRequest::PENDING, 'needs_info', $question, 'request.info_requested');
    }

    public static function approve(AssetRequest $request, User $by, ?string $note): AssetRequest
    {
        return self::decide($request, $by, AssetRequest::PENDING, 'approved', self::text($note, 2000), 'request.approved');
    }

    public static function reject(AssetRequest $request, User $by, ?string $reason): AssetRequest
    {
        $reason = self::text($reason, 2000) ?? throw ValidationException::withMessages(['reason' => 'Say why it is rejected.']);

        return self::decide($request, $by, AssetRequest::PENDING, 'rejected', $reason, 'request.rejected');
    }

    /** The requester, an approver or an allocator cancels; every hold not yet checked out is released. */
    public static function cancel(AssetRequest $request, User $by, ?string $reason): AssetRequest
    {
        $reason = self::text($reason, 2000) ?? throw ValidationException::withMessages(['reason' => 'Say why it is cancelled.']);

        return DB::transaction(function () use ($request, $by, $reason) {
            $request = self::lock($request, null);
            if (in_array($request->status, AssetRequest::ENDED, true)) {
                throw ValidationException::withMessages(['request' => 'It is already '.strtolower(AssetRequest::STATUSES[$request->status]).'.']);
            }
            abort_unless($request->requested_by === $by->id || self::approves() || self::allocates(), 403, 'You do not cancel this request.');
            $allocations = $request->allocations()->where('status', 'active')->with('reservation')->get();
            if ($allocations->contains(fn (AssetAllocation $a) => $a->reservation?->status === 'active')
                || AssetCheckout::query()->where('request_id', $request->id)->whereIn('status', AssetCheckout::OPEN)->exists()) {
                throw ValidationException::withMessages(['request' => 'An asset is checked out on it: check it back in first.']);
            }
            foreach ($allocations as $allocation) {
                self::endAllocation($allocation, 'cancelled', $reason, $by);
            }
            $request->forceFill(['status' => 'cancelled', 'cancelled_by' => $by->id, 'cancelled_at' => now(), 'cancel_reason' => $reason, 'revision' => $request->revision + 1])->save();
            AuditTrail::record('request.cancelled', $request, $by, ['reason' => $reason, 'released' => $allocations->count() ?: null]);

            return $request;
        });
    }

    // ---- Allocation ----

    /**
     * Gives assets for a line and holds them for the request's period.
     *
     * @param  list<string>  $resourceIds
     */
    public static function allocate(AssetRequest $request, AssetRequestLine $line, array $resourceIds, ?string $operatorId, User $by): AssetRequest
    {
        abort_unless(self::allocates(), 403, 'Only asset allocators give assets for requests.');
        $resourceIds = array_values(array_unique(array_filter($resourceIds, fn (string $id) => $id !== '')));
        if ($resourceIds === []) {
            throw ValidationException::withMessages(['resource_ids' => 'Choose the assets to give.']);
        }

        return DB::transaction(function () use ($request, $line, $resourceIds, $operatorId, $by) {
            $request = self::lock($request, null);
            if (! in_array($request->status, AssetRequest::ALLOCATING, true)) {
                throw ValidationException::withMessages(['request' => 'Assets are given once the request is approved, until it ends.']);
            }
            abort_unless($line->request_id === $request->id, 404);
            $active = AssetAllocation::query()->where('line_id', $line->id)->where('status', 'active')->count();
            if ($active + count($resourceIds) > $line->quantity) {
                throw ValidationException::withMessages(['resource_ids' => 'That is more than it asks for ('.$line->quantity.').']);
            }
            $assets = LogResource::query()->whereIn('id', $resourceIds)->where('kind', 'asset')->get();
            if ($assets->count() !== count($resourceIds)) {
                throw ValidationException::withMessages(['resource_ids' => 'Choose assets of this workspace.']);
            }
            foreach ($assets as $asset) {
                self::mustFit($line, $asset, $request);
            }
            $operator = self::operator($operatorId, $assets->values()->all(), $request);
            AssetAvailability::claim($resourceIds, $request->starts_at, $request->ends_at, AssetAvailability::INTERNAL);
            foreach ($assets as $asset) {
                self::give($request, $line, $asset, $operator, $by, null, null);
            }
            self::recount($request);
            AuditTrail::record('request.allocated', $request, $by, [
                'assets' => $assets->map(fn (LogResource $r) => $r->label())->values()->all(), 'operator' => $operator !== null ? Tasks::name($operator) : null,
            ]);
            Notifications::later(self::class, 'notify', [$request->id, $by->id, 'request.allocated']);

            return $request;
        });
    }

    /** Swaps an allocated asset for another before it is checked out; the change and its reason stay recorded. */
    public static function replace(AssetAllocation $allocation, string $resourceId, ?string $reason, User $by): AssetAllocation
    {
        abort_unless(self::allocates(), 403, 'Only asset allocators replace assets.');
        $reason = self::text($reason, 500) ?? throw ValidationException::withMessages(['reason' => 'Say why it is replaced.']);

        return DB::transaction(function () use ($allocation, $resourceId, $reason, $by) {
            $allocation = AssetAllocation::query()->lockForUpdate()->findOrFail($allocation->id);
            $request = self::lock(AssetRequest::query()->findOrFail($allocation->request_id), null);
            self::mustBeOpen($allocation, $request);
            $asset = LogResource::query()->where('kind', 'asset')->find($resourceId) ?? throw ValidationException::withMessages(['resource_id' => 'Choose an asset of this workspace.']);
            if ($asset->id === $allocation->log_resource_id) {
                throw ValidationException::withMessages(['resource_id' => 'Choose a different asset.']);
            }
            $line = AssetRequestLine::query()->findOrFail($allocation->line_id);
            self::mustFit($line, $asset, $request);
            $operator = $allocation->operator_id !== null ? self::operator($allocation->operator_id, [$asset], $request) : null;
            $old = LogResource::query()->findOrFail($allocation->log_resource_id);
            self::endAllocation($allocation, 'replaced', $reason, $by);
            AssetAvailability::claim([$asset->id], $request->starts_at, $request->ends_at, AssetAvailability::INTERNAL, [], 'resource_id');
            $new = self::give($request, $line, $asset, $operator, $by, $allocation->id, $reason);
            AuditTrail::record('request.asset_replaced', $request, $by, ['from' => $old->label(), 'to' => $asset->label(), 'reason' => $reason]);
            Notifications::later(self::class, 'notify', [$request->id, $by->id, 'request.asset_replaced']);

            return $new;
        });
    }

    /** Takes an allocated asset back before check-out; the request returns to waiting for it. */
    public static function release(AssetAllocation $allocation, ?string $reason, User $by): AssetRequest
    {
        abort_unless(self::allocates(), 403, 'Only asset allocators take assets back.');
        $reason = self::text($reason, 500) ?? throw ValidationException::withMessages(['reason' => 'Say why it is taken back.']);

        return DB::transaction(function () use ($allocation, $reason, $by) {
            $allocation = AssetAllocation::query()->lockForUpdate()->findOrFail($allocation->id);
            $request = self::lock(AssetRequest::query()->findOrFail($allocation->request_id), null);
            self::mustBeOpen($allocation, $request);
            $label = LogResource::query()->findOrFail($allocation->log_resource_id)->label();
            self::endAllocation($allocation, 'cancelled', $reason, $by);
            self::recount($request);
            AuditTrail::record('request.asset_released', $request, $by, ['asset' => $label, 'reason' => $reason]);

            return $request;
        });
    }

    /** Ends a hold that needs no handover early (the meeting finished): it was used, not cancelled. */
    public static function finish(AssetAllocation $allocation, User $by): AssetRequest
    {
        return DB::transaction(function () use ($allocation, $by) {
            $allocation = AssetAllocation::query()->lockForUpdate()->findOrFail($allocation->id);
            $request = self::lock(AssetRequest::query()->findOrFail($allocation->request_id), null);
            abort_unless($request->requested_by === $by->id || self::allocates(), 403, 'You do not finish this booking.');
            $hold = $allocation->reservation()->first();
            if ($allocation->status !== 'active' || $hold === null || $hold->status !== 'confirmed') {
                throw ValidationException::withMessages(['allocation' => 'Only a confirmed booking is marked finished.']);
            }
            if ($hold->handover) {
                throw ValidationException::withMessages(['allocation' => 'This asset is handed over: it finishes when it is checked back in.']);
            }
            if ($hold->starts_at->isFuture()) {
                throw ValidationException::withMessages(['allocation' => 'It has not started yet: cancel it instead.']);
            }
            AssetAvailability::settle('request', $allocation->id, 'completed');
            AuditTrail::record('request.booking_finished', $request, $by, ['asset' => LogResource::query()->findOrFail($allocation->log_resource_id)->label()]);
            self::closeIfDone($request);

            return $request;
        });
    }

    /**
     * Books assets straight away for an activity, without a separate
     * approval: an allocator's own approved request, with the same checks.
     *
     * @param  array<string, mixed>  $data  as save(), plus resource_ids and operator_id
     */
    public static function bookDirectly(array $data, User $by): AssetRequest
    {
        abort_unless(self::allocates(), 403, 'Only asset allocators book directly.');
        $ids = array_values(array_unique(array_filter(is_array($data['resource_ids'] ?? null) ? $data['resource_ids'] : [], 'is_string')));
        if ($ids === []) {
            throw ValidationException::withMessages(['resource_ids' => 'Choose the assets to book.']);
        }

        return DB::transaction(function () use ($data, $ids, $by) {
            $request = self::save(null, [...$data, 'lines' => array_map(fn ($id) => ['resource_id' => $id], $ids)], $by);
            $request->forceFill(['status' => 'approved', 'submitted_at' => now(), 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => 'Booked directly.'])->save();
            AuditTrail::record('request.booked_directly', $request, $by);
            foreach ($request->lines()->get() as $line) {
                self::allocate($request, $line, [(string) $line->log_resource_id], is_string($data['operator_id'] ?? null) && $data['operator_id'] !== '' ? $data['operator_id'] : null, $by);
            }

            return $request->fresh() ?? $request;
        });
    }

    // ---- Extensions ----

    public static function askExtension(AssetAllocation $allocation, mixed $newEnds, ?string $reason, User $by): ReservationExtension
    {
        $ends = AssetAvailability::moment($newEnds) ?? throw ValidationException::withMessages(['requested_ends_at' => 'Give the new return date and time.']);
        $reason = self::text($reason, 2000) ?? throw ValidationException::withMessages(['reason' => 'Say why it is needed longer.']);

        return DB::transaction(function () use ($allocation, $ends, $reason, $by) {
            $allocation = AssetAllocation::query()->lockForUpdate()->findOrFail($allocation->id);
            $request = AssetRequest::query()->findOrFail($allocation->request_id);
            abort_unless($request->requested_by === $by->id || $allocation->operator_id === $by->id || self::allocates(), 403, 'You do not extend this booking.');
            $hold = $allocation->reservation()->first();
            if ($allocation->status !== 'active' || $hold === null || ! in_array($hold->status, ['confirmed', 'active'], true)) {
                throw ValidationException::withMessages(['requested_ends_at' => 'Only a confirmed booking, or one checked out, is extended.']);
            }
            if (! $ends->gt($hold->ends_at)) {
                throw ValidationException::withMessages(['requested_ends_at' => 'Give a return after the current one ('.AssetAvailability::local($hold->ends_at).').']);
            }
            $policy = BookingPolicies::for(LogResource::query()->findOrFail($allocation->log_resource_id));
            if ($policy !== null && ! $policy->extensions_allowed) {
                throw ValidationException::withMessages(['requested_ends_at' => 'Its booking rule does not allow extensions.']);
            }
            if (ReservationExtension::query()->where('reservation_id', $hold->id)->where('status', 'pending')->exists()) {
                throw ValidationException::withMessages(['requested_ends_at' => 'An extension is already waiting for a decision.']);
            }
            $extension = ReservationExtension::query()->create([
                'reservation_id' => $hold->id, 'request_id' => $request->id, 'previous_ends_at' => $hold->ends_at, 'requested_ends_at' => $ends,
                'reason' => $reason, 'requested_by' => $by->id,
            ]);
            AuditTrail::record('request.extension_requested', $request, $by, [
                'asset' => LogResource::query()->findOrFail($hold->log_resource_id)->label(), 'from' => AssetAvailability::local($hold->ends_at), 'to' => AssetAvailability::local($ends), 'reason' => $reason,
            ]);
            Notifications::later(self::class, 'notifyExtension', [$extension->id, $by->id, 'extension.requested']);

            return $extension;
        });
    }

    /** Approves (the hold moves, after the same checks as a booking) or rejects an extension. */
    public static function decideExtension(ReservationExtension $extension, bool $approve, ?string $note, User $by): ReservationExtension
    {
        abort_unless(self::approves() || self::allocates(), 403, 'Only approvers decide extensions.');
        $note = self::text($note, 2000);
        if (! $approve && $note === null) {
            throw ValidationException::withMessages(['reason' => 'Say why it is refused.']);
        }

        return DB::transaction(function () use ($extension, $approve, $note, $by) {
            $extension = ReservationExtension::query()->lockForUpdate()->findOrFail($extension->id);
            if ($extension->status !== 'pending') {
                throw ValidationException::withMessages(['extension' => 'It was already decided.']);
            }
            if ($extension->requested_by === $by->id) {
                throw ValidationException::withMessages(['reason' => 'Someone other than whoever asked for it decides.']);
            }
            $hold = AssetReservation::query()->lockForUpdate()->findOrFail($extension->reservation_id);
            $request = $extension->request_id !== null ? AssetRequest::query()->find($extension->request_id) : null;
            $resource = LogResource::query()->findOrFail($hold->log_resource_id);
            if ($approve) {
                if (! in_array($hold->status, ['confirmed', 'active'], true)) {
                    throw ValidationException::withMessages(['extension' => 'The booking is over: there is nothing to extend.']);
                }
                $policy = BookingPolicies::for($resource);
                if ($policy?->max_minutes !== null && $hold->starts_at->diffInMinutes($extension->requested_ends_at) > $policy->max_minutes) {
                    throw ValidationException::withMessages(['extension' => 'That is longer than its booking rule allows.']);
                }
                // Only the added time is checked: the rest is already the hold's own.
                AssetAvailability::claim([$resource->id], $hold->ends_at, $extension->requested_ends_at, AssetAvailability::INTERNAL, [$hold->id], 'extension');
                AssetAvailability::hold($resource->id, $hold->source, $hold->source_id, ['ends_at' => $extension->requested_ends_at], 'extension');
            }
            $extension->forceFill(['status' => $approve ? 'approved' : 'rejected', 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note])->save();
            if ($request !== null) {
                AuditTrail::record($approve ? 'request.extended' : 'request.extension_refused', $request, $by, [
                    'asset' => $resource->label(), 'from' => AssetAvailability::local($extension->previous_ends_at),
                    'to' => AssetAvailability::local($extension->requested_ends_at), 'note' => $note,
                ]);
            }
            Notifications::later(self::class, 'notifyExtension', [$extension->id, $by->id, $approve ? 'extension.approved' : 'extension.rejected']);

            return $extension;
        });
    }

    // ---- Over time (logbook:operations) ----

    /**
     * Holds past their end: those needing no handover were used and
     * complete; those needing a check-out that never happened expire.
     * Requests with nothing left close.
     */
    public static function sweep(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $done = 0;
        $holds = AssetReservation::query()->where('source', 'request')->where('status', 'confirmed')->where('ends_at', '<=', $now)
            ->whereNotIn('id', AssetCheckout::query()->where('status', 'pending')->select('reservation_id'))->get();
        foreach ($holds as $hold) {
            AssetAvailability::settle('request', (string) $hold->source_id, $hold->handover ? 'expired' : 'completed');
            $done++;
        }
        $open = AssetRequest::query()->whereIn('status', AssetRequest::ALLOCATING)->where('ends_at', '<=', $now)->get();
        foreach ($open as $request) {
            self::closeIfDone($request);
        }

        return $done;
    }

    // ---- Notices ----

    public static function notify(string $requestId, ?string $actorId, string $event): void
    {
        $request = AssetRequest::query()->find($requestId);
        if ($request === null) {
            return;
        }
        $inDepartment = fn (Member $m) => self::reaches($m, $request);
        $operators = AssetAllocation::query()->where('request_id', $request->id)->where('status', 'active')->whereNotNull('operator_id')->pluck('operator_id')->all();
        $recipients = match ($event) {
            'request.submitted' => Notifications::holders(self::APPROVE, $inDepartment),
            'request.approved' => [$request->requested_by, ...Notifications::holders(self::ALLOCATE, $inDepartment)],
            'request.allocated', 'request.asset_replaced' => [$request->requested_by, ...$operators],
            default => [$request->requested_by],
        };
        $title = match ($event) {
            'request.submitted' => "{$request->reference}: asset request to review",
            'request.approved' => "{$request->reference} approved: assets to allocate",
            'request.rejected' => "{$request->reference} rejected",
            'request.needs_info' => "{$request->reference}: more information needed",
            'request.allocated' => "{$request->reference}: assets reserved for you",
            'request.asset_replaced' => "{$request->reference}: an asset was replaced",
            default => "{$request->reference} updated",
        };
        $body = match ($event) {
            'request.rejected', 'request.approved' => $request->decision_note ?? $request->purpose,
            'request.needs_info' => $request->info_requested,
            default => $request->purpose.' · '.self::period($request),
        };
        foreach (array_unique(array_map('strval', $recipients)) as $userId) {
            if ($userId === $actorId && $event !== 'request.approved') {
                continue;
            }
            Notifications::tell($userId, [
                'category' => 'asset', 'event' => $event, 'title' => $title, 'body' => $body,
                'subject_type' => 'asset_request', 'subject_id' => $request->id, 'link' => "requests/{$request->id}",
                'dedupe' => "request:{$request->id}:{$event}:{$request->revision}", 'email' => in_array($event, ['request.allocated', 'request.rejected'], true),
            ], null, $actorId);
        }
    }

    public static function notifyExtension(string $extensionId, ?string $actorId, string $event): void
    {
        $extension = ReservationExtension::query()->with('reservation.resource:id,code,name')->find($extensionId);
        if ($extension === null || $extension->request_id === null) {
            return;
        }
        $request = AssetRequest::query()->find($extension->request_id);
        if ($request === null) {
            return;
        }
        $label = $extension->reservation->resource->label();
        $recipients = $event === 'extension.requested'
            ? [...Notifications::holders(self::APPROVE, fn (Member $m) => self::reaches($m, $request)), ...Notifications::holders(self::ALLOCATE)]
            : [$extension->requested_by];
        $title = match ($event) {
            'extension.requested' => "{$request->reference}: extension of {$label} to decide",
            'extension.approved' => "{$request->reference}: {$label} extended",
            default => "{$request->reference}: extension of {$label} refused",
        };
        foreach (array_unique(array_map('strval', $recipients)) as $userId) {
            if ($userId === $actorId) {
                continue;
            }
            Notifications::tell($userId, [
                'category' => 'asset', 'event' => $event, 'title' => $title,
                'body' => 'Until '.AssetAvailability::local($extension->requested_ends_at).' · '.($extension->decision_note ?? $extension->reason),
                'subject_type' => 'asset_request', 'subject_id' => $request->id, 'link' => "requests/{$request->id}",
                'dedupe' => "extension:{$extension->id}:{$event}",
            ], null, $actorId);
        }
    }

    // ---- Presentation helpers ----

    /** The rule a category line follows. */
    public static function categoryPolicy(?string $categoryId): ?BookingPolicy
    {
        return $categoryId === null ? null : BookingPolicy::query()->where('category_id', $categoryId)->first();
    }

    /**
     * Assets that could be given for a line, each with why not when it
     * cannot: same category (or the asset asked for), checked by the one
     * availability service for the request's period.
     *
     * @return list<array{id: string, label: string, location: string|null, free: bool, why: list<string>}>
     */
    public static function candidates(AssetRequest $request, AssetRequestLine $line): array
    {
        $query = LogResource::query()->where('kind', 'asset')->whereNotIn('lifecycle_stage', ['disposed', 'retired'])->with('location.parent')->orderBy('code');
        $line->log_resource_id !== null ? $query->whereKey($line->log_resource_id) : $query->where('category_id', $line->category_id);
        $taken = AssetAllocation::query()->where('request_id', $request->id)->where('status', 'active')->pluck('log_resource_id')->map(fn ($id) => (string) $id)->all();

        return array_values($query->limit(60)->get()->reject(fn (LogResource $r) => in_array($r->id, $taken, true))->map(function (LogResource $r) use ($request) {
            $why = array_column(AssetAvailability::conflicts($r, $request->starts_at, $request->ends_at, AssetAvailability::INTERNAL), 'reason');
            foreach (self::policyErrors(BookingPolicies::for($r), $request, false) as $error) {
                $why[] = $error;
            }

            return ['id' => $r->id, 'label' => $r->label(), 'location' => $r->location?->path(), 'free' => $why === [], 'why' => $why];
        })->all());
    }

    public static function period(AssetRequest $request): string
    {
        return AssetAvailability::local($request->starts_at).' to '.AssetAvailability::local($request->ends_at);
    }

    // ---- Internals ----

    /**
     * What the booking rule says against this request: null rule, wrong
     * use, department, role (for the requester, at submission), duration,
     * how far ahead.
     *
     * @return list<string>
     */
    private static function policyErrors(?BookingPolicy $policy, AssetRequest $request, bool $asRequester): array
    {
        if ($policy === null) {
            return ['it is not booked (no booking rule).'];
        }
        $errors = [];
        if (! in_array($policy->usage, BookingPolicy::INTERNAL, true)) {
            $errors[] = 'its booking rule is "'.BookingPolicy::USAGES[$policy->usage].'".';
        }
        if ($policy->department_ids !== null && ! in_array($request->department_id, $policy->department_ids, true)) {
            $errors[] = 'your department does not book it.';
        }
        if ($asRequester && $policy->roles !== null) {
            $access = app(CurrentAccess::class)->get();
            if ($access !== null && array_intersect($policy->roles, $access->roleKeys()) === []) {
                $errors[] = 'your role does not book it.';
            }
        }
        $minutes = $request->starts_at->diffInMinutes($request->ends_at);
        if ($policy->min_minutes !== null && $minutes < $policy->min_minutes) {
            $errors[] = 'it is booked for at least '.self::duration($policy->min_minutes).'.';
        }
        if ($policy->max_minutes !== null && $minutes > $policy->max_minutes) {
            $errors[] = 'it is booked for at most '.self::duration($policy->max_minutes).'.';
        }
        if ($policy->advance_days !== null && $request->starts_at->gt(CarbonImmutable::now()->addDays($policy->advance_days))) {
            $errors[] = "it is booked at most {$policy->advance_days} days ahead.";
        }

        return $errors;
    }

    private static function duration(int $minutes): string
    {
        return match (true) {
            $minutes % 1440 === 0 => ($minutes / 1440).' '.($minutes === 1440 ? 'day' : 'days'),
            $minutes % 60 === 0 => ($minutes / 60).' '.($minutes === 60 ? 'hour' : 'hours'),
            default => "{$minutes} minutes",
        };
    }

    /** The asset may be given for this line: the one asked for, or of its category, and its rule allows the request. */
    private static function mustFit(AssetRequestLine $line, LogResource $asset, AssetRequest $request): void
    {
        if ($line->log_resource_id !== null ? $asset->id !== $line->log_resource_id : $asset->category_id !== $line->category_id) {
            throw ValidationException::withMessages(['resource_ids' => "{$asset->label()} is not what this line asks for."]);
        }
        $errors = self::policyErrors(BookingPolicies::for($asset), $request, false);
        if ($errors !== []) {
            throw ValidationException::withMessages(['resource_ids' => "{$asset->label()}: ".implode(' ', $errors)]);
        }
    }

    /**
     * The operator or driver, when given: a member, licensed for what the
     * assets' rules require on the first day.
     *
     * @param  array<int, LogResource>  $assets
     */
    private static function operator(?string $operatorId, array $assets, AssetRequest $request): ?string
    {
        if ($operatorId === null || $operatorId === '') {
            return null;
        }
        if (! WorkspaceMember::query()->ofUser($operatorId)->exists()) {
            throw ValidationException::withMessages(['operator_id' => 'Choose a member of this workspace.']);
        }
        $day = AssetAvailability::local($request->starts_at);
        $day = substr($day, 0, 10);
        $person = Person::query()->where('user_id', $operatorId)->first();
        foreach ($assets as $asset) {
            $policy = BookingPolicies::for($asset);
            $class = $policy !== null && $policy->licence_class !== null ? $policy->licence_class : $asset->vehicle?->licence_class;
            if ($class !== null && $class !== '' && ($person === null || ! $person->licensedFor($class, $day))) {
                throw ValidationException::withMessages(['operator_id' => Tasks::name($operatorId)." has no valid class {$class} licence on {$day} (see People)."]);
            }
        }

        return $operatorId;
    }

    private static function give(AssetRequest $request, AssetRequestLine $line, LogResource $asset, ?string $operator, User $by, ?string $replaces, ?string $reason): AssetAllocation
    {
        $policy = BookingPolicies::for($asset);
        $allocation = AssetAllocation::query()->create([
            'request_id' => $request->id, 'line_id' => $line->id, 'log_resource_id' => $asset->id, 'operator_id' => $operator,
            'replaces_id' => $replaces, 'reason' => $reason, 'allocated_by' => $by->id,
        ]);
        $hold = AssetAvailability::hold($asset->id, 'request', $allocation->id, [
            'status' => 'confirmed', 'exclusive' => true, 'starts_at' => $request->starts_at, 'ends_at' => $request->ends_at,
            'for_user_id' => $request->requested_by, 'department_id' => $request->department_id, 'project' => $request->project,
            'purpose' => mb_substr("{$request->reference} · {$request->purpose}", 0, 500), 'responsible_id' => $policy?->manager_id,
            'operator_id' => $operator, 'created_by' => $by->id, 'confirmed_by' => $by->id, 'confirmed_at' => now(),
            'handover' => BookingPolicies::needsHandover($policy),
        ]);
        $allocation->forceFill(['reservation_id' => $hold->id])->save();
        AuditTrail::record('resource.reserved', $asset, $by, ['request' => $request->reference, 'from' => AssetAvailability::local($request->starts_at), 'to' => AssetAvailability::local($request->ends_at)]);

        return $allocation;
    }

    private static function endAllocation(AssetAllocation $allocation, string $status, string $reason, User $by): void
    {
        if (Dispatch::query()->where('asset_allocation_id', $allocation->id)->where('status', 'started')->exists()) {
            throw ValidationException::withMessages(['allocation' => 'A trip on this booking has started: finish it first.']);
        }
        // Trips planned from the booking go with it (phase 4).
        foreach (Dispatch::query()->where('asset_allocation_id', $allocation->id)->where('status', 'planned')->get() as $trip) {
            Dispatches::cancel($trip, mb_substr("Booking ended: {$reason}", 0, 500), $by);
        }
        $allocation->forceFill(['status' => $status, 'ended_by' => $by->id, 'ended_at' => now(), 'reason' => $allocation->reason ?? $reason])->save();
        AssetAvailability::settle('request', $allocation->id, 'cancelled', $by->id, $reason);
    }

    private static function mustBeOpen(AssetAllocation $allocation, AssetRequest $request): void
    {
        if ($allocation->status !== 'active' || in_array($request->status, AssetRequest::ENDED, true)) {
            throw ValidationException::withMessages(['allocation' => 'This allocation is no longer current.']);
        }
        if (AssetCheckout::query()->where('allocation_id', $allocation->id)->where('status', 'pending')->exists()) {
            throw ValidationException::withMessages(['allocation' => 'It is being checked out: the receiver confirms or declines first.']);
        }
        $hold = $allocation->reservation()->first();
        if ($hold !== null && $hold->status !== 'confirmed') {
            throw ValidationException::withMessages(['allocation' => $hold->status === 'active' ? 'It is checked out: check it back in first.' : 'Its booking is over.']);
        }
    }

    /** Allocated, partly allocated or waiting, from the active allocations per line. */
    private static function recount(AssetRequest $request): void
    {
        $given = AssetAllocation::query()->where('request_id', $request->id)->where('status', 'active')
            ->toBase()->select(['line_id as k'])->selectRaw('count(*) as n')->groupBy('line_id')->pluck('n', 'k');
        $lines = $request->lines()->get();
        $filled = $lines->filter(fn (AssetRequestLine $l) => (int) ($given[$l->id] ?? 0) >= $l->quantity)->count();
        $status = match (true) {
            $filled === $lines->count() && $lines->isNotEmpty() => 'allocated',
            $given->sum() > 0 => 'partially_allocated',
            default => 'approved',
        };
        if ($status !== $request->status) {
            $request->forceFill(['status' => $status, 'revision' => $request->revision + 1])->save();
        }
    }

    /** Closes a request once its period is over and none of its holds is still current. */
    public static function closeIfDone(AssetRequest $request): void
    {
        if (! in_array($request->status, AssetRequest::ALLOCATING, true)) {
            return;
        }
        $holds = AssetReservation::query()->where('source', 'request')
            ->whereIn('source_id', AssetAllocation::query()->where('request_id', $request->id)->select('id'));
        $current = (clone $holds)->whereIn('status', AssetReservation::HOLDING)->exists();
        if ($current || ($request->ends_at->isFuture() && (clone $holds)->whereIn('status', ['completed', 'expired'])->doesntExist())) {
            return;
        }
        $request->forceFill(['status' => 'closed', 'closed_at' => now(), 'revision' => $request->revision + 1])->save();
        AuditTrail::record('request.closed', $request, null, ['unfulfilled' => (clone $holds)->whereIn('status', ['completed'])->doesntExist() ? true : null]);
    }

    /** @param  list<string>  $from */
    private static function decide(AssetRequest $request, User $by, array $from, string $to, ?string $note, string $action): AssetRequest
    {
        abort_unless(self::approves(), 403, 'Only request approvers decide requests.');

        return DB::transaction(function () use ($request, $by, $from, $to, $note, $action) {
            $request = self::lock($request, null);
            if (! in_array($request->status, $from, true)) {
                throw ValidationException::withMessages(['request' => 'It is '.strtolower(AssetRequest::STATUSES[$request->status]).': that is not possible now.']);
            }
            if ($request->requested_by === $by->id) {
                throw ValidationException::withMessages(['reason' => 'Someone other than whoever asked for it decides.']);
            }
            if (! self::reaches(Member::current(), $request, self::APPROVE)) {
                abort(403, 'This request is outside the departments you approve for.');
            }
            // ADR-0039 D1: configured approval steps; only the last approval approves.
            if (in_array($to, ['approved', 'rejected'], true)) {
                $line = $request->lines()->with('resource:id,category_id')->first();
                $context = ['department_id' => $request->department_id, 'category_id' => $line->category_id ?? $line->resource->category_id ?? null];
                if (! ApprovalFlow::decide('asset_request', $request, $by, $to === 'approved', $note, $context)['final']) {
                    $request->forceFill(['status' => 'under_review', 'revision' => $request->revision + 1])->save();

                    return $request;
                }
            }
            $request->forceFill([
                'status' => $to, 'revision' => $request->revision + 1, 'approver_id' => $by->id,
                ...($to === 'needs_info' ? ['info_requested' => $note] : []),
                ...(in_array($to, ['approved', 'rejected'], true) ? ['decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note] : []),
            ])->save();
            AuditTrail::record($action, $request, $by, ['note' => $note]);
            if ($to !== 'under_review') {
                Notifications::later(self::class, 'notify', [$request->id, $by->id, $to === 'needs_info' ? 'request.needs_info' : "request.{$to}"]);
            }

            return $request;
        });
    }

    /** The member's permission covers the request's department (or the whole workspace). */
    private static function reaches(Member $member, AssetRequest $request, string $permission = self::APPROVE): bool
    {
        if ($member->can(Access::MANAGE)) {
            return true;
        }
        $reach = $member->reach($permission);

        return $reach === null || ($request->department_id !== null && in_array($request->department_id, $reach, true));
    }

    private static function lock(AssetRequest $request, mixed $revision): AssetRequest
    {
        $locked = AssetRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
        if ($revision !== null && $revision !== '' && (int) $revision !== $locked->revision) {
            throw ValidationException::withMessages(['request' => 'Someone changed this request since you opened it. Reload to see their change.']);
        }

        return $locked;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     */
    private static function input(array $data): array
    {
        $errors = [];
        $purpose = self::text($data['purpose'] ?? null, 500) ?? ($errors['purpose'] = 'Say what it is for.');
        $starts = AssetAvailability::moment($data['starts_at'] ?? null);
        $ends = AssetAvailability::moment($data['ends_at'] ?? null);
        if ($starts === null) {
            $errors['starts_at'] = 'Give the start date and time.';
        }
        if ($ends === null) {
            $errors['ends_at'] = 'Give the return date and time.';
        } elseif ($starts !== null && $ends->lte($starts)) {
            $errors['ends_at'] = 'The return comes after the start.';
        } elseif ($ends->lte(now())) {
            $errors['ends_at'] = 'The return has already passed.';
        }
        $priority = is_string($data['priority'] ?? null) && $data['priority'] !== '' ? $data['priority'] : 'normal';
        if (! array_key_exists($priority, AssetRequest::PRIORITIES)) {
            $errors['priority'] = 'Choose a priority.';
        }
        $location = is_string($data['location_id'] ?? null) && $data['location_id'] !== '' ? $data['location_id'] : null;
        if ($location !== null && ! Location::query()->whereKey($location)->exists()) {
            $errors['location_id'] = 'Choose a location of this workspace.';
        }
        $department = is_string($data['department_id'] ?? null) && $data['department_id'] !== '' ? $data['department_id'] : null;
        if ($department !== null && ! array_key_exists($department, Departments::names())) {
            $errors['department_id'] = 'Choose one of the workspace departments.';
        }
        $department ??= Person::query()->where('user_id', auth()->id())->value('department_id');
        $lines = [];
        foreach (is_array($data['lines'] ?? null) ? array_values($data['lines']) : [] as $i => $raw) {
            if (! is_array($raw)) {
                continue;
            }
            $resource = is_string($raw['resource_id'] ?? null) && $raw['resource_id'] !== '' ? $raw['resource_id'] : null;
            $category = $resource === null && is_string($raw['category_id'] ?? null) && $raw['category_id'] !== '' ? $raw['category_id'] : null;
            $quantity = $resource !== null ? 1 : (int) ($raw['quantity'] ?? 1);
            if ($resource !== null && ! LogResource::query()->whereKey($resource)->where('kind', 'asset')->exists()) {
                $errors["lines.{$i}"] = 'Choose an asset of this workspace.';
            } elseif ($resource === null && ($category === null || ! ResourceCategory::query()->whereKey($category)->exists())) {
                $errors["lines.{$i}"] = 'Choose an asset, or a kind of asset.';
            } elseif ($quantity < 1 || $quantity > 50) {
                $errors["lines.{$i}"] = 'Ask for 1 to 50.';
            }
            $lines[] = ['log_resource_id' => $resource, 'category_id' => $category, 'quantity' => $quantity, 'note' => self::text($raw['note'] ?? null, 500)];
        }
        if ($lines === []) {
            $errors['lines'] = 'Say which assets, or how many of which kind.';
        } elseif (count($lines) > 20) {
            $errors['lines'] = 'At most 20 lines on one request.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [[
            'purpose' => $purpose, 'project' => self::text($data['project'] ?? null, 120), 'destination' => self::text($data['destination'] ?? null, 200),
            'location_id' => $location, 'starts_at' => $starts, 'ends_at' => $ends, 'priority' => $priority,
            'requirements' => self::text($data['requirements'] ?? null, 4000),
            'operator_needed' => filter_var($data['operator_needed'] ?? false, FILTER_VALIDATE_BOOL),
            'department_id' => $department, 'revision' => $data['revision'] ?? null,
        ], $lines];
    }

    private static function text(mixed $value, int $max): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, $max) : null;
    }
}
