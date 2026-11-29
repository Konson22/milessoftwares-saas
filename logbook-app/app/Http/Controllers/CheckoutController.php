<?php

namespace App\Http\Controllers;

use App\Logbook\Access;
use App\Logbook\AssetAvailability;
use App\Logbook\AssetCheckouts;
use App\Logbook\AssetRequests;
use App\Logbook\BookingPolicies;
use App\Logbook\Member;
use App\Logbook\Models\AssetAllocation;
use App\Logbook\Models\AssetCheckout;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\RentalItem;
use App\Logbook\Tasks;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Check-out and check-in of booked assets (ADR-0036 phase 3). Every rule
 * lives in AssetCheckouts; this shapes the list page and passes actions on.
 */
class CheckoutController extends Controller
{
    public function index(Request $request): Response
    {
        $member = Member::current();
        $manages = AssetCheckouts::manages($member);
        abort_unless($manages || AssetRequests::seesAll($member) || AssetRequests::creates($member), 403);
        $tab = in_array($request->query('tab'), ['pending', 'out', 'overdue', 'history'], true) ? (string) $request->query('tab') : 'out';
        $base = fn () => AssetCheckout::query()->when(! $manages && ! AssetRequests::seesAll($member),
            fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('holder_id', $member->id)
                ->orWhereIn('request_id', AssetRequests::visible($member)->select('id'))));
        $query = $base()->with('resource:id,code,name')->orderByDesc('released_at');
        $now = CarbonImmutable::now();
        match ($tab) {
            'pending' => $query->where('status', 'pending'),
            'overdue' => $query->where('status', 'out')->where('due_at', '<', $now),
            'history' => $query->whereIn('status', ['returned', 'lost', 'cancelled']),
            default => $query->where('status', 'out'),
        };

