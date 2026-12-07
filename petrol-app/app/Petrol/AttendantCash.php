<?php

namespace App\Petrol;

use App\Models\Attendant;
use App\Models\CashTransfer;
use App\Models\FuelSale;
use App\Models\PaymentMethod;
use App\Models\SalePayment;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\Station;
use App\Models\User;
use App\Support\Money;
use App\Support\Volume;

/**
 * An attendant's cash over a shift: what they sold for cash, what they
 * handed in and the cashier counted, what waits to be counted, and what is
 * still in their bag. Each currency on its own: SSP and USD are never added
 * together. The same figures feed the attendant's phone, the cash desk,
 * the shift page and the reports.
 *
 * Held = cash sold - counted at hand-ins - counted at closing. The closing
 * count (per pump assignment, in the workspace currency) is the last
 * hand-in of the day. A hand-in counted short (disputed) leaves the
 * difference with the attendant, as Custody does. Other currencies have no
 * closing count: they are handed in before the shift closes.
 */
class AttendantCash
{
    public function __construct(private readonly MeteredCash $metered) {}

    /**
     * One row per attendant who worked the shift.
     *
     * @return list<array<string, mixed>>
     */
    public function shift(Shift $shift): array
    {
        $ids = ShiftAssignment::query()->where('shift_id', $shift->id)->distinct()->pluck('attendant_id')->all();

        return $this->rows($shift, $ids);
    }

    /**
     * The attendant linked to this person on the shift, or null.
     *
     * @return array<string, mixed>|null
     */
    public function mine(Shift $shift, User $user): ?array
    {
        $attendant = Attendant::query()->where('user_id', $user->id)->first();
        if ($attendant === null) {
            return null;
        }
        $worked = ShiftAssignment::query()->where('shift_id', $shift->id)->where('attendant_id', $attendant->id)->exists();
        if (! $worked) {
            return null;
        }

        return $this->rows($shift, [$attendant->id])[0] ?? null;
    }

