<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\WorksInBranch;
use App\Models\Attendant;
use App\Models\AttendantHandover;
use App\Models\AttendantStation;
use App\Models\Nozzle;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\ShiftBreak;
use App\Models\ShiftException;
use App\Models\User;
use App\Petrol\Accountability;
use App\Petrol\MeterEstimate;
use App\Petrol\Permissions;
use App\Petrol\ShiftExceptions;
use App\Support\Money;
use App\Support\Volume;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class HandoverController extends Controller
{
    use WorksInBranch;

    public function __construct(private readonly MeterEstimate $estimate) {}

    public function index(): Response
    {
        abort_unless($this->canHere(Permissions::ASSIGNMENTS_VIEW) || $this->canHere(Permissions::HANDOVERS_INITIATE) || $this->canHere(Permissions::SHIFTS_VIEW), 403);
        $branchId = $this->branchId();
        $shift = Shift::query()->where('branch_id', $branchId)->where('status', Shift::OPEN)->first();
        $assignments = $shift === null ? collect() : ShiftAssignment::query()->with(['attendant', 'nozzle.pump'])->where('shift_id', $shift->id)->orderBy('started_at')->get();

        return Inertia::render('handovers/index', [
            'shift' => $shift === null ? null : ['id' => $shift->id, 'number' => $shift->number],
            'assignments' => $assignments->map(fn (ShiftAssignment $row) => [
                'id' => $row->id,
                'attendant' => $row->attendant->name,
                'attendantId' => $row->attendant_id,
                'pump' => $row->nozzle->pump->code,
                'nozzle' => $row->nozzle->code,
                'status' => $row->status,
                'startedAt' => $row->started_at?->toIso8601String(),
                'endedAt' => $row->ended_at?->toIso8601String(),
                'opening' => $row->opening_milli === null ? null : Volume::toLitres($row->opening_milli),
                'closing' => $row->closing_milli === null ? null : Volume::toLitres($row->closing_milli),
                'active' => $row->isActive(),
            ]),
            'handovers' => AttendantHandover::query()->with(['nozzle', 'incomingAttendant', 'outgoing.attendant'])->where('branch_id', $branchId)->latest()->limit(30)->get()->map(fn (AttendantHandover $row) => [
                'id' => $row->id,
                'nozzle' => $row->nozzle->code,
                'status' => $row->status,
                'outgoing' => $row->outgoing?->attendant?->name,
                'incoming' => $row->incomingAttendant->name,
                'at' => $row->created_at?->toIso8601String(),
                'closing' => Volume::toLitres($row->closing_milli),
                'opening' => Volume::toLitres($row->opening_milli),
                'event' => $row->event_reason,
            ]),
            'breaks' => $this->breaks($branchId),
            'attendants' => AttendantStation::query()->where('branch_id', $branchId)->where('active', true)->with('attendant')->get()
                ->filter(fn (AttendantStation $row) => $row->attendant->active)
                ->map(fn (AttendantStation $row) => ['id' => $row->attendant->id, 'name' => $row->attendant->name])->values(),
            'canInitiate' => $this->canHere(Permissions::HANDOVERS_INITIATE),
            'canConfirm' => $this->canHere(Permissions::HANDOVERS_CONFIRM),
            'canApprove' => $this->canHere(Permissions::HANDOVERS_APPROVE),
            'canReassign' => $this->canHere(Permissions::ASSIGNMENTS_REASSIGN),
        ]);
    }

    /**
     * Recent breaks: who, on which nozzle, since when, the meter at the start.
     *
     * @return list<array<string, mixed>>
     */
    private function breaks(string $branchId): array
    {
        $rows = ShiftBreak::query()->where('branch_id', $branchId)->latest('started_at')->limit(20)->get();
        $names = Attendant::query()->whereIn('id', $rows->pluck('attendant_id')->unique())->pluck('name', 'id');
        $codes = Nozzle::query()->whereIn('id', $rows->pluck('nozzle_id')->unique())->pluck('code', 'id');

        return $rows->map(fn (ShiftBreak $row) => [
            'id' => $row->id,
            'reason' => $row->reason,
            'attendant' => $names[$row->attendant_id] ?? 'Attendant',
            'nozzle' => $codes[$row->nozzle_id] ?? '',
            'reading' => Volume::toLitres((int) $row->reading_milli),
            'started_at' => $row->started_at?->toIso8601String(),
            'ended_at' => $row->ended_at?->toIso8601String(),
            'nozzle_available' => (bool) $row->nozzle_available,
            'covered' => $row->replacement_assignment_id !== null,
        ])->values()->all();
    }

    public function store(Request $request, Accountability $accountability): RedirectResponse
    {
        abort_unless($this->canHere(Permissions::HANDOVERS_INITIATE), 403);
        $validated = $request->validate([
            'assignment_id' => ['required', 'uuid'],
            'incoming_attendant_id' => ['required', 'uuid'],
            'closing' => ['nullable', Volume::rule()],
            'opening' => ['nullable', Volume::rule()],
            'event_reason' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);
        $assignment = $this->assignment($validated['assignment_id']);
        [$closing, $opening, $estimated] = $this->readings($assignment, $validated['closing'] ?? null, $validated['opening'] ?? null);
        $accountability->requestHandover(
            $assignment,
            $validated['incoming_attendant_id'],
            $closing,
            $opening,
            $validated['event_reason'] ?? null,
            $this->member($request),
            $validated['notes'] ?? null,
        );
        $this->flagEstimate($estimated, $assignment, $request, 'handover');

        return back()->with('success', 'Handover requested. The outgoing attendant still holds their own cash.');
    }

    public function confirm(Request $request, AttendantHandover $handover, Accountability $accountability): RedirectResponse
    {
        abort_unless($this->canHere(Permissions::HANDOVERS_CONFIRM), 403);
        $this->ensureHere($handover->branch_id);
        $accountability->confirmHandover($handover, $this->member($request));

        return back()->with('success', 'Opening reading verified.');
    }

    public function approve(Request $request, AttendantHandover $handover, Accountability $accountability): RedirectResponse
    {
        abort_unless($this->canHere(Permissions::HANDOVERS_APPROVE), 403);
        $this->ensureHere($handover->branch_id);
        $accountability->approveHandover($handover, $this->member($request));

        return back()->with('success', 'Handover approved. The shift is still open.');
    }

    public function reject(Request $request, AttendantHandover $handover, Accountability $accountability): RedirectResponse
    {
        abort_unless($this->canHere(Permissions::HANDOVERS_APPROVE), 403);
        $this->ensureHere($handover->branch_id);
        $validated = $request->validate(['notes' => ['required', 'string', 'max:255']]);
        $accountability->rejectHandover($handover, $this->member($request), $validated['notes']);

        return back()->with('success', 'Handover rejected. The assignment is unchanged.');
    }

    public function reassign(Request $request, Accountability $accountability): RedirectResponse
    {
        abort_unless($this->canHere(Permissions::ASSIGNMENTS_REASSIGN), 403);
        $validated = $request->validate([
            'assignment_id' => ['required', 'uuid'],
            'incoming_attendant_id' => ['required', 'uuid'],
            'closing' => ['nullable', Volume::rule()],
            'opening' => ['nullable', Volume::rule()],
            'event_reason' => ['nullable', 'string', 'max:255'],
        ]);
        $assignment = $this->assignment($validated['assignment_id']);
        [$closing, $opening, $estimated] = $this->readings($assignment, $validated['closing'] ?? null, $validated['opening'] ?? null);
        $accountability->reassign(
            $assignment,
            $validated['incoming_attendant_id'],
            $closing,
            $opening,
            $validated['event_reason'] ?? null,
            $this->member($request),
        );
        $this->flagEstimate($estimated, $assignment, $request, 'reassignment');

        return back()->with('success', 'Attendant reassigned. Earlier sales stay with the first attendant.');
    }

    public function depart(Request $request, Accountability $accountability): RedirectResponse
    {
        abort_unless($this->canHere(Permissions::ASSIGNMENTS_REASSIGN), 403);
        $validated = $request->validate([
            'assignment_id' => ['required', 'uuid'],
            'closing' => ['nullable', Volume::rule()],
        ]);
        $assignment = $this->assignment($validated['assignment_id']);
        [$closing, , $estimated] = $this->readings($assignment, $validated['closing'] ?? null, null);
        $accountability->depart($assignment, $closing, $this->member($request));
        $this->flagEstimate($estimated, $assignment, $request, 'end of dispensing');

        return back()->with('success', 'The attendant has stopped dispensing. The station shift is still open.');
    }

    public function startBreak(Request $request, Accountability $accountability): RedirectResponse
    {
        abort_unless($this->canHere(Permissions::ASSIGNMENTS_REASSIGN), 403);
        $validated = $request->validate([
            'assignment_id' => ['required', 'uuid'],
            'reading' => ['nullable', Volume::rule()],
            'reason' => ['required', 'string', 'max:32'],
            'nozzle_available' => ['boolean'],
            'replacement_id' => ['nullable', 'uuid'],
        ]);
        $assignment = $this->assignment($validated['assignment_id']);
        [$reading, , $estimated] = $this->readings($assignment, $validated['reading'] ?? null, null);
        $accountability->startBreak(
            $assignment,
            $reading,
            $validated['reason'],
            (bool) ($validated['nozzle_available'] ?? false),
            $validated['replacement_id'] ?? null,
            $this->member($request),
        );
        $this->flagEstimate($estimated, $assignment, $request, 'break');

        return back()->with('success', 'Break started. Fuel during the gap is not given to the absent attendant.');
    }

    public function endBreak(Request $request, ShiftBreak $shiftBreak, Accountability $accountability): RedirectResponse
    {
        abort_unless($this->canHere(Permissions::ASSIGNMENTS_REASSIGN), 403);
        $this->ensureHere($shiftBreak->branch_id);
        $validated = $request->validate(['reading' => ['nullable', Volume::rule()]]);
        $given = $validated['reading'] ?? null;
        $reading = $given === null || $given === '' ? $this->estimate->afterBreak($shiftBreak) : Volume::toMilli($given);
        $return = $accountability->endBreak($shiftBreak, $reading, $this->member($request));
        $this->flagEstimate($given === null || $given === '', $return, $request, 'return from break');

        return back()->with('success', 'The attendant is back on a new assignment.');
    }

    /**
     * The register of differences for the station: what was expected, what
     * was found, who settled it. Unresolved ones first; a filter narrows by
     * status and type, so other pages can link straight to them.
     */
    public function exceptions(Request $request): Response
    {
        abort_unless($this->canHere(Permissions::EXCEPTIONS_REVIEW) || $this->canHere(Permissions::SHIFTS_VIEW), 403);
        $branchId = $this->branchId();
        $filters = $request->validate([
            'status' => ['nullable', 'in:unresolved,all,resolved'],
            'type' => ['nullable', 'string', 'max:32'],
            'shift' => ['nullable', 'uuid'],
            'source' => ['nullable', 'uuid'],
        ]);
        $status = $filters['status'] ?? 'unresolved';
        $rows = ShiftException::query()
            ->where('branch_id', $branchId)
            ->when($status === 'unresolved', fn ($query) => $query->whereIn('status', ShiftException::UNRESOLVED))
            ->when($status === 'resolved', fn ($query) => $query->whereNotIn('status', ShiftException::UNRESOLVED))
            ->when(isset($filters['type']), fn ($query) => $query->where('type', $filters['type']))
            ->when(isset($filters['shift']), fn ($query) => $query->where('shift_id', $filters['shift']))
            ->when(isset($filters['source']), fn ($query) => $query->where('source_id', $filters['source']))
            ->orderByRaw("case when status in ('open', 'under_review') then 0 else 1 end")
            ->orderByRaw("case when severity = 'critical' then 0 else 1 end")
            ->latest()
            ->limit(100)
            ->get();
        $people = User::query()->whereIn('id', $rows->flatMap(fn (ShiftException $row) => [$row->created_by, $row->resolved_by, $row->approved_by])->filter()->unique())->pluck('name', 'id');
        $shifts = Shift::query()->whereIn('id', $rows->pluck('shift_id')->filter()->unique())->pluck('number', 'id');

        return Inertia::render('exceptions/index', [
            'exceptions' => $rows->map(fn (ShiftException $row) => [
                'id' => $row->id,
                'type' => $row->type,
                'description' => $row->description,
                'severity' => $row->severity,
                'status' => $row->status,
                'resolution' => $row->resolution,
                'shiftId' => $row->shift_id,
                'shift' => $row->shift_id === null ? null : ($shifts[$row->shift_id] ?? null),
                'expected' => $this->figure($row->expected_value, $row->unit),
                'actual' => $this->figure($row->actual_value, $row->unit),
                'difference' => $this->figure($row->difference_value, $row->unit),
                'detectedAt' => ($row->detected_at ?? $row->created_at)?->toIso8601String(),
                'raisedBy' => $people[$row->created_by] ?? null,
                'settledBy' => $people[$row->resolved_by ?? $row->approved_by ?? ''] ?? null,
                'system' => $row->dedupe_key !== null,
            ]),
            'filters' => ['status' => $status, 'type' => $filters['type'] ?? null],
            'types' => ShiftException::query()->where('branch_id', $branchId)->distinct()->orderBy('type')->pluck('type'),
            'shifts' => Shift::query()->where('branch_id', $branchId)->latest('opened_at')->limit(10)->get(['id', 'number']),
            'canReview' => $this->canHere(Permissions::EXCEPTIONS_REVIEW),
            'canResolve' => $this->canHere(Permissions::EXCEPTIONS_RESOLVE),
        ]);
    }

    /**
     * A stored figure as people read it: litres, or an amount in its currency.
     */
    private function figure(?int $value, ?string $unit): ?string
    {
        if ($value === null) {
            return null;
        }

        return match (true) {
            $unit === ShiftException::LITRES => Volume::toLitres($value).' L',
            $unit !== null && preg_match('/^[A-Z]{3}$/', $unit) === 1 => Money::format($value, $unit),
            default => $value.($unit === null ? '' : ' '.$unit),
        };
    }

    public function storeException(Request $request, ShiftExceptions $exceptions): RedirectResponse
    {
        abort_unless($this->canHere(Permissions::EXCEPTIONS_REVIEW) || $this->canHere(Permissions::HANDOVERS_INITIATE), 403);
        $validated = $request->validate([
            'shift_id' => ['required', 'uuid'],
            'type' => ['required', 'string', 'max:32'],
            'description' => ['required', 'string', 'max:250'],
            'severity' => ['required', 'in:warning,critical'],
            'assignment_id' => ['nullable', 'uuid'],
        ]);
        $shift = Shift::query()->whereKey($validated['shift_id'])->firstOrFail();
        $this->ensureHere($shift->branch_id);
        $exceptions->open($shift, $validated['assignment_id'] ?? null, null, $validated['type'], $validated['description'], $validated['severity'], $this->member($request));

        return back()->with('success', 'Exception recorded.');
    }

    public function reviewException(Request $request, ShiftException $exception, ShiftExceptions $exceptions): RedirectResponse
    {
        abort_unless($this->canHere(Permissions::EXCEPTIONS_REVIEW), 403);
        $this->ensureHere($exception->branch_id);
        $exceptions->review($exception, $this->member($request));

        return back();
    }

    public function resolveException(Request $request, ShiftException $exception, ShiftExceptions $exceptions): RedirectResponse
    {
        abort_unless($this->canHere(Permissions::EXCEPTIONS_RESOLVE), 403);
        $this->ensureHere($exception->branch_id);
        $validated = $request->validate(['resolution' => ['required', 'string', 'max:250']]);
        $exceptions->resolve($exception, $this->member($request), $validated['resolution']);

        return back()->with('success', 'Exception resolved. It stays on the record.');
    }

    /**
     * The difference is real and is accepted as it stands.
     */
    public function approveVariance(Request $request, ShiftException $exception, ShiftExceptions $exceptions): RedirectResponse
    {
        abort_unless($this->canHere(Permissions::EXCEPTIONS_RESOLVE), 403);
        $this->ensureHere($exception->branch_id);
        $validated = $request->validate(['resolution' => ['required', 'string', 'max:250']]);
        $exceptions->approveVariance($exception, $this->member($request), $validated['resolution']);

        return back()->with('success', 'Difference accepted. The figures stay on the record.');
    }

    public function closeException(Request $request, ShiftException $exception, ShiftExceptions $exceptions): RedirectResponse
    {
        abort_unless($this->canHere(Permissions::EXCEPTIONS_RESOLVE), 403);
        $this->ensureHere($exception->branch_id);
        $exceptions->close($exception, $this->member($request));

        return back();
    }

    public function reopenException(Request $request, ShiftException $exception, ShiftExceptions $exceptions): RedirectResponse
    {
        abort_unless($this->canHere(Permissions::EXCEPTIONS_RESOLVE), 403);
        $this->ensureHere($exception->branch_id);
        $validated = $request->validate(['reason' => ['required', 'string', 'max:250']]);
        $exceptions->reopen($exception, $this->member($request), $validated['reason']);

        return back()->with('success', 'Exception reopened.');
    }

    /**
     * The readings typed, or, left blank, the last known meter (MeterEstimate).
     * The incoming opening follows the closing unless typed.
     *
     * @return array{0: int, 1: int, 2: bool} closing, opening, whether estimated
     */
    private function readings(ShiftAssignment $assignment, ?string $closing, ?string $opening): array
    {
        $estimated = $closing === null || $closing === '';
        $closingMilli = $estimated ? $this->estimate->forAssignment($assignment) : Volume::toMilli($closing);
        $openingMilli = $opening === null || $opening === '' ? $closingMilli : Volume::toMilli($opening);

        return [$closingMilli, $openingMilli, $estimated];
    }

    /** A reading nobody took: on the shift's exceptions, for a manager to check against the meter. */
    private function flagEstimate(bool $estimated, ShiftAssignment $assignment, Request $request, string $what): void
    {
        if (! $estimated) {
            return;
        }
        $shift = Shift::query()->whereKey($assignment->shift_id)->firstOrFail();
        $nozzle = Nozzle::query()->whereKey($assignment->nozzle_id)->value('code');
        app(ShiftExceptions::class)->open(
            $shift,
            $assignment->id,
            null,
            MeterEstimate::EXCEPTION,
            "No meter reading at the {$what} on {$nozzle}: the last known reading plus the litres recorded since was used. Check it against the meter and correct it if it differs.",
            'warning',
            $this->member($request),
        );
    }

    private function assignment(string $id): ShiftAssignment
    {
        $assignment = ShiftAssignment::query()->whereKey($id)->firstOrFail();
        $shift = Shift::query()->whereKey($assignment->shift_id)->firstOrFail();
        $this->ensureHere($shift->branch_id);

        return $assignment;
    }
}
