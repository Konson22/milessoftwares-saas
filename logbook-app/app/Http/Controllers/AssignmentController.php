<?php

namespace App\Http\Controllers;

use App\Logbook\Access;
use App\Logbook\Departments;
use App\Logbook\LogCategories;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogCategory;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\LogSheet;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\Models\Schedule;
use App\Logbook\Models\SheetAssignment;
use App\Logbook\Models\Shift;
use App\Logbook\Personnel;
use App\Logbook\Schedules;
use App\Logbook\SheetAssignments;
use App\Logbook\Tasks;
use App\Models\WorkspaceMember;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Log sheet assignments and logbook categories (ADR-0037 A2, A9), kept
 * by Logbook managers. Assignments say who a sheet is for; a schedule's
 * responsibility turns them into expected entries.
 */
class AssignmentController extends Controller
{
    public function index(Request $request): Response
    {
        LogCategories::ensure();
        $sheets = LogSheet::query()->whereIn('logbook_id', Access::managedLogbooks()->select('id'))
            ->where('status', '!=', 'archived')->with('logbook:id,name')->orderBy('code')->get();
        $sheetId = is_string($request->query('sheet')) && $sheets->contains('id', $request->query('sheet')) ? (string) $request->query('sheet') : null;
        $showEnded = $request->boolean('ended');
        $rows = SheetAssignment::query()->whereIn('log_sheet_id', $sheets->pluck('id'))
            ->when($sheetId !== null, fn ($q) => $q->where('log_sheet_id', $sheetId))
            ->when(! $showEnded, fn ($q) => $q->whereNull('ended_at')->where(fn ($w) => $w->whereNull('ends_on')->orWhereDate('ends_on', '>=', today()->toDateString())))
            ->with('sheet:id,code,name')->orderByDesc('starts_on')->limit(300)->get();
        $today = today()->toDateString();
        $schedules = Schedule::query()->whereIn('log_sheet_id', $sheets->pluck('id'))->whereNull('ended_at')
            ->when($sheetId !== null, fn ($q) => $q->where('log_sheet_id', $sheetId))->with('sheet')->get();

        return Inertia::render('assignments/index', [
            'filters' => ['sheet' => $sheetId, 'ended' => $showEnded],
            'assignments' => $rows->map(fn (SheetAssignment $a) => [
                'id' => $a->id, 'sheet' => ['id' => $a->log_sheet_id, 'label' => $a->sheet->code.' · '.$a->sheet->name],
                'type' => $a->target_type, 'typeLabel' => SheetAssignment::TYPES[$a->target_type], 'label' => SheetAssignments::label($a),
                'startsOn' => $a->starts_on->toDateString(), 'endsOn' => $a->ends_on?->toDateString(), 'note' => $a->note,
                'ended' => $a->ended_at !== null || ($a->ends_on !== null && $a->ends_on->toDateString() < $today),
                'by' => Tasks::name($a->created_by),
            ])->values(),
            // What each running schedule expects today from those assignments.
            'schedules' => $schedules->map(fn (Schedule $s) => [
                'id' => $s->id, 'sheet' => $s->sheet->code.' · '.$s->sheet->name, 'responsibility' => $s->responsibility,
                'responsibilityLabel' => SheetAssignments::RESPONSIBILITIES[$s->responsibility],
                'times' => count(Schedules::times($s)), 'paused' => $s->paused_at !== null,
                'today' => array_map(fn (array $subject) => self::subjectLabel($subject), SheetAssignments::subjects($s, $today)),
            ])->values(),
            'sheets' => $sheets->map(fn (LogSheet $s) => ['value' => $s->id, 'label' => $s->code.' · '.$s->name.' ('.$s->logbook->name.')'])->values(),
            'types' => collect(SheetAssignment::TYPES)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'targets' => [
                'user' => WorkspaceMember::options(),
                'department' => self::pairs(Departments::names()),
                'position' => self::pairs(Personnel::positionNames()),
                'location' => Location::query()->where('active', true)->with('parent')->get()->map(fn (Location $l) => ['value' => $l->id, 'label' => $l->path()])->sortBy('label')->values(),
                'asset' => LogResource::query()->where('kind', 'asset')->whereNotIn('lifecycle_stage', ['disposed', 'retired'])->orderBy('code')->get()
                    ->map(fn (LogResource $r) => ['value' => $r->id, 'label' => $r->label()])->values(),
                'category' => ResourceCategory::query()->orderBy('name')->get(['id', 'name'])->map(fn (ResourceCategory $c) => ['value' => $c->id, 'label' => $c->name])->values(),
                'shift' => Shift::query()->where('active', true)->orderBy('starts_time')->get()->map(fn (Shift $s) => ['value' => $s->id, 'label' => $s->label()])->values(),
            ],
            'categories' => LogCategory::query()->orderBy('sort')->orderBy('name')->get()->map(fn (LogCategory $c) => [
                'id' => $c->id, 'name' => $c->name, 'description' => $c->description, 'active' => $c->active, 'starter' => $c->key !== null,
            ])->values(),
        ]);
    }

    public function store(Request $request, string $sheet): RedirectResponse
    {
        $sheet = Access::managedSheet($sheet);
        $row = SheetAssignments::add($sheet, $request->only(['target_type', 'target_id', 'starts_on', 'ends_on', 'note']), $this->user());

        return back()->with('success', "{$sheet->code} assigned to ".SheetAssignments::label($row).'.');
    }

    public function end(string $assignment): RedirectResponse
    {
        $row = SheetAssignment::query()->whereIn('log_sheet_id', LogSheet::query()->whereIn('logbook_id', Access::managedLogbooks()->select('id'))->select('id'))
            ->findOrFail($assignment);
        SheetAssignments::end($row, $this->user());

        return back()->with('success', 'Assignment ended. It stays in the history.');
    }

    public function storeCategory(Request $request): RedirectResponse
    {
        $category = LogCategories::save(null, $request->only(['name', 'description']), $this->user());

        return back()->with('success', "{$category->name} category added.");
    }

    public function updateCategory(Request $request, string $category): RedirectResponse
    {
        $category = LogCategories::save(LogCategory::query()->findOrFail($category), $request->only(['name', 'description', 'active']), $this->user());

        return back()->with('success', "{$category->name} saved.");
    }

    /**
     * @param  array<string, string>  $names
     * @return list<array{value: string, label: string}>
     */
    private static function pairs(array $names): array
    {
        asort($names);

        return array_map(fn ($id, $name) => ['value' => (string) $id, 'label' => $name], array_keys($names), $names);
    }

    /** @param  array{key: string, responsible: string|null, resource: string|null, department: string|null, shift: string|null, assignees: list<string>}  $subject */
    private static function subjectLabel(array $subject): string
    {
        $parts = [];
        if ($subject['resource'] !== null) {
            $parts[] = LogResource::query()->whereKey($subject['resource'])->value('code') ?? 'an asset';
        }
        if ($subject['department'] !== null) {
            $parts[] = Departments::names()[$subject['department']] ?? 'a department';
        }
        if ($subject['shift'] !== null) {
            $parts[] = Shift::query()->whereKey($subject['shift'])->value('name') ?? 'a shift';
        }
        if ($subject['responsible'] !== null) {
            $parts[] = Tasks::name($subject['responsible']);
        } elseif ($subject['department'] === null) {
            $count = count($subject['assignees']);
            $parts[] = $count === 0 ? 'anyone who writes on it' : ($count === 1 ? Tasks::name($subject['assignees'][0]) : "any of {$count} people");
        }

        return implode(' · ', $parts);
    }
}
