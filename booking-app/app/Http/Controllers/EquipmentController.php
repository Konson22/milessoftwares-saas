<?php

namespace App\Http\Controllers;

use App\Models\Equipment;
use App\Support\Audit;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** The facilities and equipment halls can offer (projector, microphones...). */
class EquipmentController extends Controller
{
    public function index(): Response
    {
        $usage = DB::table('hall_equipment')->join('halls', 'halls.id', '=', 'hall_equipment.hall_id')->where('halls.organization_id', Tenant::id())
            ->selectRaw('equipment_id, count(*) as halls, sum(quantity) as total')->groupBy('equipment_id')->get()->keyBy('equipment_id');

        return Inertia::render('halls/equipment', [
            'items' => Equipment::query()->orderBy('name')->get()->map(fn (Equipment $e) => [
                'id' => $e->id, 'name' => $e->name, 'code' => $e->code, 'description' => $e->description,
                'countable' => $e->countable, 'isActive' => $e->is_active,
                'halls' => (int) ($usage[$e->id]->halls ?? 0), 'total' => (int) ($usage[$e->id]->total ?? 0),
            ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $equipment = Equipment::query()->create($this->validated($request));
        Audit::record('equipment.created', $equipment, null, $equipment->only(['name', 'code', 'countable', 'is_active']));

        return back()->with('success', "{$equipment->name} added.");
    }

    public function update(Request $request, Equipment $equipment): RedirectResponse
    {
        $equipment->fill($this->validated($request, $equipment));
        [$old, $new] = Audit::diff($equipment);
        $equipment->save();
        Audit::record('equipment.updated', $equipment, $old, $new);

        return back()->with('success', "{$equipment->name} saved.");
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Equipment $equipment = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'code' => ['required', 'string', 'max:40', 'alpha_dash', Tenant::unique('equipment', 'code')->ignore($equipment?->id)],
            'description' => ['nullable', 'string', 'max:500'],
            'countable' => ['boolean'],
            'is_active' => ['boolean'],
        ]);
    }
}
