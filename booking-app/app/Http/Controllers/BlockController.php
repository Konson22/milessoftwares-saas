<?php

namespace App\Http\Controllers;

use App\Enums\BlockReason;
use App\Models\Booking;
use App\Models\Hall;
use App\Models\HallBlock;
use App\Models\User;
use App\Services\BlockService;
use App\Services\BookingService;
use App\Support\Clock;
use App\Support\Present;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BlockController extends Controller
{
    public function __construct(private readonly BlockService $blocks) {}

    /** The approved bookings a block would collide with, before saving it. */
    public function check(Request $request, Hall $hall): JsonResponse
    {
        Gate::authorize('block', $hall);
        $data = $this->validated($request, $hall);
        /** @var User $user */
        $user = $request->user();

        $affected = $this->blocks->affected($hall->id, $data['starts_at'], $data['ends_at']);
        $pending = Booking::query()->where('hall_id', $hall->id)->where('status', 'pending')
            ->overlapping($data['starts_at'], $data['ends_at'])->count();

        return response()->json([
            'affected' => $affected->load('hall', 'department')->map(fn (Booking $b) => Present::booking($b, $user)),
            'pending' => $pending,
        ]);
    }

    public function store(Request $request, Hall $hall, BookingService $bookings): RedirectResponse
    {
        Gate::authorize('block', $hall);
        $data = $this->validated($request, $hall);
        $resolve = array_values(array_map('intval', (array) $request->input('resolve', [])));
        /** @var User $user */
        $user = $request->user();

        $resolve === []
            ? $this->blocks->create($user, $data)
            : $this->blocks->createResolving($user, $data, $resolve, $bookings);

        $message = "{$hall->name} blocked from ".Clock::dateTime($data['starts_at']).' to '.Clock::dateTime($data['ends_at']).'.';
        if ($resolve !== []) {
            $message .= ' '.count($resolve).' affected booking(s) were cancelled and their organizers notified.';
        }

        return back()->with('success', $message);
    }

    public function lift(Request $request, HallBlock $block): RedirectResponse
    {
        Gate::authorize('block', $block->hall);
        /** @var User $user */
        $user = $request->user();
        $this->blocks->lift($user, $block);

        return back()->with('success', 'Block lifted. The hall can be booked for that period again.');
    }

    /**
     * @return array{hall_id: int, reason: string, title: string, notes: string|null, starts_at: CarbonImmutable, ends_at: CarbonImmutable}
     */
    private function validated(Request $request, Hall $hall): array
    {
        $v = $request->validate([
            'reason' => ['required', Rule::enum(BlockReason::class)],
            'title' => ['required', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'end_time' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'resolve' => ['nullable', 'array'],
            'resolve.*' => ['integer'],
        ]);

        $startsAt = Clock::at($v['start_date'], $v['start_time']);
        $endsAt = Clock::at($v['end_date'], $v['end_time']);
        if ($endsAt->lessThanOrEqualTo($startsAt)) {
            throw ValidationException::withMessages(['end_time' => 'The block must end after it starts.']);
        }

        return [
            'hall_id' => $hall->id,
            'reason' => $v['reason'],
            'title' => $v['title'],
            'notes' => $v['notes'] ?? null,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ];
    }
}
