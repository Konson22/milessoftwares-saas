<?php

namespace App\Logbook;

use App\Logbook\Models\AssetDisposal;
use App\Logbook\Models\AssetHandover;
use App\Logbook\Models\AssetRequest;
use App\Logbook\Models\AssetTransfer;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\PolicyException;
use App\Logbook\Models\VerificationItem;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The one approvals inbox (ADR-0039 D2, brief §11, §23): everything waiting
 * for a decision, from every workflow, with its age, its due date (from
 * the approval rule, 3 days by default) and who may decide it now. The
 * decision itself is taken on the record's own page, by its own workflow.
 */
final class Approvals
{
    public const DEFAULT_DUE_DAYS = 3;

    /**
     * Pending decisions the member can see; "mine" marks those they may decide now.
     *
     * @return list<array<string, mixed>>
     */
    public static function pending(?Member $member = null): array
    {
        $member ??= Member::current();
        $rows = [];
        $reach = Assets::visible($member)->select('id');

        if (AssetRequests::approves($member)) {
            foreach (AssetRequests::visible($member)->whereIn('status', AssetRequest::PENDING)->with('lines')->get() as $r) {
                $line = $r->lines->first();
                $context = ['department_id' => $r->department_id, 'category_id' => $line?->category_id];
                $rows[] = self::row('asset_request', $r->id, $r->reference, $r->purpose, $r->requested_by, $r->submitted_at ?? $r->created_at,
                    route('requests.show', $r->id), $context, $member, $r->requested_by !== $member->id);
            }
        }
        if (Transfers::approves($member)) {
            foreach (AssetTransfer::query()->where('status', 'requested')->whereIn('resource_id', $reach)->with('resource:id,code,name,category_id,department_id')->get() as $t) {
                $rows[] = self::row('transfer', $t->id, $t->reference, $t->resource->label().' → '.Transfers::destination($t), $t->requested_by, $t->created_at,
                    route('transfers.index', ['tab' => 'to_approve']), self::assetContext($t->resource), $member, $t->requested_by !== $member->id);
            }
        }
        if (PolicyExceptions::approves($member)) {
            foreach (PolicyException::query()->where('status', 'pending')->with('category:id,name')->get() as $e) {
                $context = ['category_id' => $e->category_id, 'department_id' => AllocationPolicy::profile($e->holder_type, $e->holder_id)?->department_id];
                $rows[] = self::row('policy_exception', $e->id, $e->reference, AllocationPolicy::holderName($e->holder_type, $e->holder_id).' · '.($e->category->name ?? ''),
                    $e->requested_by, $e->created_at, route('policy-exceptions.index', ['tab' => 'pending']), $context, $member,
                    $e->requested_by !== $member->id && ($e->approver_id === null || $e->approver_id === $member->id));
            }
        }
        if (MaintenanceWork::approves($member)) {
            foreach (Maintenance::query()->where('status', 'requested')->whereIn('resource_id', $reach)->with('resource:id,code,name,category_id,department_id')->get() as $m) {
                $rows[] = self::row('maintenance', $m->id, $m->reference, $m->title.' · '.$m->resource->label(), $m->requested_by, $m->created_at,
                    route('maintenance.show', $m->id), self::assetContext($m->resource), $member, $m->requested_by !== $member->id);
            }
        }
        if (Disposals::approves($member)) {
            foreach (AssetDisposal::query()->where('status', 'requested')->whereIn('resource_id', $reach)->with('resource:id,code,name,category_id,department_id')->get() as $d) {
                $rows[] = self::row('disposal', $d->id, $d->reference, $d->resource->label().' · '.(AssetDisposal::METHODS[$d->method] ?? $d->method), $d->requested_by, $d->created_at,
                    route('resources.show', $d->resource_id), self::assetContext($d->resource), $member, $d->requested_by !== $member->id);
            }
        }
        if (Verifications::resolves($member)) {
            foreach (VerificationItem::query()->where('resolution', 'pending')->whereIn('resource_id', $reach)->with('resource:id,code,name')->get() as $i) {
                $rows[] = self::row('verification', $i->id, 'Finding', $i->resource->label(), $i->checked_by, $i->checked_at ?? $i->updated_at,
                    route('verifications.show', $i->verification_id), [], $member, $i->checked_by !== $member->id, false);
            }
        }
        if (Handovers::officer($member)) {
            foreach (AssetHandover::query()->where('status', 'awaiting_receipt')->whereIn('log_resource_id', $reach)->with('resource:id,code,name')->get() as $h) {
                $rows[] = self::row('handover', $h->id, $h->reference, 'Return of '.$h->resource->label(), $h->created_by, $h->created_at,
                    route('handovers.index'), [], $member, ! ($h->holder_type === 'user' && $h->holder_id === $member->id), false);
            }
        }
        usort($rows, fn ($a, $b) => [$b['mine'], $b['overdue'], $a['since']] <=> [$a['mine'], $a['overdue'], $b['since']]);

        return $rows;
    }

