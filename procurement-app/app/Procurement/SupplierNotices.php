<?php

namespace App\Procurement;

use App\Mail\ProcurementNotice;
use App\Procurement\Models\PurchaseOrder;
use App\Procurement\Models\SourcingEvent;
use App\Procurement\Models\Supplier;
use App\Procurement\Models\SupplierContact;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Miles\PlatformClient\Tenancy\CurrentTenant;
use Throwable;

/**
 * Emails to suppliers' portal contacts (ADR-0044). Run on the queue
 * (Notifications::later) inside the organization. Like every Procurement
 * notice they carry a title, a short text and a portal link: never prices,
 * other suppliers' names or bid contents. The portal checks access again.
 */
final class SupplierNotices
{
    public static function invitation(string $contactId, string $token): void
    {
        $contact = SupplierContact::query()->with('supplier')->find($contactId);
        if ($contact === null || $contact->status !== 'invited') {
            return;
        }
        self::send($contact->email, "You are invited to act for {$contact->supplier->name}",
            'Sign in (or create your account) with this email address to accept. The link works for '.SupplierPortal::INVITATION_DAYS.' days.',
            "supplier/join/{$token}");
    }

    public static function qualificationDecided(string $supplierId): void
    {
        $supplier = Supplier::query()->find($supplierId);
        if ($supplier === null || ! in_array($supplier->qualification, ['qualified', 'rejected'], true)) {
            return;
        }
        self::toSupplier($supplier, $supplier->qualification === 'qualified'
            ? "{$supplier->name} is qualified until {$supplier->qualified_until?->toDateString()}"
            : "{$supplier->name} was not qualified",
            $supplier->qualification === 'rejected' ? (string) $supplier->getAttribute('qualification_note') : 'You can now be invited to compete.', 'supplier/company');
    }

    public static function qualificationEnding(string $supplierId, int $days): void
    {
        $supplier = Supplier::query()->find($supplierId);
        if ($supplier !== null) {
            self::toSupplier($supplier, "{$supplier->name}: qualification ends in {$days} days", 'Update your documents and ask for renewal in the portal.', 'supplier/company');
        }
    }

    /** An event went out: to each invited supplier (or, when one is invited later, to that one). */
    public static function eventIssued(string $eventId, ?string $supplierId = null): void
    {
        $event = SourcingEvent::query()->with('invited')->find($eventId);
        if ($event === null || $event->status !== 'issued') {
            return;
        }
        foreach ($event->invited->when($supplierId !== null, fn ($s) => $s->where('id', $supplierId)) as $supplier) {
            self::toSupplier($supplier, "Invitation: {$event->number} · {$event->title}", 'Offers are due '.$event->quotes_due_at->toDayDateTimeString().' (server time).', "supplier/events/{$event->id}");
        }
    }

    /** Something every invited supplier must know: an answer shared with all, an addendum, a new deadline. */
    public static function eventChanged(string $eventId, string $what): void
    {
        $event = SourcingEvent::query()->with('invited')->find($eventId);
        if ($event === null || in_array($event->status, ['draft', 'cancelled'], true)) {
            return;
        }
        foreach ($event->invited as $supplier) {
            self::toSupplier($supplier, "{$event->number}: {$what}", $event->title, "supplier/events/{$event->id}");
        }
    }

    /** A question answered privately: to the supplier who asked. */
    public static function answered(string $eventId, string $supplierId): void
    {
        $event = SourcingEvent::query()->find($eventId);
        $supplier = Supplier::query()->find($supplierId);
        if ($event !== null && $supplier !== null) {
            self::toSupplier($supplier, "{$event->number}: your question was answered", $event->title, "supplier/events/{$event->id}");
        }
    }

    /** Revised offers asked of some suppliers. */
    public static function revisedOffers(string $eventId, string $supplierId): void
    {
        $event = SourcingEvent::query()->find($eventId);
        $supplier = Supplier::query()->find($supplierId);
        if ($event !== null && $supplier !== null && $event->status === 'issued') {
            self::toSupplier($supplier, "{$event->number}: revised offers are invited", 'Submit your revised offer by '.$event->quotes_due_at->toDayDateTimeString().'.', "supplier/events/{$event->id}");
        }
    }

    /** The award approved: the winner and every other bidder are told the outcome (not prices). */
    public static function awardOutcome(string $eventId): void
    {
        $event = SourcingEvent::query()->with(['quotations.supplier', 'awards'])->find($eventId);
        $award = $event?->awards->firstWhere('status', 'approved');
        if ($event === null || $award === null) {
            return;
        }
        foreach ($event->quotations->where('status', 'received') as $quotation) {
            $won = $quotation->supplier_id === $award->supplier_id;
            self::toSupplier($quotation->supplier, $won ? "{$event->number}: your offer was selected" : "{$event->number}: outcome",
                $won ? 'A purchase order will follow.' : 'Your offer was not selected this time. Thank you for taking part.', "supplier/events/{$event->id}");
        }
    }

    public static function orderIssued(string $orderId): void
    {
        $order = PurchaseOrder::query()->with('supplier')->find($orderId);
        if ($order !== null && $order->status === 'issued') {
            self::toSupplier($order->supplier, "Purchase order {$order->number}", 'Please acknowledge it in the portal.', "supplier/orders/{$order->id}");
        }
    }

    /** A supplier pool decision (ADR-0044 Phase 5). */
    public static function poolDecided(string $supplierId, string $pool, string $status): void
    {
        $supplier = Supplier::query()->find($supplierId);
        if ($supplier !== null) {
            self::toSupplier($supplier, "{$pool}: ".match ($status) {
                'admitted' => 'you are admitted',
                'rejected' => 'application not admitted',
                default => "membership {$status}",
            }, null, 'supplier/pools');
        }
    }

    /** A reverse auction scheduled (ADR-0044 Phase 7). */
    public static function auctionScheduled(string $eventId): void
    {
        $event = SourcingEvent::query()->with('quotations.supplier')->find($eventId);
        if ($event === null || $event->getAttribute('auction_starts_at') === null) {
            return;
        }
        $participants = Auctions::participants($event);
        foreach ($event->quotations->where('status', 'received')->whereIn('supplier_id', $participants) as $quotation) {
            self::toSupplier($quotation->supplier, "{$event->number}: online auction", 'Starts '.$event->getAttribute('auction_starts_at')->toDayDateTimeString().' (server time).', "supplier/events/{$event->id}/auction");
        }
    }

    private static function toSupplier(Supplier $supplier, string $heading, ?string $text, string $link): void
    {
        $emails = SupplierContact::query()->where('supplier_id', $supplier->id)->where('status', 'active')->pluck('email');
        foreach ($emails as $email) {
            self::send((string) $email, $heading, $text, $link);
        }
    }

    private static function send(string $email, string $heading, ?string $text, string $link): void
    {
        try {
            Mail::to($email)->send(new ProcurementNotice(mb_substr($heading, 0, 160), $text, Notifications::url($link), app(CurrentTenant::class)->require()->displayName));
        } catch (Throwable $e) {
            // A mail failure never undoes a procurement step.
            Log::warning('Supplier notice not sent', ['heading' => $heading, 'error' => $e->getMessage()]);
        }
    }
}
