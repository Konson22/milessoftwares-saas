<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Logbook\AssetPhone;
use App\Logbook\Models\AssetTransfer;
use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\Verification;
use App\Logbook\Models\VerificationItem;
use App\Logbook\Transfers;
use App\Logbook\Verifications;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Assets on the phone (ADR-0034 phase 4). Reads are online; the field
 * writes carry the phone's key (issues, maintenance requests) or are the
 * same when repeated (receiving a transfer already received by me,
 * checking a count item), so the phone's outbox may resend any of them.
 * A request the state no longer allows answers 409 with a code.
 */
class AssetController extends Controller
{
    public function mine(): JsonResponse
    {
        return response()->json(['assets' => AssetPhone::mine($this->user()), 'verifications' => AssetPhone::verifications()]);
    }

    /** What a scanned label (or a typed code) opens; 404 when it is not an asset here. */
    public function scan(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:255']]);
        $resource = AssetPhone::scan($data['code']);
        if ($resource === null) {
            return response()->json(['code' => 'not_found', 'message' => 'No asset of this workspace has this label or code.'], 404);
        }

        return response()->json(AssetPhone::detail($resource, $this->user()));
    }

    public function show(string $resource): JsonResponse
    {
        return response()->json(AssetPhone::detail(LogResource::query()->findOrFail($resource), $this->user()));
    }

    public function reportIssue(Request $request, string $resource): JsonResponse
    {
        $data = $request->validate([
            'key' => ['required', 'uuid'], 'title' => ['required', 'string', 'max:160'], 'description' => ['nullable', 'string', 'max:2000'],
            'severity' => ['nullable', Rule::in(LogException::SEVERITIES)], 'category' => ['nullable', Rule::in(array_keys(LogException::CATEGORIES))],
            'restriction' => ['nullable', Rule::in(array_keys(LogException::RESTRICTIONS))],
        ]);
        $issue = AssetPhone::reportIssue(LogResource::query()->findOrFail($resource), $data, $this->user());

        return response()->json(['id' => $issue->id, 'reference' => $issue->reference, 'status' => $issue->status]);
    }

    public function requestMaintenance(Request $request, string $resource): JsonResponse
    {
        $data = $request->validate([
            'key' => ['required', 'uuid'], 'title' => ['required', 'string', 'max:160'], 'description' => ['nullable', 'string', 'max:2000'],
            'priority' => ['nullable', Rule::in(array_keys(Maintenance::PRIORITIES))],
        ]);
        $record = AssetPhone::requestMaintenance(LogResource::query()->findOrFail($resource), $data, $this->user());

        return response()->json(['id' => $record->id, 'reference' => $record->reference, 'status' => $record->status]);
    }

    public function receiveTransfer(Request $request, string $transfer): JsonResponse
    {
        $data = $request->validate(['condition' => ['nullable', Rule::in(array_keys(LogResource::CONDITIONS))], 'note' => ['nullable', 'string', 'max:2000']]);
        $row = Transfers::find($transfer);
        if ($row->status === 'completed' && $row->received_by === $this->user()->id) {
            return response()->json(self::transfer($row));
        }
        if (! Transfers::receivable($row)) {
            return response()->json(['code' => 'not_open', 'message' => 'This transfer is '.mb_strtolower(AssetTransfer::STATUSES[$row->status] ?? $row->status).'.', 'transfer' => self::transfer($row)], 409);
        }
        try {
            $row = Transfers::receive($row, $this->user(), $data['condition'] ?? null, $data['note'] ?? null);
        } catch (ValidationException $e) {
            $errors = $e->errors();
            if (! isset($errors['received_condition'])) {
                return response()->json(['code' => 'not_yet', 'message' => (string) (array_values($errors)[0][0] ?? $e->getMessage()), 'transfer' => self::transfer($row->fresh() ?? $row)], 409);
            }
            throw $e;
        }

        return response()->json(self::transfer($row));
    }

    public function verifications(): JsonResponse
    {
        abort_unless(Verifications::verifies(), 403);

        return response()->json(['verifications' => AssetPhone::verifications()]);
    }

    public function verification(string $verification): JsonResponse
    {
        abort_unless(Verifications::verifies(), 403);

        return response()->json(self::session(Verifications::visible()->findOrFail($verification)));
    }

    public function checkItem(Request $request, string $verification, string $item): JsonResponse
    {
        abort_unless(Verifications::verifies(), 403);
        $session = Verifications::visible()->findOrFail($verification);
        $row = VerificationItem::query()->where('verification_id', $session->id)->findOrFail($item);
        $data = $request->validate([
            'result' => ['required', Rule::in(array_keys(Verification::RESULTS))], 'condition' => ['nullable', Rule::in(array_keys(LogResource::CONDITIONS))],
            'seen_location_id' => ['nullable', 'uuid'], 'note' => ['nullable', 'string', 'max:500'],
        ]);
        if ($session->status !== 'open') {
            return response()->json(['code' => 'closed', 'message' => 'This count is closed.'], 409);
        }
        Verifications::check($session, $row, $data, $this->user());

        return response()->json(self::session($session));
    }

    public function addFound(Request $request, string $verification): JsonResponse
    {
        abort_unless(Verifications::verifies(), 403);
        $session = Verifications::visible()->findOrFail($verification);
        $data = $request->validate(['code' => ['required', 'string', 'max:255']]);
        if ($session->status !== 'open') {
            return response()->json(['code' => 'closed', 'message' => 'This count is closed.'], 409);
        }
        $resource = AssetPhone::scan($data['code']);
        if ($resource === null) {
            throw ValidationException::withMessages(['code' => 'No asset of this workspace has this label or code.']);
        }
        $existing = VerificationItem::query()->where('verification_id', $session->id)->where('resource_id', $resource->id)->first();
        if ($existing !== null && $existing->result === null) {
            // Expected here and now scanned: found.
            Verifications::check($session, $existing, ['result' => 'found', 'condition' => $resource->condition], $this->user());
        } elseif ($existing === null) {
            Verifications::addFound($session, $resource->code, $this->user());
        }

        return response()->json(self::session($session));
    }

    /** @return array<string, mixed> */
    private static function transfer(AssetTransfer $t): array
    {
        return ['id' => $t->id, 'reference' => $t->reference, 'status' => $t->status, 'statusLabel' => AssetTransfer::STATUSES[$t->status] ?? $t->status];
    }

    /** @return array<string, mixed> */
    private static function session(Verification $v): array
    {
        $items = VerificationItem::query()->where('verification_id', $v->id)->with('resource:id,code,name,condition')->get();

        return [
            'id' => $v->id, 'reference' => $v->reference, 'title' => $v->title, 'status' => $v->status,
            'results' => Verification::RESULTS,
            'items' => $items->sortBy(fn (VerificationItem $i) => [$i->result !== null, $i->resource->code])->values()
                ->map(fn (VerificationItem $i) => [
                    'id' => $i->id, 'resourceId' => $i->resource_id, 'label' => $i->resource->label(), 'expected' => (bool) $i->expected,
                    'result' => $i->result, 'condition' => $i->condition, 'note' => $i->note,
                ])->all(),
        ];
    }
}