    /**
     * Daily: requests past their due date are escalated once, to the rule's
     * escalation recipient, or else to everyone who may approve them.
     */
    public static function escalate(CarbonInterface $now): int
    {
        $sent = 0;
        $check = function (string $type, string $id, string $label, ?CarbonInterface $since, array $context, string $permission) use ($now, &$sent) {
            $rule = ApprovalFlow::rule($type, $context);
            $due = self::dueAt($since, $rule?->due_days);
            if ($due === null || $due->greaterThan($now)) {
                return;
            }
            $recipients = $rule?->escalate_to !== null ? [$rule->escalate_to] : Notifications::holders($permission);
            foreach (array_unique($recipients) as $userId) {
                $notice = Notifications::notify((string) $userId, [
                    'category' => 'asset', 'event' => 'approval.overdue', 'title' => 'Overdue for approval: '.ApprovalFlow::TYPES[$type].' '.$label,
                    'subject_type' => $type, 'subject_id' => $id, 'link' => 'approvals', 'dedupe' => "approval_overdue:{$type}:{$id}", 'email' => true,
                ]);
                $sent += $notice !== null ? 1 : 0;
            }
        };
        foreach (AssetRequest::query()->whereIn('status', AssetRequest::PENDING)->with('lines')->get() as $r) {
            $check('asset_request', $r->id, $r->reference, $r->submitted_at ?? $r->created_at, ['department_id' => $r->department_id, 'category_id' => $r->lines->first()?->category_id], AssetRequests::APPROVE);
        }
        foreach (AssetTransfer::query()->where('status', 'requested')->with('resource')->get() as $t) {
            $check('transfer', $t->id, $t->reference, $t->created_at, self::assetContext($t->resource), Transfers::APPROVE);
        }
        foreach (PolicyException::query()->where('status', 'pending')->get() as $e) {
            $check('policy_exception', $e->id, $e->reference, $e->created_at, ['category_id' => $e->category_id], PolicyExceptions::APPROVE);
        }
        foreach (Maintenance::query()->where('status', 'requested')->with('resource')->get() as $m) {
            $check('maintenance', $m->id, $m->reference, $m->created_at, self::assetContext($m->resource), 'logbook.maintenance.approve');
        }
        foreach (AssetDisposal::query()->where('status', 'requested')->with('resource')->get() as $d) {
            $check('disposal', $d->id, $d->reference, $d->created_at, self::assetContext($d->resource), 'logbook.assets.dispose.approve');
        }

        return $sent;
    }

    /** @return array{category_id: string|null, department_id: string|null} */
    private static function assetContext(?LogResource $resource): array
    {
        return ['category_id' => $resource?->category_id, 'department_id' => $resource?->department_id];
    }

    private static function dueAt(?CarbonInterface $since, ?int $days): ?CarbonImmutable
    {
        return $since !== null ? CarbonImmutable::parse($since)->addDays($days ?? self::DEFAULT_DUE_DAYS) : null;
    }

    /**
     * @param  array{category_id?: string|null, department_id?: string|null}  $context
     * @return array<string, mixed>
     */
    private static function row(string $type, string $id, string $reference, string $title, ?string $by, ?CarbonInterface $since, string $url, array $context, Member $member, bool $notOwn, bool $flow = true): array
    {
        $progress = $flow ? ApprovalFlow::progress($type, $id, $context) : null;
        $due = self::dueAt($since, $progress['rule']->due_days ?? null);
        $mine = $notOwn && (! $flow || ApprovalFlow::mayDecide($type, $id, $context, $member->id));

        return [
            'type' => $type, 'typeLabel' => ApprovalFlow::TYPES[$type] ?? ($type === 'verification' ? 'Verification finding' : 'Return to receive'),
            'id' => $id, 'reference' => $reference, 'title' => mb_substr($title, 0, 200),
            'requestedBy' => $by !== null ? Tasks::name($by) : null, 'since' => $since?->toIso8601String(),
            'due' => $due?->toDateString(), 'overdue' => $due !== null && $due->isPast(),
            'step' => $progress !== null && $progress['steps'] > 1 ? "Step {$progress['step']} of {$progress['steps']}" : null,
            'waitingFor' => $progress['waitingFor'] ?? null, 'approvedBy' => $progress['approvedBy'] ?? [],
            'mine' => $mine, 'url' => $url,
        ];
    }
}
