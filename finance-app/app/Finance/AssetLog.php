<?php

namespace App\Finance;

use App\Models\AssetEvent;
use App\Models\FixedAsset;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The maintenance and physical verification log of a fixed asset (RFQ 5.10.14, 5.10.15).
 * Entries are added and never changed or removed; a wrong one is answered by a new entry.
 * It posts nothing: money spent on repairs goes through bills and journals as usual, the cost
 * here is for the record. A disposed asset takes no new entries.
 */
class AssetLog
{
    public function __construct(private readonly Audit $audit) {}

    /**
     * @param  array{kind: string, event_on: CarbonImmutable, summary: string, by_whom?: string|null, cost_minor?: int|null, next_due_on?: CarbonImmutable|null, outcome?: string|null, found_location?: string|null}  $data
     *
     * @throws ValidationException
     */
    public function record(FixedAsset $asset, array $data, User $by): AssetEvent
    {
        return DB::transaction(function () use ($asset, $data, $by) {
            $locked = FixedAsset::query()->whereKey($asset->id)->lockForUpdate()->firstOrFail();
            if ($locked->disposed()) {
                throw ValidationException::withMessages(['summary' => "Asset {$locked->number} is disposed of."]);
            }
            if ($data['kind'] === AssetEvent::VERIFICATION && ($data['outcome'] ?? null) === null) {
                throw ValidationException::withMessages(['outcome' => 'Say what the verification found.']);
            }
            if ($data['kind'] === AssetEvent::MAINTENANCE && ($data['next_due_on'] ?? null) !== null && $data['next_due_on']->lte($data['event_on'])) {
                throw ValidationException::withMessages(['next_due_on' => 'The next service falls after this one.']);
            }

            $event = $locked->events()->create([
                'kind' => $data['kind'],
                'event_on' => $data['event_on'],
                'summary' => trim($data['summary']),
                'by_whom' => $data['by_whom'] ?? null,
                'cost_minor' => $data['kind'] === AssetEvent::MAINTENANCE ? ($data['cost_minor'] ?? null) : null,
                'next_due_on' => $data['kind'] === AssetEvent::MAINTENANCE ? ($data['next_due_on'] ?? null) : null,
                'outcome' => $data['kind'] === AssetEvent::VERIFICATION ? $data['outcome'] : null,
                'found_location' => $data['kind'] === AssetEvent::VERIFICATION ? ($data['found_location'] ?? null) : null,
                'created_by' => $by->id,
            ]);
            $this->audit->record("fixed_asset.{$event->kind}_logged", $locked, null, [
                'on' => $event->event_on->toDateString(), 'summary' => $event->summary, 'outcome' => $event->outcome,
                'cost_minor' => $event->cost_minor, 'next_due_on' => $event->next_due_on?->toDateString(),
            ], $by);

            return $event;
        });
    }
}
