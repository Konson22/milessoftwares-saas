<?php

namespace App\Http\Controllers;

use App\Procurement\Auctions;
use App\Procurement\Categories;
use App\Procurement\Clarifications;
use App\Procurement\Models\Addendum;
use App\Procurement\Models\AuctionBid;
use App\Procurement\Models\Clarification;
use App\Procurement\Models\QuotationRevision;
use App\Procurement\Models\Requisition;
use App\Procurement\Models\SourcingEvent;
use App\Procurement\Models\Supplier;
use App\Procurement\Models\SupplierPool;
use App\Procurement\Money;
use App\Procurement\Sourcing;
use App\Procurement\SupplierPools;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * ADR-0044 on a sourcing event: questions and answers, addenda, revised
 * offers, joined requisitions, the supplier pool it draws on, and reverse
 * auctions. Routes check procurement.sourcing.manage; the domain checks state.
 */
class SourcingRoundsController extends Controller
{
    /**
     * What the sourcing page shows of all this.
     *
     * @return array<string, mixed>
     */
    public static function forEvent(SourcingEvent $event): array
    {
        Auctions::finish($event);
        $event->refresh();
        $pricesOpen = $event->pricesOpen();
        $names = Supplier::query()->pluck('name', 'id');
        $auction = $event->getAttribute('auction_status');

        return [
            'visibility' => $event->visibility, 'round' => $event->round, 'questionsDueAt' => self::time($event->questions_due_at),
            'poolId' => $event->pool_id, 'pool' => $event->pool_id !== null ? SupplierPool::query()->whereKey($event->pool_id)->value('name') : null,
            'pools' => SupplierPools::enabled() ? SupplierPool::query()->where('status', 'open')->orderBy('name')->get()->map(fn ($p) => ['value' => $p->id, 'label' => $p->name])->all() : [],
            'sensitive' => Categories::sensitive($event->category_id),
            'clarifications' => Clarification::query()->where('sourcing_event_id', $event->id)->orderBy('created_at')->get()->map(fn (Clarification $c) => [
                'id' => $c->id, 'supplier' => $c->supplier_id !== null ? ($names[$c->supplier_id] ?? null) : null, 'question' => $c->question,
                'answer' => $c->answer, 'shared' => $c->shared, 'askedAt' => self::time($c->created_at), 'answeredAt' => self::time($c->answered_at),
            ])->all(),
            'addenda' => Addendum::query()->where('sourcing_event_id', $event->id)->orderBy('number')->get()->map(fn (Addendum $a) => [
                'number' => $a->number, 'title' => $a->title, 'body' => $a->body, 'previousDueAt' => self::time($a->previous_due_at), 'newDueAt' => self::time($a->new_due_at), 'at' => self::time($a->created_at),
            ])->all(),
            // Replaced versions of offers: when, and through which channel; never their prices while sealed.
            'revisions' => QuotationRevision::query()->whereIn('quotation_id', $event->quotations()->select('id'))->with('quotation:id,supplier_id')->orderBy('created_at')->get()
                ->map(fn (QuotationRevision $r) => ['supplier' => $names[$r->quotation->supplier_id] ?? '', 'revision' => $r->revision, 'round' => $r->round, 'sealed' => $r->sealed, 'at' => self::time($r->created_at)])->all(),
            'joinedRequisitions' => Requisition::query()->whereIn('id', DB::table('sourcing_event_requisitions')->where('sourcing_event_id', $event->id)->select('requisition_id'))
                ->orderBy('number')->get()->map(fn (Requisition $r) => ['id' => $r->id, 'number' => $r->number, 'title' => $r->title])->all(),
            'joinable' => $event->status === 'draft' ? Requisition::query()->where('status', 'approved')->whereKeyNot($event->requisition_id)->orderByDesc('number')->limit(100)->get()
                ->map(fn (Requisition $r) => ['value' => $r->id, 'label' => "{$r->number} · {$r->title}"])->all() : [],
            'auction' => $auction === null ? null : [
                'status' => Auctions::status($event), 'startsAt' => self::time($event->getAttribute('auction_starts_at')), 'endsAt' => self::time($event->getAttribute('auction_ends_at')),
                'decrementBp' => $event->getAttribute('auction_decrement_bp'), 'extensionMinutes' => $event->getAttribute('auction_extension_minutes'), 'shows' => $event->getAttribute('auction_shows'),
                'bids' => $pricesOpen ? AuctionBid::query()->where('sourcing_event_id', $event->id)->orderBy('placed_at')->get()->map(fn (AuctionBid $b) => [
                    'supplier' => $names[$b->supplier_id] ?? '', 'total' => Money::format($b->total_base_minor, Money::base()), 'at' => $b->placed_at->format('Y-m-d H:i:s.v'),
                ])->all() : [],
            ],
            'canAuction' => Gate::allows('procurement.sourcing.manage') && $event->status === 'evaluation' && $pricesOpen && ! in_array($auction, ['scheduled', 'running'], true)
                && ! Categories::sensitive($event->category_id),
        ];
    }

