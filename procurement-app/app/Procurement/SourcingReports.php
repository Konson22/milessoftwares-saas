<?php

namespace App\Procurement;

use App\Procurement\Models\Award;
use App\Procurement\Models\ConflictDeclaration;
use App\Procurement\Models\PolicyProfile;
use App\Procurement\Models\Quotation;
use App\Procurement\Models\SourcingEvent;
use App\Procurement\Models\Supplier;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Sourcing and compliance figures (ADR-0041 Phase 2): how competitive
 * sourcing was, how often the expected choice was set aside, late offers,
 * conflicts declared, cycle times, supplier document compliance and the
 * use of policy profiles. Counts only: no bid prices.
 */
final class SourcingReports
{
    /**
     * @return array<string, mixed>
     */
    public static function summary(?string $from, ?string $to): array
    {
        $events = self::events($from, $to)->with(['awards'])->get();
        $ids = $events->pluck('id');
        $offers = Quotation::query()->whereIn('sourcing_event_id', $ids)->where('status', 'received')->get(['id', 'sourcing_event_id', 'late', 'eligible']);
        $approved = Award::query()->whereIn('sourcing_event_id', $ids)->where('status', 'approved')->get();

        $byMethod = [];
        foreach (Sourcing::LABELS as $method => $label) {
            $mine = $events->where('method', $method);
            if ($mine->isEmpty()) {
                continue;
            }
            $awarded = $approved->whereIn('sourcing_event_id', $mine->pluck('id'));
            $eligible = $awarded->map(fn (Award $a) => $offers->where('sourcing_event_id', $a->sourcing_event_id)->where('eligible', true)->count());
            $byMethod[] = [
                'method' => $method,
                'label' => $label,
                'events' => $mine->count(),
                'awarded' => $awarded->count(),
                'cancelled' => $mine->where('status', 'cancelled')->count(),
                'averageOffers' => $eligible->isEmpty() ? null : round((float) $eligible->avg(), 1),
                'belowMinimum' => $awarded->filter(function (Award $a) use ($events, $offers) {
                    /** @var SourcingEvent $event */
                    $event = $events->firstWhere('id', $a->sourcing_event_id);

                    return in_array($event->method, ['rfq', 'rfp', 'tender'], true)
                        && $offers->where('sourcing_event_id', $a->sourcing_event_id)->where('eligible', true)->count() < $event->policy()['min_quotations'];
                })->count(),
                'deviations' => $awarded->filter(fn (Award $a) => trim((string) $a->deviation_reason) !== '')->count(),
            ];
        }

        $cycle = fn (Collection $pairs) => $pairs->isEmpty() ? null : round((float) $pairs->avg(), 1);
        $issuedToClosed = $events->filter(fn (SourcingEvent $e) => $e->getAttribute('issued_at') !== null && $e->getAttribute('closed_at') !== null)
            ->map(fn (SourcingEvent $e) => CarbonImmutable::parse($e->getAttribute('issued_at'))->diffInHours(CarbonImmutable::parse($e->getAttribute('closed_at'))) / 24);
        $closedToAward = $approved->map(function (Award $a) use ($events) {
            $closed = $events->firstWhere('id', $a->sourcing_event_id)?->getAttribute('closed_at');

            return $closed === null || $a->getAttribute('decided_at') === null ? null
                : CarbonImmutable::parse($closed)->diffInHours(CarbonImmutable::parse($a->getAttribute('decided_at'))) / 24;
        })->filter(fn ($days) => $days !== null);

        $conflicts = ConflictDeclaration::query()->whereIn('sourcing_event_id', $ids)->where('has_conflict', true)->get(['sourcing_event_id']);
        $profiles = PolicyProfile::query()->pluck('name', 'id');

        return [
            'events' => $events->count(),
            'byMethod' => $byMethod,
            'late' => [
                'received' => $offers->where('late', true)->count(),
                'accepted' => $offers->where('late', true)->where('eligible', true)->count(),
            ],
            'conflicts' => ['declared' => $conflicts->count(), 'events' => $conflicts->pluck('sourcing_event_id')->unique()->count()],
            'cycleDays' => ['issuedToClosed' => $cycle($issuedToClosed), 'closedToAward' => $cycle($closedToAward)],
            'profiles' => $events->whereNotNull('policy_profile_id')->groupBy('policy_profile_id')
                ->map(fn (Collection $group, $id) => ['name' => $profiles[$id] ?? '—', 'events' => $group->count()])->values()->all(),
            'suppliers' => self::compliance(),
        ];
    }

    /**
     * Active suppliers by document compliance: complete (every required
     * document verified and in date), or what blocks them.
     *
     * @return array{active: int, complete: int, expired: int, missing: int, pending: int}
     */
    public static function compliance(): array
    {
        $counts = ['active' => 0, 'complete' => 0, 'expired' => 0, 'missing' => 0, 'pending' => 0];
        Supplier::query()->where('status', 'active')->orderBy('id')->chunk(200, function ($suppliers) use (&$counts) {
            foreach ($suppliers as $supplier) {
                /** @var Supplier $supplier */
                $counts['active']++;
                $states = collect(SupplierDocuments::compliance($supplier))->filter(fn (array $row) => $row['type']->required)->pluck('state');
                match (true) {
                    $states->contains('expired') => $counts['expired']++,
                    $states->contains('missing') || $states->contains('rejected') => $counts['missing']++,
                    $states->contains('pending') => $counts['pending']++,
                    default => $counts['complete']++,
                };
            }
        });

        return $counts;
    }

    /** @return Builder<SourcingEvent> */
    public static function events(?string $from, ?string $to): Builder
    {
        return SourcingEvent::query()
            ->when($from, fn ($q, $date) => $q->whereDate('created_at', '>=', $date))
            ->when($to, fn ($q, $date) => $q->whereDate('created_at', '<=', $date));
    }
}
