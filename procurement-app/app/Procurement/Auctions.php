<?php

namespace App\Procurement;

use App\Models\User;
use App\Procurement\Models\AuctionBid;
use App\Procurement\Models\Quotation;
use App\Procurement\Models\SourcingEvent;
use App\Procurement\Models\Supplier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reverse auctions (ADR-0044 Phase 7): after evaluation, a timed round of
 * price-only bids among the suppliers whose offers are compliant. Each bid
 * beats the supplier's own last price by the minimum decrement; a bid in
 * the last minutes extends the end. When it ends, each supplier's final bid
 * becomes a discount on its offer (the replaced offer is kept as a
 * revision), and evaluation goes on as before. Never for sealed prices not
 * yet opened, nor for sensitive categories.
 */
final class Auctions
{
    /** @param  array<string, mixed>  $data  starts_at, ends_at, decrement_bp, extension_minutes, shows */
    public static function schedule(SourcingEvent $event, array $data, User $by): void
    {
        $starts = CarbonImmutable::parse((string) $data['starts_at']);
        $ends = CarbonImmutable::parse((string) $data['ends_at']);
        if ($starts->isPast() || $ends->lte($starts)) {
            throw ValidationException::withMessages(['starts_at' => 'The auction starts in the future and ends after it starts.']);
        }
        $decrement = (int) ($data['decrement_bp'] ?? 50);
        $extension = (int) ($data['extension_minutes'] ?? 2);
        if ($decrement < 1 || $decrement > 5000 || $extension < 0 || $extension > 60) {
            throw ValidationException::withMessages(['decrement_bp' => 'Decrement between 0.01% and 50%, extension up to 60 minutes.']);
        }
        $shows = in_array($data['shows'] ?? 'rank', ['rank', 'best'], true) ? ($data['shows'] ?? 'rank') : 'rank';

        DB::transaction(function () use ($event, $by, $starts, $ends, $decrement, $extension, $shows) {
            $event = SourcingEvent::query()->lockForUpdate()->findOrFail($event->id);
            if ($event->status !== 'evaluation') {
                throw ValidationException::withMessages(['auction' => 'An auction follows evaluation.']);
            }
            if (! $event->pricesOpen()) {
                throw ValidationException::withMessages(['auction' => 'Open the sealed bids first.']);
            }
            if (Categories::sensitive($event->category_id)) {
                throw ValidationException::withMessages(['auction' => 'This category is marked sensitive: it is not auctioned on price.']);
            }
            if (in_array($event->getAttribute('auction_status'), ['scheduled', 'running'], true)) {
                throw ValidationException::withMessages(['auction' => 'An auction is already scheduled.']);
            }
            if ($event->awards()->whereIn('status', ['pending_approval', 'approved'])->exists()) {
                throw ValidationException::withMessages(['auction' => 'An award is already recommended.']);
            }
            if (count(self::participants($event)) < 2) {
                throw ValidationException::withMessages(['auction' => 'An auction needs at least two compliant offers.']);
            }
            $event->forceFill([
                'auction_status' => 'scheduled', 'auction_starts_at' => $starts, 'auction_ends_at' => $ends,
                'auction_decrement_bp' => $decrement, 'auction_extension_minutes' => $extension, 'auction_shows' => $shows,
            ])->save();
            AuditTrail::record('auction.scheduled', $event, $by, ['starts' => $starts->toIso8601String(), 'ends' => $ends->toIso8601String(), 'decrement_bp' => $decrement]);
            Notifications::later(SupplierNotices::class, 'auctionScheduled', [$event->id]);
        });
    }

    public static function cancel(SourcingEvent $event, string $reason, User $by): void
    {
        DB::transaction(function () use ($event, $reason, $by) {
            $event = SourcingEvent::query()->lockForUpdate()->findOrFail($event->id);
            if (! in_array(self::status($event), ['scheduled', 'running'], true) || trim($reason) === '') {
                throw ValidationException::withMessages(['reason' => 'Give the reason; only a scheduled or running auction is cancelled.']);
            }
            // Bids stay on record; none is applied to the offers.
            $event->forceFill(['auction_status' => 'cancelled'])->save();
            AuditTrail::record('auction.cancelled', $event, $by, ['reason' => $reason]);
        });
    }

