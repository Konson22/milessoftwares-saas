<?php

namespace App\Procurement;

use App\Models\Workspace;
use App\Procurement\Models\Approval;
use App\Procurement\Models\Award;
use App\Procurement\Models\Committee;
use App\Procurement\Models\SourcingEvent;
use App\Procurement\Models\SupplierDocument;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * What Procurement tells people (ADR-0041 Phase 2). Each method runs on the
 * queue (Notifications::later) inside the organization, reads the records
 * as they are then, and sends nothing when the moment has passed (a step
 * already decided, bids already opened).
 */
final class Notices
{
    /** The step now waiting on a document: to the person it names, or to everyone holding its permission. */
    public static function approvalWaiting(string $type, string $documentId, ?string $actorId): void
    {
        $document = Approvals::find($type, $documentId);
        $step = $document !== null ? Approvals::current($type, $document) : null;
        if ($document === null || $step === null) {
            return;
        }
        $summary = Approvals::summary($document);
        $permission = Approvals::PERMISSION[$type];
        $notice = [
            'category' => 'approvals', 'event' => 'approval.waiting',
            'title' => Approvals::LABELS[$type].' '.$summary['number'].' waits for your approval',
            'body' => trim($summary['title'].($summary['amount'] !== null ? ' · '.$summary['amount'] : '')).' · step '.$step->step.': '.$step->getAttribute('approver_label'),
            'link' => self::link($type, $document),
            'dedupe' => "approval:{$step->id}",
            'email' => true,
        ];
        $recipients = $step->getAttribute('approver_type') === 'member'
            ? [(string) $step->getAttribute('approver_value')]
            : Notifications::holders((string) $step->getAttribute('approver_value'));
        $selfApproval = Workspace::settings()->allow_self_approval;
        foreach ($recipients as $userId) {
            // Separation of duties: the submitter is not asked to decide.
            if ($userId === $step->getAttribute('submitted_by') && ! $selfApproval) {
                continue;
            }
            Notifications::tell($userId, $notice, $step->getAttribute('approver_type') === 'member' ? $permission : (string) $step->getAttribute('approver_value'), $actorId);
        }
    }

    /** The outcome, to whoever submitted: approved, rejected or returned. */
    public static function approvalDecided(string $type, string $documentId, string $outcome, ?string $actorId): void
    {
        $document = Approvals::find($type, $documentId);
        if ($document === null) {
            return;
        }
        $step = Approval::query()->where('document_type', $type)->where('document_id', $documentId)->orderByDesc('round')->orderByDesc('step')
            ->whereNotNull('decided_at')->first();
        if ($step === null) {
            return;
        }
        $summary = Approvals::summary($document);
        $label = Approvals::LABELS[$type].' '.$summary['number'];
        Notifications::tell((string) $step->getAttribute('submitted_by'), [
            'category' => 'approvals', 'event' => "approval.{$outcome}",
            'title' => match ($outcome) {
                'complete' => "{$label} was approved",
                'rejected' => "{$label} was rejected",
                default => "{$label} was returned to you for changes",
            },
            'body' => $outcome === 'complete' ? $summary['title'] : mb_substr((string) $step->getAttribute('note'), 0, 300),
            'link' => self::link($type, $document),
            'dedupe' => "approval-outcome:{$step->id}",
            'email' => true,
        ], null, $actorId);
    }

    /** A sealed event closed: to those who may open its bids (never its creator unless self-approval is allowed). */
    public static function bidsReady(string $eventId, ?string $actorId): void
    {
        $event = SourcingEvent::query()->find($eventId);
        if ($event === null || ! $event->sealed || $event->bids_opened_at !== null || ! in_array($event->status, ['closed', 'evaluation'], true)) {
            return;
        }
        $selfApproval = $event->policy()['allow_self_approval'];
        foreach (Notifications::holders('procurement.bids.open') as $userId) {
            if ($userId === $event->created_by && ! $selfApproval) {
                continue;
            }
            Notifications::tell($userId, [
                'category' => 'sourcing', 'event' => 'sourcing.bids_ready',
                'title' => "Sealed bids of {$event->number} are ready to open",
                'body' => $event->title,
                'link' => "sourcing/{$event->id}",
                'dedupe' => "bids-ready:{$event->id}",
                'email' => true,
            ], 'procurement.bids.open', $actorId);
        }
    }

