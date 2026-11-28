<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Logbook\AssetCheckouts;
use App\Logbook\AssetPhone;
use App\Logbook\AssetRequests;
use App\Logbook\BookingPhone;
use App\Logbook\Models\AssetAllocation;
use App\Logbook\Models\AssetCheckout;
use App\Logbook\Models\LogResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Bookings on the phone (ADR-0036 phase 5). Reads are online (the phone
 * caches the overview); writes carry the phone's key (requests, release,
 * return) or are the same when repeated (confirm, decline), so the
 * phone's outbox may resend any of them. A refusal is a 422 with the
 * reason, which the phone keeps on the action for the person to read.
 */
class BookingController extends Controller
{
    public function overview(): JsonResponse
    {
        return response()->json(BookingPhone::overview($this->user()));
    }

    public function bookable(Request $request): JsonResponse
    {
        abort_unless(AssetRequests::creates(), 403);
        $data = $request->validate(['category' => ['nullable', 'uuid'], 'from' => ['required', 'string'], 'to' => ['required', 'string']]);
        [$from, $to] = BookingPhone::period($data['from'], $data['to']);

        return response()->json(['assets' => BookingPhone::bookable($data['category'] ?? null, $from, $to)]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate(['key' => ['required', 'uuid'], 'lines' => ['required', 'array', 'max:20']]);
        $made = BookingPhone::send($request->all(), $this->user());

        return response()->json(BookingPhone::request($made->load(['lines.resource:id,code,name', 'lines.category:id,name', 'allocations.resource:id,code,name'])));
    }

    /** The booking side of an asset, for the scan screen. */
    public function asset(string $resource): JsonResponse
    {
        $found = AssetPhone::scan($resource) ?? LogResource::query()->findOrFail($resource);

        return response()->json(BookingPhone::forAsset($found, $this->user()));
    }

    public function release(Request $request, string $allocation): JsonResponse
    {
        $request->validate(['key' => ['required', 'uuid']]);
        $found = AssetAllocation::query()->findOrFail($allocation);
        AssetRequests::find($found->request_id);
        $checkout = AssetCheckouts::release($found, $request->all(), $this->user())->refresh();

        return response()->json(BookingPhone::checkout($checkout->load('resource:id,code,name'), $this->user()));
    }

    public function confirm(string $checkout): JsonResponse
    {
        $found = self::find($checkout);
        // Sent twice: the second finds it already taken by me.
        if (! ($found->status === 'out' && $found->holder_id === $this->user()->id)) {
            $found = AssetCheckouts::confirm($found, $this->user());
        }

        return response()->json(BookingPhone::checkout($found->load('resource:id,code,name'), $this->user()));
    }

    public function decline(Request $request, string $checkout): JsonResponse
    {
        $found = self::find($checkout);
        if ($found->status !== 'cancelled') {
            $found = AssetCheckouts::decline($found, $request->string('reason')->toString(), $this->user());
        }

        return response()->json(BookingPhone::checkout($found->load('resource:id,code,name'), $this->user()));
    }

    public function receive(Request $request, string $checkout): JsonResponse
    {
        $request->validate(['key' => ['required', 'uuid']]);
        $found = AssetCheckouts::receive(self::find($checkout), $request->all(), $this->user());

        return response()->json(BookingPhone::checkout($found->load('resource:id,code,name'), $this->user()));
    }

    private static function find(string $id): AssetCheckout
    {
        $found = AssetCheckout::query()->findOrFail($id);
        abort_unless($found->holder_id === auth()->id() || AssetCheckouts::manages(), 404);

        return $found;
    }
}
