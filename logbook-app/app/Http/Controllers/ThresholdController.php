<?php

namespace App\Http\Controllers;

use App\Logbook\Access;
use App\Logbook\Models\SheetThreshold;
use App\Logbook\Thresholds;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** ADR-0037 A7: a sheet's thresholds, kept by managers of its logbook. */
class ThresholdController extends Controller
{
    public function store(Request $request, string $sheet): RedirectResponse
    {
        $sheet = Access::managedSheet($sheet);
        Thresholds::save($sheet, null, $this->input($request), $this->user());

        return back()->with('success', 'Threshold added. It applies to entries submitted from now on.');
    }

    public function update(Request $request, string $sheet, string $threshold): RedirectResponse
    {
        $sheet = Access::managedSheet($sheet);
        $found = SheetThreshold::query()->where('log_sheet_id', $sheet->id)->findOrFail($threshold);
        Thresholds::save($sheet, $found, $this->input($request), $this->user());

        return back()->with('success', 'Threshold saved.');
    }

    public function destroy(string $sheet, string $threshold): RedirectResponse
    {
        $sheet = Access::managedSheet($sheet);
        $found = SheetThreshold::query()->where('log_sheet_id', $sheet->id)->findOrFail($threshold);
        Thresholds::remove($sheet, $found, $this->user());

        return back()->with('success', 'Threshold removed.');
    }

    /** @return array<string, mixed> */
    private function input(Request $request): array
    {
        return $request->validate([
            'field' => ['required', 'string', 'max:64'],
            'resource_id' => ['nullable', 'uuid'],
            'resource_type' => ['nullable', 'string', 'max:48'],
            'warn_min' => ['nullable', 'numeric'],
            'warn_max' => ['nullable', 'numeric'],
            'critical_min' => ['nullable', 'numeric'],
            'critical_max' => ['nullable', 'numeric'],
            'act_on' => ['nullable', 'in:warning,critical'],
            'restrict' => ['nullable', 'in:none,restricted,out_of_service'],
            'maintenance' => ['boolean'],
            'notify' => ['nullable', 'array', 'max:'.Thresholds::MAX_NOTIFY],
            'notify.*' => ['uuid'],
            'active' => ['boolean'],
        ]);
    }
}