    /**
     * @param  list<string>  $attendantIds
     * @return list<array<string, mixed>>
     */
    private function rows(Shift $shift, array $attendantIds): array
    {
        if ($attendantIds === []) {
            return [];
        }
        $books = Money::currency();
        $tolerances = Station::query()->where('branch_id', $shift->branch_id)->first()?->tolerances() ?? Tolerances::from(null);
        $names = Attendant::query()->whereIn('id', $attendantIds)->pluck('name', 'id');
        $onPump = ShiftAssignment::query()->where('shift_id', $shift->id)->whereNull('ended_at')
            ->where('status', ShiftAssignment::ACTIVE)->pluck('attendant_id')->flip();

        $sales = FuelSale::query()->where('shift_id', $shift->id)->whereIn('attendant_id', $attendantIds)
            ->where('status', FuelSale::POSTED)->get(['id', 'attendant_id', 'collected_by', 'currency', 'quantity_milli', 'total_minor']);
        $payments = SalePayment::query()->whereIn('fuel_sale_id', $sales->pluck('id'))->get(['fuel_sale_id', 'kind', 'currency', 'amount_minor'])->groupBy('fuel_sale_id');
        $closing = ShiftAssignment::query()->where('shift_id', $shift->id)->whereIn('attendant_id', $attendantIds)
            ->whereNotNull('counted_cash_minor')->get(['attendant_id', 'counted_cash_minor'])->groupBy('attendant_id')
            ->map(fn ($rows) => (int) $rows->sum('counted_cash_minor'));
        $transfers = CashTransfer::query()->where('shift_id', $shift->id)->where('source_type', CashTransfer::ATTENDANT)
            ->whereIn('source_id', $attendantIds)->get();

        $rows = [];
        foreach ($attendantIds as $id) {
            $mine = $sales->where('attendant_id', $id);
            $byKind = [];
            $cash = [];
            foreach ($mine as $sale) {
                $saleCurrency = $sale->currency ?: $books;
                foreach ($payments->get($sale->id, collect()) as $payment) {
                    $code = $payment->currency ?: $saleCurrency;
                    $key = $payment->kind.'|'.$code;
                    $byKind[$key] = ($byKind[$key] ?? 0) + (int) $payment->amount_minor;
                    if ($payment->kind === PaymentMethod::CASH && $sale->collected_by === 'attendant') {
                        $cash[$code] = ($cash[$code] ?? 0) + (int) $payment->amount_minor;
                    }
                }
            }
            // Bills-only stations: what the meter shows beyond the bills was sold for cash.
            $metered = $this->metered->forAttendant($shift, $id);
            foreach ($metered as $code => $minor) {
                $cash[$code] = ($cash[$code] ?? 0) + $minor;
            }
            $meterOpen = $this->metered->stillOpen($shift, $id);
            $theirs = $transfers->where('source_id', $id);
            $codes = array_unique([...array_keys($cash), ...$theirs->map(fn (CashTransfer $t) => $t->countsToward($books))->all(), ...($closing->has($id) ? [$books] : [])]);
            sort($codes);
            $currencies = [];
            foreach ($codes as $code) {
                // G14: foreign cash that settles counts here at its rate.
                $inCode = $theirs->filter(fn (CashTransfer $t) => $t->countsToward($books) === $code);
                $settled = $inCode->whereIn('status', [CashTransfer::CONFIRMED, CashTransfer::DISPUTED]);
                $handed = (int) $settled->sum(fn (CashTransfer $t) => $t->countsFor());
                $crossed = $settled->filter(fn (CashTransfer $t) => $t->settles_currency !== null)
                    ->map(fn (CashTransfer $t) => ['currency' => $t->currency, 'minor' => (int) $t->counted_minor, 'creditMinor' => (int) $t->settles_minor])->values()->all();
                $short = (int) $settled->where('status', CashTransfer::DISPUTED)->sum(fn (CashTransfer $t) => (int) $t->declared_minor - (int) $t->counted_minor);
                $pending = (int) $inCode->where('status', CashTransfer::PENDING)->sum('declared_minor');
                $atClose = $code === $books ? (int) $closing->get($id, 0) : 0;
                $held = ($cash[$code] ?? 0) - $handed - $atClose;
                // Bills-only, meter not read yet: the bag is not known, never below nothing.
                if ($meterOpen) {
                    $held = max(0, $held);
                }
                $limit = $tolerances->bag($code);
                $currencies[] = [
                    'currency' => $code,
                    'cashSoldMinor' => $cash[$code] ?? 0,
                    'meteredMinor' => $metered[$code] ?? 0,
                    'handedInMinor' => $handed,
                    'countedAtCloseMinor' => $atClose,
                    'pendingMinor' => $pending,
                    'heldMinor' => $held,
                    // What they can still hand in: held cash not already on its way.
                    'toHandInMinor' => max(0, $held - $pending),
                    'shortMinor' => $short,
                    'limitMinor' => $limit,
                    'overLimit' => $limit > 0 && $held - $pending >= $limit,
                    'handIns' => $settled->count(),
                    'settledFrom' => $crossed,
                    'meterOpen' => $meterOpen,
                ];
            }
            $rows[] = [
                'attendantId' => $id,
                'name' => $names[$id] ?? 'Attendant',
                'onPump' => $onPump->has($id),
                'sales' => $mine->count(),
                'litres' => Volume::toLitres((int) $mine->sum('quantity_milli')),
                'payments' => collect($byKind)->map(function (int $minor, string $key) {
                    [$kind, $currency] = explode('|', $key);

                    return ['kind' => $kind, 'currency' => $currency, 'minor' => $minor];
                })->sortBy(['currency', 'kind'])->values()->all(),
                'currencies' => $currencies,
                'meterOpen' => $meterOpen,
                'overLimit' => collect($currencies)->contains('overLimit', true),
                'holding' => collect($currencies)->contains(fn (array $c) => $c['heldMinor'] > 0),
            ];
        }
        usort($rows, fn (array $a, array $b) => [$b['overLimit'], $b['holding'], $a['name']] <=> [$a['overLimit'], $a['holding'], $b['name']]);

        return $rows;
    }

