<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\MeterEvent;
use App\Logbook\Models\RentalAgreement;
use App\Logbook\Models\RentalItem;
use App\Logbook\RentalHandovers;
use App\Logbook\Rentals;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Rentals on the phone (ADR-0035 §9, R3): today's handovers and returns,
 * and recording them. Every write carries a client key, so a resend after
 * a lost reply changes nothing and returns the same result. A request that
 * no longer fits (someone else already recorded it, the agreement moved
 * on) gets 409 with the current state, never a silent overwrite.
 * Operational only: no amounts.
 */
class RentalController extends Controller
{
    /** Agreements with a handover or return to do: reserved and starting by tonight, or on hire. */
    public function today(): JsonResponse
    {
        abort_unless(RentalHandovers::hands(), 403);
        $now = CarbonImmutable::now();
        $tonight = $now->setTimezone(Workspace::current()->timezone ?? 'UTC')->endOfDay()->utc();
        $agreements = Rentals::visible()->with(['party:id,name', 'items.resource:id,code,name,condition,operational_status'])
            ->where(fn ($q) => $q->where('status', 'active')
                ->orWhere(fn ($r) => $r->where('status', 'reserved')->where('starts_at', '<=', $tonight)->where('ends_at', '>', $now)))
            ->orderBy('ends_at')->limit(100)->get();

        return response()->json(['data' => $agreements->map(fn (RentalAgreement $a) => self::agreement($a, $now))->values()->all()]);
    }

    public function show(string $rental): JsonResponse
    {
        abort_unless(RentalHandovers::hands(), 403);

        return response()->json(self::agreement(Rentals::find($rental)->load(['party:id,name', 'items.resource']), CarbonImmutable::now()));
    }

    public function handover(Request $request, string $rental, string $item): JsonResponse
    {
        $data = $request->validate([
            'key' => ['required', 'uuid'], 'handed_over_at' => ['nullable', 'date'], 'reading_measure' => ['nullable', Rule::in(MeterEvent::MEASURES)],
            'opening_reading' => ['nullable', 'numeric', 'min:0', 'max:99999999'], 'condition' => ['required', Rule::in(array_keys(LogResource::CONDITIONS))],
            'note' => ['nullable', 'string', 'max:2000'], 'entry_id' => ['nullable', 'uuid'],
        ]);
        $data['handed_over_at'] = self::localTime($data['handed_over_at'] ?? null);

        return $this->write($rental, $item, fn (RentalAgreement $a, RentalItem $i) => RentalHandovers::handover($a, $i, $data, $this->user()));
    }

    public function receive(Request $request, string $rental, string $item): JsonResponse
    {
        $data = $request->validate([
            'key' => ['required', 'uuid'], 'returned_at' => ['nullable', 'date'], 'closing_reading' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'condition' => ['required', Rule::in(array_keys(LogResource::CONDITIONS))], 'note' => ['nullable', 'string', 'max:2000'], 'entry_id' => ['nullable', 'uuid'],
            'damage' => ['nullable', 'array'], 'damage.title' => ['nullable', 'string', 'max:160'], 'damage.description' => ['nullable', 'string', 'max:2000'],
            'damage.severity' => ['nullable', Rule::in(LogException::SEVERITIES)], 'damage.restriction' => ['nullable', Rule::in(array_keys(LogException::RESTRICTIONS))],
        ]);
        $data['returned_at'] = self::localTime($data['returned_at'] ?? null);

        return $this->write($rental, $item, fn (RentalAgreement $a, RentalItem $i) => RentalHandovers::receive($a, $i, $data, $this->user()));
    }

    /** @param  callable(RentalAgreement, RentalItem): RentalItem  $record */
    private function write(string $rental, string $item, callable $record): JsonResponse
    {
        $agreement = Rentals::find($rental);
        $row = RentalItem::query()->where('agreement_id', $agreement->id)->findOrFail($item);
        try {
            $record($agreement, $row);
        } catch (ValidationException $e) {
            $errors = $e->errors();
            if (isset($errors['agreement']) || isset($errors['item'])) {
                $fresh = $agreement->fresh(['party:id,name', 'items.resource']) ?? $agreement;

                return response()->json([
                    'code' => 'conflict', 'message' => ($errors['item'] ?? $errors['agreement'])[0],
                    'agreement' => self::agreement($fresh, CarbonImmutable::now()),
                ], 409);
            }
            throw $e;
        }

        $fresh = $agreement->fresh(['party:id,name', 'items.resource']) ?? $agreement;

        return response()->json(self::agreement($fresh, CarbonImmutable::now()));
    }

    /** The phone sends an ISO time; the service takes local "Y-m-d H:i". */
    private static function localTime(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return CarbonImmutable::parse($value)->setTimezone(Workspace::current()->timezone ?? 'UTC')->format('Y-m-d H:i');
    }

    /** @return array<string, mixed> */
    private static function agreement(RentalAgreement $a, CarbonImmutable $now): array
    {
        return [
            'id' => $a->id, 'reference' => $a->reference, 'direction' => $a->direction, 'status' => $a->status,
            'party' => $a->party->name, 'startsAt' => $a->starts_at->toIso8601String(), 'endsAt' => $a->ends_at->toIso8601String(),
            'overdue' => $a->overdue($now), 'revision' => $a->revision,
            'items' => $a->items->map(fn (RentalItem $i) => [
                'id' => $i->id, 'resourceId' => $i->log_resource_id, 'label' => $i->resource->label(),
                'condition' => $i->resource->condition, 'operationalStatus' => $i->resource->operational_status,
                'measure' => $i->reading_measure, 'openingReading' => $i->opening_reading, 'closingReading' => $i->closing_reading,
                'handedOverAt' => $i->handed_over_at?->toIso8601String(), 'returnedAt' => $i->returned_at?->toIso8601String(),
                'verified' => $i->verified_at !== null,
                'next' => $i->handed_over_at === null ? 'handover' : ($i->returned_at === null && $a->status === 'active' ? 'return' : null),
            ])->values()->all(),
        ];
    }
}
