<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppSubmission;
use App\Models\Customer;
use App\Models\ExchangeRate;
use App\Models\PaymentMethod;
use App\Models\Station;
use App\Models\User;
use App\Petrol\Currencies;
use App\Petrol\LateSale;
use App\Petrol\OfflineInbox;
use App\Petrol\OfflineRecords;
use App\Support\CurrentBranch;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Miles\PlatformClient\Access\CurrentAccess;

/**
 * Applies a device submission once. A repeated id returns the first result.
 * A refused submission is 422: it is not applied, and it is recorded in
 * offline_rejections so the station knows about it even if the phone lets
 * it go. Every call also tells the station how many items the phone holds.
 */
class OutboxController extends Controller
{
    public function kit(Request $request, OfflineRecords $records): JsonResponse
    {
        $branchId = app(CurrentBranch::class)->id();
        if ($request->user() instanceof User) {
            $records->seen($request, $request->user(), $branchId);
        }

        return response()->json([
            'branch_id' => $branchId,
            'currency' => Money::currency(),
            'currencies' => app(Currencies::class)->accepted($branchId),
            'rates' => ExchangeRate::query()->where('branch_id', $branchId)->whereNull('effective_to')->get(['base_currency', 'quote_currency', 'rate_minor', 'effective_from']),
            'methods' => PaymentMethod::query()->where('branch_id', $branchId)->where('active', true)->get(['id', 'name', 'kind']),
            'customers' => Customer::query()->where('active', true)->get(['id', 'name']),
        ]);
    }

    public function store(Request $request, OfflineInbox $inbox, OfflineRecords $records): JsonResponse
    {
        $validated = $request->validate([
            'id' => ['required', 'uuid'],
            'kind' => ['required', Rule::in(['sale.record', 'cash.collect', 'expense.record', 'fuel.receive', 'shift.open', 'cash.remit'])],
            'payload' => ['required', 'array'],
        ]);

        $member = $request->user();
        abort_unless($member instanceof User, 401);
        $branchId = app(CurrentBranch::class)->id();
        $records->seen($request, $member, $branchId);

        $existing = AppSubmission::query()->whereKey($validated['id'])->first();
        if ($existing !== null) {
            return $this->replay($existing, $member, $branchId, $validated['kind']);
        }

        $access = app(CurrentAccess::class);
        $permission = $inbox->permission($validated['kind']);
        if ($permission === null || ! ($access->get()?->allowsIn($permission, branchId: $branchId) ?? false)) {
            $records->refused($request, $validated['id'], $validated['kind'], $validated['payload'], 'Not permitted for this person at this station.', $member, $branchId);
            abort(403);
        }

        $station = Station::query()->where('branch_id', $branchId)->where('active', true)->first();
        abort_if($station === null, 404);

        $payload = $validated['payload'];
        $payload['_device_id'] = $request->header('X-Device-Id');
        $payload['_device_time'] = $request->header('X-Device-Time');
        try {
            $result = $inbox->apply($validated['kind'], $validated['id'], $payload, $station, $member, $branchId);
        } catch (ValidationException $refused) {
            $records->refused(
                $request,
                $validated['id'],
                $validated['kind'],
                $validated['payload'],
                (string) collect($refused->errors())->flatten()->first(),
                $member,
                $branchId,
                $refused instanceof LateSale ? $refused->occurredAt : null,
            );

            throw $refused;
        }
        $records->applied($validated['id']);

        try {
            AppSubmission::query()->create([
                'id' => $validated['id'],
                'branch_id' => $branchId,
                'user_id' => $member->id,
                'kind' => $validated['kind'],
                'result' => $result,
            ]);
        } catch (UniqueConstraintViolationException) {
            $stored = AppSubmission::query()->whereKey($validated['id'])->firstOrFail();

            return $this->replay($stored, $member, $branchId, $validated['kind']);
        }

        return response()->json($result);
    }

    /**
     * The phone lets a queued item go. It must tell the station first: the
     * item stays on record, visible to managers.
     */
    public function dismiss(Request $request, string $id, OfflineRecords $records): JsonResponse
    {
        $validated = $request->validate([
            'kind' => ['required', Rule::in(['sale.record', 'cash.collect', 'expense.record', 'fuel.receive', 'shift.open', 'cash.remit'])],
            'payload' => ['required', 'array'],
            'reason' => ['required', 'string', 'max:250'],
        ]);
        abort_unless(Str::isUuid($id), 404);
        $member = $request->user();
        abort_unless($member instanceof User, 401);
        $branchId = app(CurrentBranch::class)->id();
        if (AppSubmission::query()->whereKey($id)->exists()) {
            return response()->json(['status' => 'applied']);
        }
        $rejection = $records->dismissed($request, $id, $validated['kind'], $validated['payload'], $validated['reason'], $member, $branchId);

        return response()->json(['status' => $rejection->status]);
    }

    /**
     * Only the device session that made a submission gets its result back.
     */
    private function replay(AppSubmission $submission, User $member, string $branchId, string $kind): JsonResponse
    {
        abort_unless(
            $submission->user_id === $member->id && $submission->branch_id === $branchId && $submission->kind === $kind,
            409,
            'This submission id was already used for something else.',
        );

        return response()->json($submission->result);
    }
}
