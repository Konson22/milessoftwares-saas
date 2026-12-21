<?php

namespace App\Finance\Payroll;

use App\Models\Employee;
use App\Models\PayrollAllocation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Where a person's pay is charged, split by percentage (RFQ 5.9.10).
 *
 * A person has one set of lines at any date; the lines are a cost centre,
 * project and grant each, with a share, and the shares total 100%. Saving a
 * set from a date closes the set before it the day before. A person with no
 * lines is charged to nothing (untagged), as before. Every change is audited.
 */
class Allocations
{
    /** The whole, in basis points. */
    public const WHOLE = 10000;

    public function __construct(private readonly AuditTrail $audit) {}

    /**
     * Replaces the person's allocation from a date.
     *
     * @param  list<array{cost_centre_id?: string|null, project_id?: string|null, grant_id?: string|null, percent: string|int|float}>  $lines  an empty list clears it
     *
     * @throws ValidationException unless the shares total 100%, each line charges something, and no two lines charge the same thing
     */
    public function replace(Employee $employee, array $lines, CarbonImmutable $from, User $by): void
    {
        $set = [];
        $seen = [];
        foreach ($lines as $line) {
            $row = [
                'cost_centre_id' => ($line['cost_centre_id'] ?? null) ?: null,
                'project_id' => ($line['project_id'] ?? null) ?: null,
                'grant_id' => ($line['grant_id'] ?? null) ?: null,
                'percent_bp' => self::basisPoints($line['percent'] ?? null),
            ];
            if ($row['cost_centre_id'] === null && $row['project_id'] === null && $row['grant_id'] === null) {
                throw ValidationException::withMessages(['lines' => 'Each line needs a cost centre, a project or a grant.']);
            }
            $key = implode('|', [$row['cost_centre_id'], $row['project_id'], $row['grant_id']]);
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(['lines' => 'Two lines charge the same thing: join them into one.']);
            }
            $seen[$key] = true;
            $set[] = $row;
        }
        $total = array_sum(array_column($set, 'percent_bp'));
        if ($set !== [] && $total !== self::WHOLE) {
            throw ValidationException::withMessages(['lines' => 'The shares must total 100%: they total '.rtrim(rtrim(number_format($total / 100, 2, '.', ''), '0'), '.').'%.']);
        }

        DB::transaction(function () use ($employee, $set, $from, $by) {
            $before = $this->linesOn($employee, $from);
            // A set starting the same day is replaced; an earlier one ends the day before.
            PayrollAllocation::query()->where('employee_id', $employee->id)->whereDate('effective_from', '>=', $from->toDateString())->delete();
            PayrollAllocation::query()->where('employee_id', $employee->id)
                ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $from->toDateString()))
                ->update(['effective_to' => $from->subDay()->toDateString()]);

            foreach ($set as $row) {
                PayrollAllocation::query()->create($row + ['employee_id' => $employee->id, 'effective_from' => $from, 'created_by' => $by->id]);
            }

            $shape = fn (Collection|array $rows) => collect($rows)->map(fn ($row) => [
                'cost_centre_id' => $row['cost_centre_id'] ?? $row->cost_centre_id ?? null,
                'project_id' => $row['project_id'] ?? $row->project_id ?? null,
                'grant_id' => $row['grant_id'] ?? $row->grant_id ?? null,
                'percent_bp' => $row['percent_bp'] ?? $row->percent_bp,
            ])->values()->all();
            $this->audit->record('employee.allocated', $employee, $by, ['from' => $from->toDateString(), 'before' => $shape($before), 'after' => $shape($set)]);
        });
    }

    /**
     * The lines in force on a day, largest share first.
     *
     * @return Collection<int, PayrollAllocation>
     */
    public function linesOn(Employee $employee, CarbonImmutable $on): Collection
    {
        return PayrollAllocation::query()
            ->where('employee_id', $employee->id)
            ->whereDate('effective_from', '<=', $on->toDateString())
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $on->toDateString()))
            ->orderByDesc('percent_bp')->orderBy('id')
            ->get();
    }

    /**
     * An amount divided by shares, to the minor unit: each gets its share
     * rounded down, and what is left goes one unit at a time to the largest
     * remainders (the first of equals), so the parts always add up.
     *
     * @param  list<int>  $basisPoints  totalling WHOLE
     * @return list<int>
     */
    public static function split(int $amountMinor, array $basisPoints): array
    {
        $parts = [];
        $remainders = [];
        foreach ($basisPoints as $index => $bp) {
            $parts[$index] = intdiv($amountMinor * $bp, self::WHOLE);
            $remainders[$index] = ($amountMinor * $bp) % self::WHOLE;
        }
        $left = $amountMinor - array_sum($parts);
        $order = array_keys($remainders);
        usort($order, fn (int $a, int $b) => $remainders[$b] <=> $remainders[$a] ?: $a <=> $b);
        foreach (array_slice($order, 0, $left) as $index) {
            $parts[$index]++;
        }

        return $parts;
    }

    private static function basisPoints(mixed $percent): int
    {
        if (! is_numeric($percent) || (float) $percent <= 0 || (float) $percent > 100 || abs((float) $percent * 100 - round((float) $percent * 100)) > 0.0001) {
            throw ValidationException::withMessages(['lines' => 'A share is a percentage above 0 and up to 100, with at most two decimals.']);
        }

        return (int) round((float) $percent * 100);
    }
}
