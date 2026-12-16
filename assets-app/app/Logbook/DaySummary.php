<?php

namespace App\Logbook;

use App\Logbook\Models\Entry;
use App\Logbook\Models\LogException;
use App\Logbook\Models\LogSheetVersion;
use App\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Brief §45 D: a daily report on an asset (a driver's daily vehicle
 * report) reads that day's trips and fuel from the records already made
 * for the asset and keeps them as a snapshot on the report
 * (calculation.day). Nothing is copied into new trip or fuel records: the
 * report only names them by reference.
 */
final class DaySummary
{
    /** Trips and other activity records named on one report, at most. */
    public const LIMIT = 30;

    /**
     * The asset's day around a moment, in the workspace's time zone,
     * leaving out the report itself.
     *
     * @return array{date: string, trips: int, km: float|null, hours: float|null, odometer_start: float|null, odometer_end: float|null, refill_l: float|null, estimated_l: float|null, records: list<array{id: string, reference: string|null, sheet: string, quantity: float|null, unit: string|null, started_at: string|null}>, open_issues: list<array{id: string, reference: string, title: string, severity: string, restricts: bool}>, computed_at: string}
     */
    public static function for(string $resourceId, CarbonImmutable $at, ?string $exceptId = null): array
    {
        $tz = Workspace::current()->timezone ?? 'UTC';
        $local = $at->setTimezone($tz);
        $from = $local->startOfDay()->utc();
        $to = $local->endOfDay()->utc();

        $entries = Entry::query()->with('sheet:id,code')
            ->where('status', '!=', 'draft')
            ->where(fn ($q) => $q->where('meter_resource_id', $resourceId)->orWhere('resource_id', $resourceId))
            ->whereNotNull('calculation')
            ->whereBetween('activity_started_at', [$from, $to])
            ->when($exceptId !== null, fn ($q) => $q->whereKeyNot($exceptId))
            ->orderBy('activity_started_at')
            ->limit(self::LIMIT)
            ->get();

        $km = $hours = $refill = $estimated = null;
        $odometerStart = $odometerEnd = null;
        $records = [];
        $trips = 0;
        foreach ($entries as $entry) {
            $c = $entry->calculation;
            if (! is_array($c) || ($c['resource_id'] ?? null) !== $resourceId || ! is_numeric($c['quantity'] ?? null)) {
                continue;
            }
            $quantity = (float) $c['quantity'];
            if (($c['unit'] ?? null) === 'km') {
                $trips++;
                $km = ($km ?? 0.0) + $quantity;
                if ($entry->meter_measure === 'odometer') {
                    $odometerStart ??= $entry->meter_start !== null ? (float) $entry->meter_start : null;
                    $odometerEnd = $entry->meter_end !== null ? (float) $entry->meter_end : $odometerEnd;
                }
            } else {
                $hours = ($hours ?? 0.0) + $quantity;
            }
            if (is_numeric($c['refill_l'] ?? null)) {
                $refill = ($refill ?? 0.0) + (float) $c['refill_l'];
            }
            if (is_numeric($c['estimated_l'] ?? null)) {
                $estimated = ($estimated ?? 0.0) + (float) $c['estimated_l'];
            }
            $records[] = [
                'id' => $entry->id,
                'reference' => $entry->reference,
                'sheet' => $entry->sheet->code,
                'quantity' => $quantity,
                'unit' => is_string($c['unit'] ?? null) ? $c['unit'] : null,
                'started_at' => $entry->activity_started_at?->toIso8601String(),
            ];
        }

        $issues = array_values(LogException::query()->where('resource_id', $resourceId)->whereIn('status', LogException::OPEN)
            ->orderByDesc('created_at')->limit(10)->get()
            ->map(fn (LogException $e) => ['id' => $e->id, 'reference' => $e->reference, 'title' => $e->title, 'severity' => $e->severity, 'restricts' => $e->restricts()])
            ->all());

        $round = fn (?float $v, int $d = 1) => $v === null ? null : round($v, $d);

        return [
            'date' => $local->toDateString(),
            'trips' => $trips,
            'km' => $round($km),
            'hours' => $round($hours, 2),
            'odometer_start' => $odometerStart,
            'odometer_end' => $odometerEnd,
            'refill_l' => $round($refill, 2),
            'estimated_l' => $round($estimated, 2),
            'records' => $records,
            'open_issues' => $issues,
            'computed_at' => now()->toIso8601String(),
        ];
    }

    /** Whether the version's sheet keeps a day summary on its entries. */
    public static function enabled(?LogSheetVersion $version): bool
    {
        return data_get($version?->recording, 'day_summary') === true && Recording::subjectField($version) !== null;
    }
}
