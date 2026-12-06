<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\WorksInBranch;
use App\Models\Attendant;
use App\Models\AttendantStation;
use App\Models\DeliveryVehicle;
use App\Models\FuelOrder;
use App\Petrol\Audit;
use App\Support\Volume;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The station's delivery vehicles: tankers and trucks that take fuel to customers. */
class DeliveryVehicleController extends Controller
{
    use WorksInBranch;

    public function index(): Response
    {
        $branchId = $this->branchId();
        $vehicles = DeliveryVehicle::query()->where('branch_id', $branchId)->with('driver')->orderByDesc('active')->orderBy('name')->get();
        $open = FuelOrder::query()->whereIn('vehicle_id', $vehicles->pluck('id'))
            ->whereIn('status', [FuelOrder::SCHEDULED, FuelOrder::LOADED])->get()->groupBy('vehicle_id');
        $delivered = FuelOrder::query()->whereIn('vehicle_id', $vehicles->pluck('id'))->where('status', FuelOrder::DELIVERED)
            ->selectRaw('vehicle_id, count(*) as n, coalesce(sum(loaded_milli), 0) as milli')->groupBy('vehicle_id')->get()->keyBy('vehicle_id');

        return Inertia::render('fleet/index', [
            'vehicles' => $vehicles->map(fn (DeliveryVehicle $v) => [
                'id' => $v->id,
                'name' => $v->name,
                'plate' => $v->plate,
                'capacity' => $v->capacity_milli === null ? null : Volume::toLitres($v->capacity_milli),
                'driver' => $v->driver === null ? null : ['id' => $v->driver->id, 'name' => $v->driver->name],
                'active' => $v->active,
                'notes' => $v->notes,
                'onTheRoad' => ($open[$v->id] ?? collect())->where('status', FuelOrder::LOADED)->count(),
                'scheduled' => ($open[$v->id] ?? collect())->where('status', FuelOrder::SCHEDULED)->count(),
                'delivered' => (int) ($delivered[$v->id]->n ?? 0),
                'deliveredLitres' => Volume::toLitres((int) ($delivered[$v->id]->milli ?? 0)),
            ])->values(),
            'drivers' => AttendantStation::query()->where('branch_id', $branchId)->where('active', true)->with('attendant')->get()
                ->filter(fn (AttendantStation $row) => $row->attendant?->active)
                ->map(fn (AttendantStation $row) => ['id' => $row->attendant->id, 'name' => $row->attendant->name, 'driver' => $row->attendant->position === 'driver'])
                ->sortBy([['driver', 'desc'], ['name', 'asc']])->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $vehicle = DeliveryVehicle::query()->create([
            'branch_id' => $this->branchId(),
            ...$this->validated($request),
        ]);
        app(Audit::class)->record($this->member($request), 'vehicle.added', $vehicle, null, $vehicle->only(['name', 'plate', 'capacity_milli']), $vehicle->branch_id);

        return back()->with('success', "{$vehicle->name} added.");
    }

    public function update(Request $request, DeliveryVehicle $vehicle): RedirectResponse
    {
        $this->ensureHere($vehicle->branch_id);
        $before = $vehicle->only(['name', 'plate', 'capacity_milli', 'driver_id', 'active']);
        $vehicle->update($this->validated($request, $vehicle));
        app(Audit::class)->record($this->member($request), 'vehicle.updated', $vehicle, $before, $vehicle->only(['name', 'plate', 'capacity_milli', 'driver_id', 'active']), $vehicle->branch_id);

        return back()->with('success', "{$vehicle->name} saved.");
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?DeliveryVehicle $vehicle = null): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'plate' => ['required', 'string', 'max:32'],
            'capacity' => ['nullable', Volume::rule()],
            'driver_id' => ['nullable', 'uuid'],
            'active' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);
        $plate = strtoupper(trim($validated['plate']));
        if (DeliveryVehicle::query()->where('plate', $plate)->when($vehicle !== null, fn ($q) => $q->whereKeyNot($vehicle->id))->exists()) {
            throw ValidationException::withMessages(['plate' => 'Another vehicle has this plate.']);
        }
        $driver = $validated['driver_id'] ?? null;
        if ($driver !== null && ! (Attendant::query()->whereKey($driver)->where('active', true)->exists()
            && AttendantStation::query()->where('attendant_id', $driver)->where('branch_id', $this->branchId())->where('active', true)->exists())) {
            throw ValidationException::withMessages(['driver_id' => 'Choose a driver placed at this station.']);
        }

        return [
            'name' => $validated['name'],
            'plate' => $plate,
            'capacity_milli' => isset($validated['capacity']) && $validated['capacity'] !== '' ? Volume::toMilli($validated['capacity']) : null,
            'driver_id' => $driver,
            'active' => (bool) ($validated['active'] ?? true),
            'notes' => $this->text($validated['notes'] ?? null),
        ];
    }
}