    /** Evaluation opened: to the committee's scoring members, or without one to the evaluators. */
    public static function evaluationOpen(string $eventId, ?string $actorId): void
    {
        $event = SourcingEvent::query()->find($eventId);
        if ($event === null || $event->status !== 'evaluation') {
            return;
        }
        $members = collect($event->committeeMembers());
        $recipients = $members->isNotEmpty()
            ? $members->whereIn('role', Committee::SCORING)->pluck('user_id')->map(fn ($id) => (string) $id)->all()
            : Notifications::holders('procurement.evaluate');
        $declare = $event->policy()['conflict_declaration'];
        foreach ($recipients as $userId) {
            Notifications::tell($userId, [
                'category' => 'sourcing', 'event' => 'sourcing.evaluation_open',
                'title' => "{$event->number} is open for evaluation",
                'body' => $event->title.($declare ? ' · declare any conflict of interest before scoring' : ''),
                'link' => "sourcing/{$event->id}",
                'dedupe' => "evaluation-open:{$event->id}",
                'email' => true,
            ], 'procurement.evaluate', $actorId);
        }
    }

    /**
     * Daily: supplier documents expiring within the window, or expired, to
     * the supplier managers. Once per document and state (and expiry date,
     * so a corrected date is told again).
     *
     * @return int notices made
     */
    public static function documentReminders(): int
    {
        $today = CarbonImmutable::today();
        $documents = SupplierDocuments::expiring($today)->filter(fn (SupplierDocument $d) => in_array($d->status, ['verified', 'pending'], true));
        if ($documents->isEmpty()) {
            return 0;
        }
        $managers = Notifications::holders('procurement.suppliers.manage');
        $made = 0;
        foreach ($documents as $document) {
            $state = SupplierDocuments::state($document, $today) === 'expired' ? 'expired' : 'expiring';
            $date = $document->expires_on?->toDateString();
            foreach ($managers as $userId) {
                $made += Notifications::notifyQuietly($userId, [
                    'category' => 'suppliers', 'event' => "supplier_document.{$state}",
                    'title' => $state === 'expired'
                        ? "{$document->supplier->name}: {$document->type->name} expired on {$date}"
                        : "{$document->supplier->name}: {$document->type->name} expires on {$date}",
                    'body' => 'Ask the supplier for the renewed document and upload it on their page.',
                    'link' => "suppliers/{$document->supplier_id}",
                    'dedupe' => "document-{$state}:{$document->id}:{$date}",
                    'email' => true,
                ], 'procurement.suppliers.manage') ? 1 : 0;
            }
        }

        return $made;
    }

    /** ADR-0044: a supplier (new in the portal, or renewing) waits for qualification. */
    /** ADR-0044 Phase 5: a pool application waits for a decision. */
    public static function poolApplication(string $poolId, string $supplierId): void
    {
        $member = Models\SupplierPoolMember::query()->with(['pool', 'supplier'])->where('pool_id', $poolId)->where('supplier_id', $supplierId)->first();
        if ($member === null || $member->status !== 'applied') {
            return;
        }
        foreach (Notifications::holders('procurement.suppliers.manage') as $userId) {
            Notifications::tell($userId, [
                'category' => 'suppliers', 'event' => 'supplier.pool_application',
                'title' => "{$member->supplier->name} applies to {$member->pool->name}",
                'body' => 'Check the admission criteria and its documents, then admit or reject.',
                'link' => "pools/{$poolId}",
                'dedupe' => "pool:{$poolId}:{$supplierId}:".now()->toDateString(),
                'email' => true,
            ], 'procurement.suppliers.manage');
        }
    }

    public static function qualificationRequested(string $supplierId): void
    {
        $supplier = Models\Supplier::query()->find($supplierId);
        if ($supplier === null || $supplier->qualification !== 'pending') {
            return;
        }
        foreach (Notifications::holders('procurement.suppliers.manage') as $userId) {
            Notifications::tell($userId, [
                'category' => 'suppliers', 'event' => 'supplier.qualification_requested',
                'title' => "{$supplier->name} asks to be qualified",
                'body' => $supplier->registered_via === 'portal' ? 'Registered in the supplier portal. Check its documents and declarations.' : 'Check its documents, then decide.',
                'link' => "suppliers/{$supplier->id}",
                'dedupe' => "qualification:{$supplier->id}:".now()->toDateString(),
                'email' => true,
            ], 'procurement.suppliers.manage');
        }
    }

    private static function link(string $type, Model $document): string
    {
        return match (true) {
            $document instanceof Award => "sourcing/{$document->sourcing_event_id}",
            default => match ($type) {
                'plan' => 'plans/'.$document->getKey(),
                'requisition' => 'requisitions/'.$document->getKey(),
                'sourcing' => 'sourcing/'.$document->getKey(),
                'order' => 'orders/'.$document->getKey(),
                default => '',
            },
        };
    }
}
