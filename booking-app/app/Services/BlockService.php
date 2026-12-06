<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Exceptions\BookingConflict;
use App\Models\Booking;
use App\Models\Hall;
use App\Models\HallBlock;
use App\Models\User;
use App\Support\Audit;
use App\Support\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Hall unavailability (maintenance, cleaning, closures). A block over
 * approved bookings is refused until each one is resolved explicitly: the
 * manager lists them in $resolve to have them cancelled with the block's
 * reason (and their organizers told). Pending requests in the period are
 * left pending but cannot be approved while the block stands (trigger).
 */
final class BlockService
{
    public function __construct(private readonly Notifier $notifier) {}

    /**
     * Approved bookings a block over [from, to) would collide with.
     *
     * @return Collection<int, Booking>
     */
    public function affected(int $hallId, CarbonImmutable $from, CarbonImmutable $to, ?int $ignoreBlockId = null): Collection
    {
        return Booking::query()->with('organizer')->where('hall_id', $hallId)
            ->where('status', BookingStatus::Approved->value)
            ->overlapping($from, $to)->orderBy('starts_at')->get();
    }

    /**
     * @param  array{hall_id: int, reason: string, title: string, notes?: string|null, starts_at: CarbonImmutable, ends_at: CarbonImmutable}  $data
     * @param  list<int>  $resolve  approved bookings to cancel because of the block
     */
    public function create(User $actor, array $data, array $resolve = []): HallBlock
    {
        try {
            return DB::transaction(function () use ($actor, $data, $resolve) {
                $hall = Hall::query()->whereKey($data['hall_id'])->lockForUpdate()->firstOrFail();
                $affected = $this->affected($hall->id, $data['starts_at'], $data['ends_at']);

                $unresolved = $affected->reject(fn (Booking $b) => in_array($b->id, $resolve, true));
                if ($unresolved->isNotEmpty()) {
                    throw new BookingConflict(array_values($unresolved->map(fn (Booking $b) => [
                        'code' => 'affected',
                        'message' => "{$b->reference} “{$b->title}” ({$b->organizer->name}) is approved for ".Clock::dateTime($b->starts_at).'–'.Clock::time($b->ends_at).'. Resolve it before blocking this period.',
                    ])->all()));
                }

                $block = HallBlock::query()->create([
                    ...collect($data)->only(['hall_id', 'reason', 'title', 'notes'])->all(),
                    'starts_at' => $data['starts_at'],
                    'ends_at' => $data['ends_at'],
                    'created_by' => $actor->id,
                ]);

                Audit::record('block.created', $block, null, $this->snapshot($block, $hall), $hall->name.': '.$block->title);

                return $block;
            });
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23P01') {
                throw BookingConflict::raced();
            }
            throw $e;
        }
    }

    /**
     * Cancels the approved bookings the manager chose to resolve, then
     * writes the block, in one transaction.
     *
     * @param  array{hall_id: int, reason: string, title: string, notes?: string|null, starts_at: CarbonImmutable, ends_at: CarbonImmutable}  $data
     * @param  list<int>  $resolve
     */
    public function createResolving(User $actor, array $data, array $resolve, BookingService $bookings): HallBlock
    {
        return DB::transaction(function () use ($actor, $data, $resolve, $bookings) {
            Hall::query()->whereKey($data['hall_id'])->lockForUpdate()->firstOrFail();
            $affected = $this->affected((int) $data['hall_id'], $data['starts_at'], $data['ends_at'])
                ->filter(fn (Booking $b) => in_array($b->id, $resolve, true));

            foreach ($affected as $booking) {
                $bookings->cancel($actor, $booking, 'Hall unavailable: '.$data['title']);
            }

            $block = $this->create($actor, $data, $resolve);

            // Pending requests in the period stay pending (they cannot be
            // approved while the block stands); their organizers are told.
            Booking::query()->where('hall_id', $data['hall_id'])->where('status', BookingStatus::Pending->value)
                ->overlapping($data['starts_at'], $data['ends_at'])->get()
                ->each(fn (Booking $b) => $this->notifier->booking('closure', $b, $actor, $data['title']));

            return $block;
        });
    }

    public function lift(User $actor, HallBlock $block): void
    {
        DB::transaction(function () use ($actor, $block) {
            $block = HallBlock::query()->lockForUpdate()->findOrFail($block->id);
            if ($block->cancelled_at !== null) {
                return;
            }
            $block->forceFill(['cancelled_at' => now(), 'cancelled_by' => $actor->id])->save();
            Audit::record('block.lifted', $block, ['cancelled_at' => null], ['cancelled_at' => Clock::iso($block->cancelled_at)], $block->hall->name.': '.$block->title);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(HallBlock $block, Hall $hall): array
    {
        return [
            'hall' => $hall->name,
            'reason' => $block->reason->value,
            'title' => $block->title,
            'starts_at' => Clock::iso($block->starts_at),
            'ends_at' => Clock::iso($block->ends_at),
        ];
    }
}