    /**
     * Each attendant's cash over the shifts of a period at one station, per
     * currency: sold, handed in, counted at closing, counted short, and
     * still not handed in.
     *
     * @return list<array<string, mixed>>
     */
    public function period(string $branchId, string $from, string $to): array
    {
        $totals = [];
        $shifts = Shift::query()->where('branch_id', $branchId)->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)->orderBy('opened_at')->get();
        foreach ($shifts as $shift) {
            foreach ($this->shift($shift) as $row) {
                $id = $row['attendantId'];
                $totals[$id] ??= ['attendantId' => $id, 'name' => $row['name'], 'shifts' => 0, 'sales' => 0, 'milli' => 0, 'currencies' => []];
                $totals[$id]['shifts']++;
                $totals[$id]['sales'] += $row['sales'];
                $totals[$id]['milli'] += Volume::toMilli($row['litres']);
                foreach ($row['currencies'] as $line) {
                    $code = $line['currency'];
                    $sum = $totals[$id]['currencies'][$code] ?? ['currency' => $code, 'cashSoldMinor' => 0, 'handedInMinor' => 0, 'countedAtCloseMinor' => 0, 'shortMinor' => 0, 'heldMinor' => 0, 'handIns' => 0];
                    foreach (['cashSoldMinor', 'handedInMinor', 'countedAtCloseMinor', 'shortMinor', 'heldMinor', 'handIns'] as $field) {
                        $sum[$field] += $line[$field];
                    }
                    $totals[$id]['currencies'][$code] = $sum;
                }
            }
        }

        return array_values(array_map(fn (array $row) => [
            'attendantId' => $row['attendantId'],
            'name' => $row['name'],
            'shifts' => $row['shifts'],
            'sales' => $row['sales'],
            'litres' => Volume::toLitres($row['milli']),
            'currencies' => array_values($row['currencies']),
        ], collect($totals)->sortBy('name')->all()));
    }

    /**
     * Hand-ins of this shift, newest first.
     *
     * @param  list<string>|null  $attendantIds  null = everyone
     * @return list<array<string, mixed>>
     */
    public function handIns(Shift $shift, ?array $attendantIds = null): array
    {
        $books = Money::currency();
        $rows = CashTransfer::query()->where('shift_id', $shift->id)->where('source_type', CashTransfer::ATTENDANT)
            ->when($attendantIds !== null, fn ($query) => $query->whereIn('source_id', $attendantIds))
            ->latest()->limit(100)->get();
        $names = Attendant::query()->whereIn('id', $rows->pluck('source_id')->unique())->pluck('name', 'id');
        $people = User::query()->whereIn('id', $rows->flatMap(fn (CashTransfer $t) => [$t->destination_id, $t->confirmed_by])->filter()->unique())->pluck('name', 'id');

        return $rows->map(fn (CashTransfer $row) => [
            'id' => $row->id,
            'number' => $row->number,
            'attendant' => $names[$row->source_id] ?? 'Attendant',
            'attendantId' => $row->source_id,
            'cashier' => $people[$row->destination_id] ?? null,
            'cashierId' => $row->destination_id,
            'currency' => $row->currency ?: $books,
            'declaredMinor' => (int) $row->declared_minor,
            'countedMinor' => $row->counted_minor === null ? null : (int) $row->counted_minor,
            'status' => $row->status,
            'note' => $row->notes,
            'at' => $row->created_at?->toIso8601String(),
            'countedAt' => $row->confirmed_at?->toIso8601String(),
            'recordedByCashier' => (bool) $row->recorded_by_cashier,
            'acknowledged' => $row->acknowledged_at !== null,
        ])->values()->all();
    }
}
