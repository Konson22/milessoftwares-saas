<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Exceptions\BookingConflict;
use App\Models\Booking;
use App\Models\Resource;
use App\Models\ResourceBlock;
use App\Models\User;
use App\Support\Audit;
use App\Support\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * \App\Models\Resource unavailability (maintenance, repair, closure). A block that would
 * take units approved bookings need is refused until the manager resolves
 * them explicitly: the bookings listed in $resolve are cancelled with the
 * block's reason (and their organizers told). Pending requests in the
 * period stay pending; they cannot be approved while the block stands.
 */
final class BlockService
{
    public function __construct(
        private readonly Availability $availability,
        private readonly Notifier $notifier,
    ) {}

    /**
     * Approved bookings of the resource during [from, to): the ones a block
     * collides with (for a pooled resource: when the units left are not
     * enough for them).
     *
     * @return Collection<int, Booking>
     */
    public function affected(Resource $resource, ?int $units, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $overlapping = Booking::query()->with('organizer', 'lines.resource')
            ->where('status', BookingStatus::Approved->value)
            ->whereHas('lines', fn ($q) => $q->where('resource_id', $resource->id)->overlapping($from, $to))
            ->orderBy('starts_at')->get();

        if (! $resource->isPooled() || $overlapping->isEmpty()) {
            return $overlapping;
        }

        $taken = $units === null ? $resource->quantity : min($units, $resource->quantity);

        return $taken <= $this->availability->freeUnits($resource, $from, $to) ? new Collection : $overlapping;
    }

    /**
     * @param  array{resource_id: int, quantity: int|null, reason: string, title: string, notes?: string|null, starts_at: CarbonImmutable, ends_at: CarbonImmutable}  $data
     * @param  list<int>  $resolve  approved bookings to cancel because of the block
     */
    public function create(User $actor, array $data, array $resolve = [], ?BookingService $bookings = null): ResourceBlock
    {
        try {
            return DB::transaction(function () use ($actor, $data, $resolve, $bookings) {
                $resource = Resource::query()->whereKey($data['resource_id'])->lockForUpdate()->firstOrFail();
                $units = $resource->isPooled() ? $data['quantity'] : null;

                if ($resolve !== [] && $bookings !== null) {
                    $chosen = $this->affected($resource, $units, $data['starts_at'], $data['ends_at'])
                        ->filter(fn (Booking $b) => in_array($b->id, $resolve, true));
                    foreach ($chosen as $booking) {
                        $bookings->cancel($actor, $booking, 'Unavailable: '.$data['title']);
                    }
                }

                $unresolved = $this->affected($resource, $units, $data['starts_at'], $data['ends_at']);
                if ($unresolved->isNotEmpty()) {
                    throw new BookingConflict(array_values($unresolved->map(fn (Booking $b) => [
                        'code' => 'affected',
                        'message' => "{$b->reference} “{$b->title}” ({$b->organizer->name}) is approved for ".Clock::dateTime($b->starts_at).'–'.Clock::dateTime($b->ends_at).'. Resolve it before blocking this period.',
                    ])->all()));
                }

                $block = ResourceBlock::query()->create([
                    'resource_id' => $resource->id,
                    'quantity' => $units,
                    'reason' => $data['reason'],
                    'title' => $data['title'],
                    'notes' => $data['notes'] ?? null,
                    'starts_at' => $data['starts_at'],
                    'ends_at' => $data['ends_at'],
                    'created_by' => $actor->id,
                ]);

                Audit::record('block.created', $block, null, $this->snapshot($block, $resource), $resource->name.': '.$block->title);

                // Pending requests in the period are told (they cannot be
                // approved while the block stands).
                Booking::query()->where('status', BookingStatus::Pending->value)
                    ->whereHas('lines', fn ($q) => $q->where('resource_id', $resource->id)->overlapping($data['starts_at'], $data['ends_at']))
                    ->get()
                    ->each(fn (Booking $b) => $this->notifier->booking('closure', $b, $actor, $data['title']));

                return $block;
            });
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23P01') {
                throw BookingConflict::raced();
            }
            throw $e;
        }
    }

    public function lift(User $actor, ResourceBlock $block): void
    {
        DB::transaction(function () use ($actor, $block) {
            $block = ResourceBlock::query()->with('resource')->lockForUpdate()->findOrFail($block->id);
            if ($block->cancelled_at !== null) {
                return;
            }
            $block->forceFill(['cancelled_at' => now(), 'cancelled_by' => $actor->id])->save();
            Audit::record('block.lifted', $block, ['cancelled_at' => null], ['cancelled_at' => Clock::iso($block->cancelled_at)], $block->resource->name.': '.$block->title);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(ResourceBlock $block, Resource $resource): array
    {
        return [
            'resource' => $resource->name,
            'units' => $block->quantity,
            'reason' => $block->reason->value,
            'title' => $block->title,
            'starts_at' => Clock::iso($block->starts_at),
            'ends_at' => Clock::iso($block->ends_at),
        ];
    }
}
