<?php

namespace App\Logbook;

use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\MaintenanceIssue;
use App\Logbook\Models\MaintenancePlan;
use App\Models\User;
use App\Models\WorkspaceMember;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Maintenance records (ADR-0034 decision 6, §15, §16): one record from the
 * request to the verified repair.
 *
 * - Requested by holders of maintenance.request (and those who fix or keep
 *   assets), for one asset, covering any of its open issues.
 * - Approved or rejected by holders of maintenance.approve, never by
 *   whoever requested it. Preventive records from a plan start approved.
 * - Assigned as a work order to a member and/or an outside provider; the
 *   assignee (or an approver) starts and completes it, saying what was
 *   done, the parts, hours, reading and cost in its own currency.
 * - Verified by an approver other than whoever completed it: only then do
 *   the covered issues resolve, the plan's next cycle start, and the
 *   asset come back from "under maintenance". Work that is not right goes
 *   back to in progress.
 */
final class MaintenanceWork
{
    public const REQUEST = 'logbook.maintenance.request';

    public const APPROVE = 'logbook.maintenance.approve';

    /** Who may ask for maintenance. */
    public static function requests(?Member $member = null): bool
    {
        $member ??= Member::current();
        foreach ([self::REQUEST, self::APPROVE, Exceptions::RESOLVE, 'logbook.assets.manage', 'logbook.manage'] as $permission) {
            if ($member->can($permission)) {
                return true;
            }
        }

        return false;
    }

    public static function approves(?Member $member = null): bool
    {
        $member ??= Member::current();

        return $member->can(self::APPROVE) || $member->can('logbook.manage');
    }

    /**
     * Records a member sees: all of them for those who request, approve,
     * fix or keep assets; otherwise the ones they asked for or work on.
     *
     * @return Builder<Maintenance>
     */
    public static function visible(?Member $member = null): Builder
    {
        $member ??= Member::current();
        $query = Maintenance::query();
        if (self::requests($member) || $member->can('logbook.reports.view')) {
            // ADR-0039 B3/D4: within the member's branch reach, and always their own.
            return $query->where(fn (Builder $q) => $q->whereIn('resource_id', Assets::visible($member)->select('id'))
                ->orWhere('requested_by', $member->id)->orWhere('assignee_id', $member->id));
        }

        return $query->where(fn (Builder $q) => $q->where('requested_by', $member->id)->orWhere('assignee_id', $member->id));
    }

    public static function find(string $id): Maintenance
    {
        return self::visible()->findOrFail($id);
    }

    /** Works on it: the assignee, or an approver. */
    public static function works(Maintenance $record, ?Member $member = null): bool
    {
        $member ??= Member::current();

        return $record->assignee_id === $member->id || self::approves($member);
    }

