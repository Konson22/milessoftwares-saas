<?php

namespace App\Http\Controllers;

use App\Logbook\Access;
use App\Logbook\Departments;
use App\Logbook\Fields;
use App\Logbook\Packages;
use App\Logbook\Recurrence;
use App\Logbook\StarterTemplates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** ADR-0037 A8: template packages, installed by Logbook managers. */
class PackageController extends Controller
{
    public function index(): Response
    {
        abort_unless(Access::manages(), 403);
        $starters = StarterTemplates::all();

        return Inertia::render('logbooks/packages', [
            'packages' => collect(Packages::all())->map(fn (array $p, string $key) => [
                'key' => $key, 'name' => $p['name'], 'description' => $p['description'], 'icon' => $p['icon'],
                'sheets' => array_map(fn (array $item) => [
                    'name' => $starters[$item['starter']]['name'], 'code' => $starters[$item['starter']]['code'],
                    'fields' => count(array_filter($starters[$item['starter']]['fields'], fn (array $f) => ! in_array($f['type'], Fields::NO_ANSWER, true))),
                    'schedule' => isset($item['schedule']) ? self::when($item['schedule']) : null,
                    'assign' => $item['assign'] ?? null,
                ], $p['sheets']),
            ])->values(),
            'departments' => Departments::options(Access::MANAGE),
            'canFileUnderWorkspace' => Access::managesEverything(),
        ]);
    }

    public function install(Request $request): RedirectResponse
    {
        abort_unless(Access::manages(), 403);
        $departments = array_column(Departments::options(Access::MANAGE), 'id');
        $data = $request->validate([
            'package' => ['required', Rule::in(array_keys(Packages::all()))],
            'name' => ['nullable', 'string', 'max:120'],
            'department_id' => [Access::managesEverything() ? 'nullable' : 'required', 'uuid', Rule::in($departments)],
            'restricted' => ['boolean'],
            'publish' => ['boolean'],
        ], ['department_id.required' => 'Choose the department this logsheet belongs to.']);
        $done = Packages::install((string) $data['package'], $data, $this->user());

        return to_route('logbooks.show', $done['logbook']->id)->with('success', $done['drafts'] === []
            ? count($done['sheets']).' log sheets installed and published, with their schedules. Set normal ranges and thresholds where readings have them.'
            : count($done['sheets']).' log sheets installed as drafts. Review each template, then publish it.');
    }

    /** @param  array<string, mixed>  $schedule */
    private static function when(array $schedule): string
    {
        $times = array_column($schedule['times'] ?? [], 'due');

        return match ($schedule['frequency']) {
            'hourly' => 'Every '.$schedule['interval'].' hours',
            'weekly' => 'Weekly',
            'monthly' => 'Monthly',
            default => Recurrence::LABELS[$schedule['frequency']] ?? 'Scheduled',
        }.($times !== [] && $schedule['frequency'] !== 'hourly' ? ', due '.implode(' and ', $times) : '');
    }
}