    /** scheduled, running, ended (time up, not yet applied), closed, cancelled, or null. */
    public static function status(SourcingEvent $event, ?CarbonImmutable $now = null): ?string
    {
        $now ??= CarbonImmutable::now();
        $status = $event->getAttribute('auction_status');
        if (! in_array($status, ['scheduled', 'running'], true)) {
            return $status;
        }
        $starts = CarbonImmutable::parse($event->getAttribute('auction_starts_at'));
        $ends = CarbonImmutable::parse($event->getAttribute('auction_ends_at'));

        return $now->lt($starts) ? 'scheduled' : ($now->lt($ends) ? 'running' : 'ended');
    }

    /**
     * Supplier ids whose offers are compliant (and so may bid).
     *
     * @return list<string>
     */
    public static function participants(SourcingEvent $event): array
    {
        return array_values(collect(Sourcing::comparison($event))->where('compliance', 'compliant')
            ->map(fn ($row) => (string) $row['quotation']->supplier_id)->all());
    }

    /** A supplier bids a new total for its whole offer, in the offer's currency. */
    public static function bid(SourcingEvent $event, Supplier $supplier, mixed $total, User $by): AuctionBid
    {
        return DB::transaction(function () use ($event, $supplier, $total, $by) {
            $event = SourcingEvent::query()->lockForUpdate()->findOrFail($event->id);
            $now = CarbonImmutable::now();
            if (self::status($event, $now) !== 'running') {
                throw ValidationException::withMessages(['total' => 'The auction is not running.']);
            }
            if (! in_array($supplier->id, self::participants($event), true)) {
                throw ValidationException::withMessages(['total' => 'Your offer is not in this auction.']);
            }
            $quotation = Quotation::query()->where('sourcing_event_id', $event->id)->where('supplier_id', $supplier->id)->where('status', 'received')->firstOrFail();
            $amount = Money::parse($total, $quotation->currency, 'total');
            $last = AuctionBid::query()->where('sourcing_event_id', $event->id)->where('supplier_id', $supplier->id)->orderByDesc('placed_at')->value('total_minor') ?? $quotation->total_minor;
            // The bid must beat the supplier's own last price by the decrement (rounded up to one minor unit).
            $ceiling = $last - max(1, intdiv((int) $last * (int) $event->getAttribute('auction_decrement_bp') + 9999, 10000));
            if ($amount <= 0 || $amount > $ceiling) {
                throw ValidationException::withMessages(['total' => 'Bid at most '.Money::format(max(0, $ceiling), $quotation->currency).'.']);
            }
            $bid = AuctionBid::query()->create([
                'sourcing_event_id' => $event->id, 'quotation_id' => $quotation->id, 'supplier_id' => $supplier->id,
                'total_minor' => $amount, 'total_base_minor' => Money::toBase($amount, $quotation->currency, $quotation->rate_minor),
                'placed_by' => $by->id, 'placed_at' => $now,
            ]);
            // Against last-second bidding: a bid near the end moves the end.
            $extension = (int) $event->getAttribute('auction_extension_minutes');
            $ends = CarbonImmutable::parse($event->getAttribute('auction_ends_at'));
            if ($extension > 0 && $ends->diffInSeconds($now, true) < $extension * 60) {
                $event->forceFill(['auction_ends_at' => $now->addMinutes($extension)])->save();
            }
            if ($event->getAttribute('auction_status') === 'scheduled') {
                $event->forceFill(['auction_status' => 'running'])->save();
            }

            return $bid;
        });
    }