    public function ask(Request $request, SourcingEvent $event): RedirectResponse
    {
        Clarifications::ask($event, null, (string) $request->validate(['question' => ['required', 'string', 'max:5000']])['question'], $this->user());

        return back()->with('success', 'Clarification recorded; answer it to publish.');
    }

    public function answer(Request $request, SourcingEvent $event, string $clarification): RedirectResponse
    {
        $data = $request->validate(['answer' => ['required', 'string', 'max:10000'], 'shared' => ['boolean']]);
        Clarifications::answer(Clarification::query()->where('sourcing_event_id', $event->id)->findOrFail($clarification), $data['answer'], (bool) ($data['shared'] ?? true), $this->user());

        return back()->with('success', 'Answer sent.');
    }

    public function addendum(Request $request, SourcingEvent $event): RedirectResponse
    {
        $data = $request->validate(['title' => ['required', 'string', 'max:255'], 'body' => ['required', 'string', 'max:20000'], 'new_due_at' => ['nullable', 'date']]);
        $addendum = Clarifications::publishAddendum($event, $data['title'], $data['body'], $data['new_due_at'] ?? null, $this->user());

        return back()->with('success', "Addendum {$addendum->number} published.");
    }

    public function revisedOffers(Request $request, SourcingEvent $event): RedirectResponse
    {
        $data = $request->validate(['supplier_ids' => ['required', 'array', 'min:1'], 'supplier_ids.*' => ['uuid'], 'quotes_due_at' => ['required', 'date'], 'reason' => ['required', 'string', 'max:2000']]);
        Sourcing::requestRevisedOffers($event, $data['supplier_ids'], $data['quotes_due_at'], $data['reason'], $this->user());

        return back()->with('success', 'Revised offers asked for.');
    }

    public function joinRequisition(Request $request, SourcingEvent $event): RedirectResponse
    {
        $id = (string) $request->validate(['requisition_id' => ['required', 'uuid']])['requisition_id'];
        Sourcing::addRequisition($event, Requisition::query()->findOrFail($id), $this->user());

        return back()->with('success', 'Requisition joined; its lines are now items of this event.');
    }

    public function pool(Request $request, SourcingEvent $event): RedirectResponse
    {
        $id = $request->validate(['pool_id' => ['nullable', 'uuid']])['pool_id'] ?? null;
        SupplierPools::useFor($event, $id, $this->user());

        return back()->with('success', $id === null ? 'No pool.' : 'The event draws on the pool: its admitted members are invited at issue.');
    }

    public function scheduleAuction(Request $request, SourcingEvent $event): RedirectResponse
    {
        $data = $request->validate([
            'starts_at' => ['required', 'date'], 'ends_at' => ['required', 'date'],
            'decrement_bp' => ['required', 'integer'], 'extension_minutes' => ['required', 'integer'], 'shows' => ['required', 'in:rank,best'],
        ]);
        Auctions::schedule($event, $data, $this->user());

        return back()->with('success', 'Auction scheduled; the bidders are told.');
    }

    public function cancelAuction(Request $request, SourcingEvent $event): RedirectResponse
    {
        Auctions::cancel($event, (string) $request->validate(['reason' => ['required', 'string', 'max:1000']])['reason'], $this->user());

        return back()->with('success', 'Auction cancelled.');
    }
}
