<?php

namespace App\Logbook;

use App\Logbook\Models\LogException;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\RentalAgreement;
use App\Logbook\Models\RentalItem;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Rental tiles and operational reports (ADR-0035 §6, §8). Days, counts
 * and readings only: there is no amount anywhere.
 */
final class RentalReports
{
    /**
     * The dashboard tiles, or null for members without rental access.
     *
     * @return array<string, int>|null
     */
    public static function tiles(?CarbonImmutable $now = null): ?array
    {
        if (! Rentals::views()) {
            return null;
        }
        $now ??= CarbonImmutable::now();
        $local = $now->setTimezone(Workspace::current()->timezone ?? 'UTC');
        $active = fn () => RentalAgreement::query()->where('status', 'active');

        return [
            'hiredOut' => $active()->where('direction', 'outbound')->count(),
            'hiredIn' => $active()->where('direction', 'inbound')->count(),
            'dueSoon' => $active()->where('ends_at', '>=', $now)->where('ends_at', '<=', $local->addDays(7)->endOfDay()->utc())->count(),
            'overdue' => $active()->where('ends_at', '<', $now)->count(),
            'startingThisWeek' => RentalAgreement::query()->where('status', 'reserved')
                ->whereBetween('starts_at', [$local->startOfDay()->utc(), $local->addDays(7)->endOfDay()->utc()])->count(),
            'toVerify' => RentalItem::query()->whereNotNull('returned_at')->whereNull('verified_at')
                ->whereHas('agreement', fn (Builder $q) => $q->whereIn('status', ['active', 'returned']))->count(),
        ];
    }

    /**
     * @param  array{from: string, to: string, direction?: string|null, category?: string|null}  $filters  local days
     * @return array<string, mixed>
     */
    public static function report(array $filters): array
    {
        $tz = Workspace::current()->timezone ?? 'UTC';
        $from = CarbonImmutable::parse($filters['from'], $tz)->startOfDay();
        $to = CarbonImmutable::parse($filters['to'], $tz)->endOfDay();
        $now = CarbonImmutable::now();
        $periodEnd = $to->utc()->min($now);
        $periodDays = max(1.0, $from->utc()->diffInSeconds($to->utc()) / 86400);
        $direction = ($filters['direction'] ?? '') !== '' ? $filters['direction'] : null;
        $category = ($filters['category'] ?? '') !== '' ? $filters['category'] : null;

        // Agreements touching the period (by agreed dates or actual handover/return).
        $agreements = RentalAgreement::query()->with(['party:id,name', 'items.resource:id,code,name,category_id', 'items.resource.category:id,name'])
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->when($direction !== null, fn (Builder $q) => $q->where('direction', $direction))
            ->where('starts_at', '<=', $to->utc())->where(fn (Builder $q) => $q->where('ends_at', '>=', $from->utc())
            ->orWhereHas('items', fn (Builder $i) => $i->whereNull('returned_at')->whereNotNull('handed_over_at')))
            ->orderBy('starts_at')->get();

        $assets = [];
        $categories = [];
        $parties = [];
        $register = [];
        $daysByDirection = ['outbound' => 0.0, 'inbound' => 0.0];
        $issues = LogException::query()->whereIn('rental_agreement_id', $agreements->pluck('id'))
            ->selectRaw('rental_agreement_id, count(*) as n')->groupBy('rental_agreement_id')->pluck('n', 'rental_agreement_id');

        foreach ($agreements as $a) {
            $late = null;
            $usage = 0.0;
            $daysOut = 0.0;
            $maintenance = 0;
            foreach ($a->items as $item) {
                $r = $item->resource;
                if ($category !== null && $r->category_id !== $category) {
                    continue;
                }
                if ($item->handed_over_at !== null) {
                    $start = $item->handed_over_at->max($from->utc());
                    $end = ($item->returned_at ?? $now)->min($periodEnd);
                    $days = $end->gt($start) ? $start->diffInSeconds($end) / 86400 : 0.0;
                    $daysOut += $days;
                    $assets[$r->id] ??= ['id' => $r->id, 'label' => $r->label(), 'category' => $r->category?->name, 'days' => 0.0, 'agreements' => 0];
                    $assets[$r->id]['days'] += $days;
                    $assets[$r->id]['agreements']++;
                    $key = $r->category->name ?? 'No category';
                    $categories[$key] ??= ['category' => $key, 'days' => 0.0, 'assets' => []];
                    $categories[$key]['days'] += $days;
                    $categories[$key]['assets'][$r->id] = true;
                    $back = $item->returned_at ?? ($a->status === 'active' ? $now : null);
                    if ($back !== null && $back->gt($a->ends_at)) {
                        $late = max($late ?? 0.0, $a->ends_at->diffInSeconds($back) / 86400);
                    }
                    if ($item->opening_reading !== null && $item->closing_reading !== null) {
                        $usage += (float) $item->closing_reading - (float) $item->opening_reading;
                    }
                    $maintenance += Maintenance::query()->where('resource_id', $r->id)
                        ->whereBetween('created_at', [$item->handed_over_at, $item->returned_at ?? $now])->count();
                }
            }
            $daysByDirection[$a->direction] += $daysOut;
            $p = $a->party;
            $parties[$p->id] ??= ['name' => $p->name, 'agreements' => 0, 'late' => 0, 'daysLate' => 0.0, 'issues' => 0];
            $parties[$p->id]['agreements']++;
            $parties[$p->id]['issues'] += (int) ($issues[$a->id] ?? 0);
            if ($late !== null) {
                $parties[$p->id]['late']++;
                $parties[$p->id]['daysLate'] += $late;
            }
            $register[] = [
                'id' => $a->id, 'reference' => $a->reference, 'direction' => $a->direction, 'status' => $a->status, 'party' => $p->name,
                'startsAt' => Rentals::local($a->starts_at), 'endsAt' => Rentals::local($a->ends_at),
                'assets' => $a->items->count(), 'daysOut' => round($daysOut, 1), 'daysLate' => $late !== null ? round($late, 1) : null,
                'usage' => $usage !== 0.0 ? round($usage, 2) : null, 'issues' => (int) ($issues[$a->id] ?? 0), 'maintenance' => $maintenance,
            ];
        }

        $utilisation = array_values(array_map(fn ($row) => [
            ...$row, 'days' => round($row['days'], 1), 'share' => round(min(1, $row['days'] / $periodDays) * 100, 1),
        ], $assets));
        usort($utilisation, fn ($x, $y) => $y['days'] <=> $x['days']);
        $byCategory = array_values(array_map(fn ($row) => [
            'category' => $row['category'], 'assets' => count($row['assets']), 'days' => round($row['days'], 1),
            'share' => round(min(1, $row['days'] / ($periodDays * max(1, count($row['assets'])))) * 100, 1),
        ], $categories));

        return [
            'register' => $register,
            'utilisation' => $utilisation,
            'byCategory' => $byCategory,
            'directions' => ['outbound' => round($daysByDirection['outbound'], 1), 'inbound' => round($daysByDirection['inbound'], 1)],
            'parties' => array_values(array_map(fn ($row) => [...$row, 'daysLate' => round($row['daysLate'], 1)], $parties)),
            'periodDays' => round($periodDays, 1),
        ];
    }
}