    /**
     * @param  array<string, mixed>  $data  resource_id, title, description, priority, take_out_of_service, issue_ids, due_on
     */
    public static function request(array $data, User $by): Maintenance
    {
        abort_unless(self::requests(), 403, 'You do not request maintenance here.');
        $errors = [];
        $resource = is_string($data['resource_id'] ?? null) ? LogResource::query()->find($data['resource_id']) : null;
        if ($resource === null) {
            $errors['resource_id'] = 'Choose an asset of this workspace.';
        } elseif (in_array($resource->lifecycle_stage, ['disposed', 'retired'], true)) {
            $errors['resource_id'] = 'This asset is '.$resource->lifecycle_stage.'.';
        }
        $title = self::text($data['title'] ?? null, 160);
        if ($title === null) {
            $errors['title'] = 'Say what needs doing, in up to 160 characters.';
        }
        $priority = $data['priority'] ?? 'normal';
        if (! array_key_exists((string) $priority, Maintenance::PRIORITIES)) {
            $errors['priority'] = 'Choose a priority.';
        }
        $issueIds = array_values(array_unique(array_filter((array) ($data['issue_ids'] ?? []), 'is_string')));
        $issues = $issueIds === [] || $resource === null ? collect() : Exceptions::visible()->whereIn('id', $issueIds)->get();
        if ($resource !== null && ($issues->count() !== count($issueIds) || $issues->contains(fn (LogException $e) => $e->resource_id !== $resource->id || ! $e->isOpen()))) {
            $errors['issue_ids'] = 'Choose open issues of this asset that you can see.';
        }
        $due = self::date($data['due_on'] ?? null);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($data, $by, $resource, $title, $priority, $issues, $due) {
            $record = Maintenance::query()->create([
                'reference' => References::next(References::MAINTENANCE['sequence'], References::MAINTENANCE['prefix']),
                'resource_id' => $resource->id,
                'kind' => 'corrective',
                'title' => $title,
                'description' => self::text($data['description'] ?? null),
                'priority' => $priority,
                'take_out_of_service' => (bool) ($data['take_out_of_service'] ?? false),
                'requested_by' => $by->id,
                'due_on' => $due?->toDateString(),
            ]);
            foreach ($issues as $issue) {
                MaintenanceIssue::query()->create(['maintenance_id' => $record->id, 'exception_id' => $issue->id]);
            }
            AuditTrail::record('maintenance.requested', $record, $by, ['asset' => $resource->label(), 'issues' => $issues->pluck('reference')->all()]);
            Notifications::later(self::class, 'notifyApprovers', [$record->id, $by->id, 'maintenance.requested']);

            return $record;
        });
    }

    /** A preventive record for a plan's due cycle: approved from the start, once per cycle. */
    public static function fromPlan(MaintenancePlan $plan, string $cycle, ?CarbonImmutable $dueOn, string $why): ?Maintenance
    {
        if (Maintenance::query()->where('plan_cycle', "{$plan->id}:{$cycle}")->exists()) {
            return null;
        }

        return DB::transaction(function () use ($plan, $cycle, $dueOn, $why) {
            $record = Maintenance::query()->create([
                'reference' => References::next(References::MAINTENANCE['sequence'], References::MAINTENANCE['prefix']),
                'resource_id' => $plan->resource_id,
                'plan_id' => $plan->id,
                'plan_cycle' => "{$plan->id}:{$cycle}",
                'kind' => 'preventive',
                'title' => $plan->title,
                'description' => $plan->description,
                'priority' => $plan->priority,
                'take_out_of_service' => $plan->take_out_of_service,
                'status' => 'approved',
                'decided_at' => now(),
                'decision_note' => $why,
                'due_on' => $dueOn?->toDateString(),
            ]);
            AuditTrail::record('maintenance.planned', $record, null, ['plan' => $plan->title, 'why' => $why]);
            Notifications::later(self::class, 'notifyApprovers', [$record->id, null, 'maintenance.planned']);

            return $record;
        });
    }

    public static function approve(Maintenance $record, User $by, ?string $note, ?int $revision = null): Maintenance
    {
        return self::decide($record, $by, 'approved', self::text($note), $revision);
    }

    public static function reject(Maintenance $record, User $by, ?string $note, ?int $revision = null): Maintenance
    {
        $note = self::text($note) ?? throw ValidationException::withMessages(['decision_note' => 'Say why it is rejected.']);

        return self::decide($record, $by, 'rejected', $note, $revision);
    }

    /** The work order: who does it (a member, an outside provider or both) and by when. */
    public static function assign(Maintenance $record, User $by, ?string $assigneeId, ?string $provider, mixed $dueOn, ?int $revision = null, ?string $warrantyClaim = null): Maintenance
    {
        abort_unless(self::approves(), 403, 'Only maintenance approvers issue work orders.');
        $provider = self::text($provider, 160);
        // ADR-0039 A2 (brief §20): the supplier's warranty claim, when the work is under warranty.
        $warrantyClaim = self::text($warrantyClaim, 80);
        $assigneeId = is_string($assigneeId) && $assigneeId !== '' ? $assigneeId : null;
        if ($assigneeId === null && $provider === null) {
            throw ValidationException::withMessages(['assignee_id' => 'Choose who does the work, or name the outside provider.']);
        }
        if ($assigneeId !== null && ! WorkspaceMember::query()->ofUser($assigneeId)->exists()) {
            throw ValidationException::withMessages(['assignee_id' => 'Choose someone who uses Logbook here.']);
        }
        $due = self::date($dueOn);

        return DB::transaction(function () use ($record, $by, $assigneeId, $provider, $due, $revision, $warrantyClaim) {
            $record = self::lock($record, $revision);
            if (! in_array($record->status, ['approved', 'assigned'], true)) {
                throw ValidationException::withMessages(['assignee_id' => 'Only approved work is assigned.']);
            }
            $before = ['assignee' => $record->assignee_id !== null ? Tasks::name($record->assignee_id) : null, 'provider' => $record->provider];
            $record->forceFill([
                'status' => 'assigned', 'assignee_id' => $assigneeId, 'provider' => $provider,
                'warranty_claim_reference' => $warrantyClaim ?? $record->warranty_claim_reference,
                'due_on' => $due?->toDateString() ?? $record->due_on?->toDateString(), 'revision' => $record->revision + 1,
            ])->save();
            AuditTrail::record('maintenance.assigned', $record, $by, [
                'from' => $before, 'to' => ['assignee' => $assigneeId !== null ? Tasks::name($assigneeId) : null, 'provider' => $provider],
                'due' => $record->due_on?->toDateString(), 'warranty_claim' => $record->warranty_claim_reference,
            ]);
            if ($assigneeId !== null) {
                Notifications::later(self::class, 'notifyPerson', [$record->id, $by->id, 'maintenance.assigned', $assigneeId]);
            }

            return $record;
        });
    }

    /**
     * Plans when the work takes the asset (ADR-0036 A6). Only a period
     * marked as blocking use stops bookings; bookings it falls on are
     * listed so they can be moved, never cancelled here.
     *
     * @return array{0: Maintenance, 1: list<array{id: string, source: string, label: string, from: string, to: string}>}
     */
    public static function schedule(Maintenance $record, User $by, mixed $from, mixed $to, bool $blocks, ?int $revision = null): array
    {
        abort_unless(self::approves(), 403, 'Only maintenance approvers plan downtime.');
        $start = AssetAvailability::moment($from);
        $end = AssetAvailability::moment($to);
        // Both empty: the plan is removed.
        $period = null;
        if (! (($from === null || $from === '') && ($to === null || $to === ''))) {
            if ($start === null) {
                throw ValidationException::withMessages(['planned_from' => 'Give the start date and time.']);
            }
            if ($end === null || $end->lte($start)) {
                throw ValidationException::withMessages(['planned_to' => 'Give an end after the start.']);
            }
            $period = [$start, $end];
        }

        return DB::transaction(function () use ($record, $by, $period, $blocks, $revision) {
            $record = self::lock($record, $revision);
            if (! $record->isOpen()) {
                throw ValidationException::withMessages(['planned_from' => 'Only open maintenance is planned.']);
            }
            // Serialise with bookings of the same asset.
            LogResource::query()->whereKey($record->resource_id)->lockForUpdate()->first();
            $before = $record->planned_from !== null ? AssetAvailability::local($record->planned_from).' to '.AssetAvailability::local($record->planned_to ?? $record->planned_from) : null;
            $record->forceFill([
                'planned_from' => $period[0] ?? null, 'planned_to' => $period[1] ?? null,
                'blocks_use' => $period !== null && $blocks, 'revision' => $record->revision + 1,
            ])->save();
            $affected = $period === null || ! $blocks ? [] : AssetAvailability::affected($record->resource_id, $period[0], $period[1]);
            AuditTrail::record('maintenance.scheduled', $record, $by, [
                'from' => $before, 'to' => $period === null ? null : AssetAvailability::local($period[0]).' to '.AssetAvailability::local($period[1]),
                'blocks' => $period !== null && $blocks, 'affects' => $affected === [] ? null : array_column($affected, 'label'),
            ]);
            // ADR-0036 phase 4: the bookings it falls on are flagged; moving or dropping it clears them.
            AssetAvailability::recheck($record->resource_id, $by->id);

            return [$record, $affected];
        });
    }

    public static function start(Maintenance $record, User $by, ?int $revision = null): Maintenance
    {
        return DB::transaction(function () use ($record, $by, $revision) {
            $record = self::lock($record, $revision);
            self::mustWork($record);
            if ($record->status === 'in_progress') {
                return $record;
            }
            if ($record->status !== 'assigned') {
                throw ValidationException::withMessages(['maintenance' => 'Assign the work order before it starts.']);
            }
            $resource = $record->resource()->firstOrFail();
            $record->forceFill([
                'status' => 'in_progress', 'started_at' => now(), 'availability_before' => $resource->operational_status,
                'revision' => $record->revision + 1,
            ])->save();
            AuditTrail::record('maintenance.started', $record, $by);
            // Brief §17: sent to an outside provider is a movement; in-house work is not.
            if ($record->provider !== null) {
                Movements::record($resource, 'repair_dispatch', [
                    'from' => Assignments::custodianRow($resource->id), 'to' => ['provider', null, $record->provider],
                    'reason' => $record->title, 'initiated_by' => $record->requested_by, 'approved_by' => $record->decided_by, 'executed_by' => $by->id,
                    'source_type' => 'maintenance', 'source_id' => $record->id, 'source_reference' => $record->reference,
                ]);
            }
            if ($record->take_out_of_service) {
                AssetCondition::settle($resource, $by);
            }

            return $record;
        });
    }

    /**
     * @param  array<string, mixed>  $data  work_done, parts_used, labour_hours, cost, cost_currency, reading, reading_measure
     */
    public static function complete(Maintenance $record, User $by, array $data, ?int $revision = null): Maintenance
    {
        $errors = [];
        $work = self::text($data['work_done'] ?? null);
        if ($work === null) {
            $errors['work_done'] = 'Say what was done.';
        }
        $cost = self::number($data['cost'] ?? null);
        $currency = is_string($data['cost_currency'] ?? null) && trim($data['cost_currency']) !== '' ? strtoupper(trim($data['cost_currency'])) : null;
        if ($cost !== null && ($cost < 0 || $currency === null || preg_match('/^[A-Z]{3}$/', $currency) !== 1)) {
            $errors['cost_currency'] = 'Give the cost with the currency it was paid in.';
        }
        $hours = self::number($data['labour_hours'] ?? null);
        if ($hours !== null && ($hours < 0 || $hours > 10000)) {
            $errors['labour_hours'] = 'Give the hours as a number.';
        }
        $reading = self::number($data['reading'] ?? null);
        $measure = is_string($data['reading_measure'] ?? null) && $data['reading_measure'] !== '' ? $data['reading_measure'] : null;
        if ($reading !== null && ($reading < 0 || ! in_array($measure, ['odometer', 'hour_meter'], true))) {
            $errors['reading'] = 'Give the odometer or hour-meter reading at the service.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($record, $by, $data, $work, $cost, $currency, $hours, $reading, $measure, $revision) {
            $record = self::lock($record, $revision);
            self::mustWork($record);
            if (! in_array($record->status, ['assigned', 'in_progress'], true)) {
                throw ValidationException::withMessages(['maintenance' => 'Only assigned or running work is completed.']);
            }
            $record->forceFill([
                'status' => 'completed', 'started_at' => $record->started_at ?? now(),
                'completed_at' => now(), 'completed_by' => $by->id, 'work_done' => $work,
                'parts_used' => self::text($data['parts_used'] ?? null), 'labour_hours' => $hours,
                'cost' => $cost, 'cost_currency' => $cost !== null ? $currency : null,
                'reading' => $reading, 'reading_measure' => $reading !== null ? $measure : null,
                'revision' => $record->revision + 1,
            ])->save();
            AuditTrail::record('maintenance.completed', $record, $by, ['cost' => $cost !== null ? number_format($cost, 2, '.', '').' '.$currency : null]);
            if ($record->provider !== null && $record->started_at !== null) {
                Movements::record($record->resource()->firstOrFail(), 'repair_return', [
                    'from' => ['provider', null, $record->provider], 'to' => Assignments::custodianRow($record->resource_id),
                    'reason' => $record->work_done, 'executed_by' => $by->id,
                    'source_type' => 'maintenance', 'source_id' => $record->id, 'source_reference' => $record->reference,
                ]);
            }
            Notifications::later(self::class, 'notifyApprovers', [$record->id, $by->id, 'maintenance.completed']);

            return $record;
        });
    }

    /** Someone other than whoever did the work checks it (ADR-0034 §4 SoD). */
    public static function verify(Maintenance $record, User $by, ?string $note, ?int $revision = null): Maintenance
    {
        abort_unless(self::approves(), 403, 'Only maintenance approvers verify work.');

        return DB::transaction(function () use ($record, $by, $note, $revision) {
            $record = self::lock($record, $revision);
            if ($record->status !== 'completed') {
                throw ValidationException::withMessages(['maintenance' => 'Only completed work is verified.']);
            }
            if ($record->completed_by === $by->id) {
                throw ValidationException::withMessages(['verification_note' => 'Someone other than whoever completed the work verifies it.']);
            }
            $record->forceFill(['status' => 'verified', 'verified_at' => now(), 'verified_by' => $by->id, 'verification_note' => self::text($note), 'revision' => $record->revision + 1])->save();
            AuditTrail::record('maintenance.verified', $record, $by);

            // The issues it covered are resolved by the verified work.
            $resolved = [];
            foreach ($record->issues()->whereIn('status', LogException::OPEN)->get() as $issue) {
                $open = $issue->tasks()->whereIn('status', ['pending', 'in_progress', 'returned', 'awaiting_verification'])->count();
                if ($open > 0) {
                    continue;
                }
                $issue->forceFill([
                    'status' => 'resolved', 'resolution_notes' => mb_substr("Fixed by {$record->reference}: {$record->work_done}", 0, 5000),
                    'resolved_at' => now(), 'resolved_by' => $by->id, 'revision' => $issue->revision + 1,
                ])->save();
                Reminders::cancel('exception', $issue->id);
                AuditTrail::record('exception.resolved', $issue, $by, ['by' => $record->reference]);
                $resolved[] = $issue->reference;
            }
            if ($record->plan_id !== null) {
                MaintenancePlan::query()->whereKey($record->plan_id)->update(array_filter([
                    'last_done_on' => ($record->completed_at ?? now())->toDateString(),
                    'last_done_reading' => $record->reading,
                ], fn ($v) => $v !== null));
            }
            AssetCondition::settle($record->resource()->firstOrFail(), $by);
            Notifications::later(self::class, 'notifyPerson', [$record->id, $by->id, 'maintenance.verified', (string) ($record->requested_by ?? '')]);
            if ($resolved !== []) {
                AuditTrail::record('maintenance.issues_resolved', $record, $by, ['issues' => $resolved]);
            }

            return $record;
        });
    }

    /** The work is not right: back to in progress, saying why. */
    public static function sendBack(Maintenance $record, User $by, ?string $note, ?int $revision = null): Maintenance
    {
        abort_unless(self::approves(), 403, 'Only maintenance approvers send work back.');
        $note = self::text($note) ?? throw ValidationException::withMessages(['verification_note' => 'Say what is still wrong.']);

        return DB::transaction(function () use ($record, $by, $note, $revision) {
            $record = self::lock($record, $revision);
            if ($record->status !== 'completed') {
                throw ValidationException::withMessages(['maintenance' => 'Only completed work is sent back.']);
            }
            $record->forceFill(['status' => 'in_progress', 'completed_at' => null, 'completed_by' => null, 'revision' => $record->revision + 1])->save();
            AuditTrail::record('maintenance.sent_back', $record, $by, ['note' => $note]);
            if ($record->take_out_of_service) {
                AssetCondition::settle($record->resource()->firstOrFail(), $by);
            }
            if ($record->assignee_id !== null) {
                Notifications::later(self::class, 'notifyPerson', [$record->id, $by->id, 'maintenance.sent_back', $record->assignee_id]);
            }

            return $record;
        });
    }

    public static function cancel(Maintenance $record, User $by, ?string $reason, ?int $revision = null): Maintenance
    {
        $reason = self::text($reason) ?? throw ValidationException::withMessages(['cancelled_reason' => 'Say why it is cancelled.']);

        return DB::transaction(function () use ($record, $by, $reason, $revision) {
            $record = self::lock($record, $revision);
            $mine = $record->requested_by === $by->id && $record->status === 'requested';
            abort_unless($mine || self::approves(), 403, 'Only the requester (before a decision) or an approver cancels this.');
            if (! $record->isOpen()) {
                throw ValidationException::withMessages(['maintenance' => 'This record is '.mb_strtolower(Maintenance::STATUSES[$record->status]).'.']);
            }
            $running = $record->status === 'in_progress';
            $record->forceFill(['status' => 'cancelled', 'cancelled_reason' => $reason, 'revision' => $record->revision + 1])->save();
            AuditTrail::record('maintenance.cancelled', $record, $by, ['reason' => $reason]);
            // A cancelled preventive record skips its cycle: the plan counts again from today.
            $plan = $record->plan_id !== null ? MaintenancePlan::query()->find($record->plan_id) : null;
            if ($plan !== null) {
                $reading = $plan->usage_measure !== null ? Fuel::currentReading($plan->resource_id, $plan->usage_measure) : null;
                $plan->forceFill(array_filter(['last_done_on' => CarbonImmutable::today()->toDateString(), 'last_done_reading' => $reading], fn ($v) => $v !== null))->save();
            }
            if ($running && $record->take_out_of_service) {
                AssetCondition::settle($record->resource()->firstOrFail(), $by);
            }

            return $record;
        });
    }

    // ---- Notifications ----

    public static function notifyApprovers(string $recordId, ?string $actorId, string $event): void
    {
        $record = Maintenance::query()->with('resource:id,code,name')->find($recordId);
        if ($record === null) {
            return;
        }
        $title = match ($event) {
            'maintenance.requested' => "{$record->reference} requested: {$record->resource->label()}",
            'maintenance.planned' => "{$record->reference} due: {$record->resource->label()}",
            default => "{$record->reference} done, to verify: {$record->resource->label()}",
        };
        foreach (Notifications::holders(self::APPROVE) as $userId) {
            if ($event === 'maintenance.completed' && $userId === $record->completed_by) {
                continue;
            }
            Notifications::tell($userId, self::notice($record, $event, $title), null, $actorId);
        }
    }

    public static function notifyPerson(string $recordId, ?string $actorId, string $event, string $userId): void
    {
        $record = Maintenance::query()->with('resource:id,code,name')->find($recordId);
        if ($record === null || $userId === '') {
            return;
        }
        $title = match ($event) {
            'maintenance.assigned' => "{$record->reference} assigned to you: {$record->resource->label()}",
            'maintenance.sent_back' => "{$record->reference} sent back: {$record->resource->label()}",
            'maintenance.verified' => "{$record->reference} verified: {$record->resource->label()}",
            'maintenance.approved' => "{$record->reference} approved",
            'maintenance.rejected' => "{$record->reference} rejected",
            default => $record->reference,
        };
        Notifications::tell($userId, self::notice($record, $event, $title), null, $actorId);
    }

    /** @return array{category: string, event: string, title: string, body: string, subject_type: string, subject_id: string, link: string, dedupe: string, email: bool} */
    private static function notice(Maintenance $record, string $event, string $title): array
    {
        return [
            'category' => 'maintenance', 'event' => $event, 'title' => $title, 'body' => $record->title,
            'subject_type' => 'maintenance', 'subject_id' => $record->id, 'link' => "maintenance/{$record->id}",
            'dedupe' => "maintenance:{$record->id}:{$event}:{$record->revision}",
            'email' => in_array($event, ['maintenance.assigned', 'maintenance.sent_back'], true) || in_array($record->priority, ['high', 'urgent'], true),
        ];
    }

    // ---- Helpers ----

    private static function decide(Maintenance $record, User $by, string $to, ?string $note, ?int $revision): Maintenance
    {
        abort_unless(self::approves(), 403, 'Only maintenance approvers decide requests.');

        return DB::transaction(function () use ($record, $by, $to, $note, $revision) {
            $record = self::lock($record, $revision);
            if ($record->status !== 'requested') {
                throw ValidationException::withMessages(['maintenance' => 'This request was already decided.']);
            }
            if ($record->requested_by === $by->id) {
                throw ValidationException::withMessages(['decision_note' => 'Someone other than whoever requested it decides.']);
            }
            // ADR-0039 D1: configured approval steps; only the last approval approves.
            $resource = $record->resource()->firstOrFail();
            if (! ApprovalFlow::decide('maintenance', $record, $by, $to === 'approved', $note, ['category_id' => $resource->category_id, 'department_id' => $resource->department_id])['final']) {
                $record->forceFill(['revision' => $record->revision + 1])->save();

                return $record;
            }
            $record->forceFill(['status' => $to, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note, 'revision' => $record->revision + 1])->save();
            AuditTrail::record("maintenance.{$to}", $record, $by, ['note' => $note]);
            if ($record->requested_by !== null) {
                Notifications::later(self::class, 'notifyPerson', [$record->id, $by->id, "maintenance.{$to}", $record->requested_by]);
            }

            return $record;
        });
    }

    private static function lock(Maintenance $record, ?int $revision): Maintenance
    {
        $record = Maintenance::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();
        if ($revision !== null && $record->revision !== $revision) {
            throw new StaleRecord($record->revision, 'This maintenance record was changed since you opened it.');
        }

        return $record;
    }

    private static function mustWork(Maintenance $record): void
    {
        abort_unless(self::works($record), 403, 'Only the person it is assigned to, or an approver, works on this.');
    }

    private static function date(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && $value !== '' ? CarbonImmutable::parse($value)->startOfDay() : null;
    }

    private static function number(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_numeric($value)) {
            throw ValidationException::withMessages(['cost' => 'Numbers only.']);
        }

        return round((float) $value, 2);
    }

    private static function text(mixed $value, int $max = 5000): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