    /**
     * What a bidder sees: its own last price, its rank, the end time, and
     * the best price only when the auction shows it. Never who else bids.
     *
     * @return array<string, mixed>
     */
    public static function board(SourcingEvent $event, string $supplierId): array
    {
        $standings = self::standings($event);
        $mine = $standings[$supplierId] ?? null;
        $rank = $mine === null ? null : 1 + collect($standings)->filter(fn ($s) => $s['base'] < $mine['base'])->count();

        return [
            'status' => self::status($event),
            'startsAt' => CarbonImmutable::parse($event->getAttribute('auction_starts_at'))->toIso8601String(),
            'endsAt' => CarbonImmutable::parse($event->getAttribute('auction_ends_at'))->toIso8601String(),
            'decrementBp' => (int) $event->getAttribute('auction_decrement_bp'),
            'current' => $mine === null ? null : Money::major($mine['total'], $mine['currency']),
            'currency' => $mine['currency'] ?? null,
            'rank' => $rank,
            'bidders' => count($standings),
            'best' => $event->getAttribute('auction_shows') === 'best' && $standings !== []
                ? Money::format((int) collect($standings)->min('base'), Money::base()) : null,
        ];
    }

    /**
     * Each participant's current price: its last bid, or its offer.
     *
     * @return array<string, array{total: int, base: int, currency: string, quotation_id: string, bid: bool}>
     */
    public static function standings(SourcingEvent $event): array
    {
        $participants = self::participants($event);
        $quotations = Quotation::query()->where('sourcing_event_id', $event->id)->whereIn('supplier_id', $participants)->where('status', 'received')->get();
        $standings = [];
        foreach ($quotations as $quotation) {
            $last = AuctionBid::query()->where('sourcing_event_id', $event->id)->where('supplier_id', $quotation->supplier_id)->orderByDesc('placed_at')->first();
            $standings[$quotation->supplier_id] = [
                'total' => $last->total_minor ?? $quotation->total_minor, 'base' => $last->total_base_minor ?? $quotation->total_base_minor,
                'currency' => $quotation->currency, 'quotation_id' => $quotation->id, 'bid' => $last !== null,
            ];
        }

        return $standings;
    }

    /**
     * Once time is up: apply each supplier's final bid to its offer as a
     * discount (the offer before it is kept as a revision). Run by the
     * buyer, the scheduler, or the first page read after the end.
     */
    public static function finish(SourcingEvent $event, ?User $by = null): bool
    {
        return DB::transaction(function () use ($event, $by) {
            $event = SourcingEvent::query()->lockForUpdate()->findOrFail($event->id);
            if (self::status($event) !== 'ended') {
                return false;
            }
            $applied = 0;
            foreach (self::standings($event) as $standing) {
                if (! $standing['bid']) {
                    continue;
                }
                $quotation = Quotation::query()->lockForUpdate()->findOrFail($standing['quotation_id']);
                $cut = $quotation->total_minor - $standing['total'];
                if ($cut <= 0) {
                    continue;
                }
                $actor = $by ?? User::query()->whereKey(AuctionBid::query()->where('quotation_id', $quotation->id)->orderByDesc('placed_at')->value('placed_by'))->firstOrFail();
                Sourcing::keepRevision($quotation, $event, $actor);
                $quotation->forceFill([
                    'discount_minor' => $quotation->discount_minor + $cut, 'total_minor' => $standing['total'],
                    'total_base_minor' => $standing['base'], 'revision' => $quotation->revision + 1,
                ])->save();
                $applied++;
            }
            $event->forceFill(['auction_status' => 'closed'])->save();
            AuditTrail::record('auction.closed', $event, $by, ['offers_changed' => $applied]);

            return true;
        });
    }

    /** Scheduler: finish every auction whose time is up. */
    public static function finishDue(): int
    {
        $done = 0;
        foreach (SourcingEvent::query()->whereIn('auction_status', ['scheduled', 'running'])->where('auction_ends_at', '<=', now())->get() as $event) {
            $done += self::finish($event) ? 1 : 0;
        }

        return $done;
    }
}