        return Inertia::render('checkouts/index', [
            'tab' => $tab,
            'counts' => [
                'pending' => $base()->where('status', 'pending')->count(),
                'out' => $base()->where('status', 'out')->count(),
                'overdue' => $base()->where('status', 'out')->where('due_at', '<', $now)->count(),
            ],
            'checkouts' => $query->paginate(25)->withQueryString()->through(fn (AssetCheckout $c) => self::row($c)),
        ]);
    }

    public function release(Request $request, string $allocation): RedirectResponse
    {
        $found = AssetAllocation::query()->findOrFail($allocation);
        AssetRequests::find($found->request_id);
        $checkout = AssetCheckouts::release($found, $request->all(), $this->user());

        return back()->with('success', $checkout->status === 'out' ? "{$checkout->reference}: checked out." : "{$checkout->reference}: waiting for the receiver to confirm.");
    }

    public function confirm(string $checkout): RedirectResponse
    {
        $found = AssetCheckouts::confirm(self::find($checkout), $this->user());

        return back()->with('success', "{$found->reference}: you have it now.");
    }

    public function decline(Request $request, string $checkout): RedirectResponse
    {
        $found = AssetCheckouts::decline(self::find($checkout), $request->string('reason')->toString(), $this->user());

        return back()->with('success', "{$found->reference}: declined.");
    }

    public function receive(Request $request, string $checkout): RedirectResponse
    {
        $found = AssetCheckouts::receive(self::find($checkout), $request->all(), $this->user());

        return back()->with('success', $found->status === 'lost' ? "{$found->reference}: recorded lost." : "{$found->reference}: checked in.");
    }

    /**
     * The check-out data for an allocation on the request page.
     *
     * @return array<string, mixed>|null
     */
    public static function forAllocation(AssetAllocation $allocation): ?array
    {
        $checkout = AssetCheckout::query()->where('allocation_id', $allocation->id)->whereIn('status', AssetCheckout::OPEN)->first()
            ?? AssetCheckout::query()->where('allocation_id', $allocation->id)->latest('released_at')->first();

        return $checkout !== null ? self::row($checkout) : null;
    }

    /**
     * What the release form needs for an asset: the accessories to check
     * and the meter it reads.
     *
     * @return array<string, mixed>
     */
    public static function releaseHints(LogResource $resource): array
    {
        $policy = BookingPolicies::for($resource);
        $measure = null;
        $last = null;
        foreach (['odometer', 'hour_meter'] as $m) {
            if (($value = AssetCheckouts::lastReading($resource->id, $m)) !== null) {
                [$measure, $last] = [$m, $value];
                break;
            }
        }

        return [
            'accessories' => $policy !== null ? ($policy->accessories ?? []) : [],
            'measure' => $measure, 'lastReading' => $last, 'condition' => $resource->condition,
            'needsCheckoutSheet' => $policy?->checkout_sheet_id !== null, 'needsReturnSheet' => $policy?->return_sheet_id !== null,
        ];
    }

    /**
     * The asset page: its last check-outs (internal and rentals), newest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function forAsset(LogResource $resource): array
    {
        return array_values(AssetCheckout::query()->where('log_resource_id', $resource->id)->with('resource:id,code,name')
            ->latest('released_at')->limit(10)->get()->map(fn (AssetCheckout $c) => self::row($c))->all());
    }

    /**
     * Entries recorded on the asset by its holder while it was out: the
     * operational record of the check-out (phase 4). Read access applies.
     *
     * @return array{count: int, latest: list<array{id: string, at: string}>}
     */
    private static function entries(AssetCheckout $c): array
    {
        if ($c->holder_id === null || $c->status === 'pending' || $c->status === 'cancelled') {
            return ['count' => 0, 'latest' => []];
        }
        $query = Access::entries()->where('status', '!=', 'draft')->where(fn (Builder $any) => $any
            // ADR-0037 A12: started from this check-out.
            ->where(fn (Builder $q) => $q->where('context_type', 'checkout')->where('context_id', $c->id))
            ->orWhere(fn (Builder $w) => $w->where('created_by', $c->holder_id)
                ->where(fn (Builder $q) => $q->where('resource_id', $c->log_resource_id)->orWhere('meter_resource_id', $c->log_resource_id))
                ->where('created_at', '>=', $c->confirmed_at ?? $c->released_at)
                ->when($c->returned_at !== null, fn (Builder $q) => $q->where('created_at', '<=', $c->returned_at))));

        return [
            'count' => (clone $query)->count(),
            'latest' => array_values((clone $query)->latest('created_at')->limit(5)->get(['id', 'created_at'])
                ->map(fn ($e) => ['id' => (string) $e->id, 'at' => AssetAvailability::local($e->created_at->toImmutable())])->all()),
        ];
    }

    private static function find(string $id): AssetCheckout
    {
        $found = AssetCheckout::query()->findOrFail($id);
        $member = Member::current();
        if ($found->holder_id !== $member->id && ! AssetCheckouts::manages($member)) {
            abort_if($found->request_id === null, 404);
            AssetRequests::find($found->request_id);
        }

        return $found;
    }

    /** @return array<string, mixed> */
    private static function row(AssetCheckout $c): array
    {
        $member = Member::current();

        return [
            'id' => $c->id, 'reference' => $c->reference, 'status' => $c->status, 'statusLabel' => AssetCheckout::STATUSES[$c->status],
            'asset' => $c->resource->label(), 'resourceId' => $c->log_resource_id, 'requestId' => $c->request_id,
            'holder' => $c->holder_id !== null ? Tasks::name($c->holder_id) : ($c->party_name ?? 'Rental party'),
            'rentalId' => $c->rental_item_id !== null ? RentalItem::query()->whereKey($c->rental_item_id)->value('agreement_id') : null,
            'entries' => self::entries($c), 'releasedBy' => Tasks::name($c->released_by),
            'releasedAt' => AssetAvailability::local($c->released_at), 'dueAt' => AssetAvailability::local($c->due_at),
            'returnedAt' => $c->returned_at !== null ? AssetAvailability::local($c->returned_at) : null,
            'overdue' => $c->overdue(), 'measure' => $c->reading_measure, 'openingReading' => $c->opening_reading,
            'closingReading' => $c->closing_reading, 'openingCondition' => $c->opening_condition, 'returnCondition' => $c->return_condition,
            'accessoriesOut' => $c->accessories_out ?? [], 'accessoriesBack' => $c->accessories_back ?? [],
            'outcome' => $c->outcome, 'outcomeLabel' => $c->outcome !== null ? AssetCheckout::OUTCOMES[$c->outcome] : null,
            'declineReason' => $c->decline_reason, 'returnNote' => $c->return_note, 'issueId' => $c->issue_id,
            'can' => [
                'confirm' => $c->status === 'pending' && $c->holder_id === $member->id,
                'decline' => $c->status === 'pending' && ($c->holder_id === $member->id || AssetCheckouts::manages($member)),
                'receive' => $c->status === 'out' && $c->rental_item_id === null && AssetCheckouts::manages($member),
                // ADR-0037 A12: the holder writes an entry from it, the asset and opening reading filled in.
                'record' => $c->status === 'out' && $c->holder_id === $member->id && Gate::allows('logbook.entries.create'),
            ],
        ];
    }
}
