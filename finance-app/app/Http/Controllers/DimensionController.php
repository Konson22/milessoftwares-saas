<?php

namespace App\Http\Controllers;

use App\Finance\Audit;
use App\Finance\ProjectClosure;
use App\Models\DimensionValue;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Dimensions: cost centres and projects, and the activities, funds and
 * grants an organization switches on. A value is never deleted (posted lines
 * name it); it is closed instead, and then no longer offered on new lines.
 */
class DimensionController extends Controller
{
    public function index(): Response
    {
        $values = DimensionValue::query()->with('parent')->orderBy('code')->get();
        $enabled = DimensionValue::enabledKinds();

        return Inertia::render('dimensions/index', [
            'kinds' => array_map(fn (string $kind) => [
                'kind' => $kind,
                'label' => DimensionValue::kindLabel($kind),
                'optional' => in_array($kind, DimensionValue::OPTIONAL, true),
                'enabled' => in_array($kind, $enabled, true),
                'values' => $values->where('kind', $kind)->values()->map(fn (DimensionValue $value) => [
                    'id' => $value->id,
                    'kind' => $value->kind,
                    'code' => $value->code,
                    'name' => $value->name,
                    'manager' => $value->manager,
                    'active' => $value->active,
                    'parentId' => $value->parent_id,
                    'parent' => $value->parent?->label(),
                    'startsOn' => $value->starts_on?->toDateString(),
                    'endsOn' => $value->ends_on?->toDateString(),
                ]),
            ], DimensionValue::KINDS),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $kind = $request->validate(['kind' => ['required', Rule::in(DimensionValue::enabledKinds())]])['kind'];
        $value = DimensionValue::query()->create(['kind' => $kind] + $this->validated($request, $kind, null));

        return back()->with('success', DimensionValue::kindLabel($kind)." {$value->label()} added.");
    }

    public function update(Request $request, DimensionValue $value, ProjectClosure $closure): RedirectResponse
    {
        $data = $this->validated($request, $value->kind, $value);
        if ($value->kind === DimensionValue::PROJECT && $data['active'] !== $value->active) {
            $reason = trim((string) $request->validate(['reason' => ['required', 'string', 'max:500']], ['reason.required' => 'Say why the project is being closed or reopened.'])['reason']);
            $data['active'] ? $closure->reopen($value, $reason, $this->user($request)) : $closure->close($value, $reason, $this->user($request));
            $value->refresh();
        }
        // A project's open state only changes through the closure rules above.
        $value->update($value->kind === DimensionValue::PROJECT ? array_diff_key($data, ['active' => 1]) : $data);

        return back()->with('success', DimensionValue::kindLabel($value->kind)." {$value->label()} saved.");
    }

    /**
     * Switches the optional dimensions on or off. Switching one off keeps its
     * values and every line that names them; it is only no longer offered.
     */
    public function settings(Request $request, Audit $audit): RedirectResponse
    {
        $data = $request->validate([
            // Nothing ticked sends nothing: every optional dimension off.
            'dimensions' => ['nullable', 'array'],
            'dimensions.*' => ['string', Rule::in(DimensionValue::OPTIONAL)],
        ]);
        $on = array_values(array_intersect(DimensionValue::OPTIONAL, $data['dimensions'] ?? []));

        DB::transaction(function () use ($on, $audit) {
            $workspace = Workspace::query()->lockForUpdate()->first() ?? throw ValidationException::withMessages(['dimensions' => 'This organization is not set up yet.']);
            $before = ['dimensions' => $workspace->dimensions ?? []];
            $workspace->forceFill(['dimensions' => $on])->save();
            $audit->record('dimensions.settings_changed', $workspace, $before, ['dimensions' => $on]);
        });

        return back()->with('success', 'Dimensions saved.');
    }

    /**
     * @return array{code: string, name: string, manager: string|null, active: bool, parent_id: string|null, starts_on: CarbonImmutable|null, ends_on: CarbonImmutable|null}
     */
    private function validated(Request $request, string $kind, ?DimensionValue $value): array
    {
        // Codes are upper case, so "adm" is "ADM" when checked as unique.
        $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);

        $data = $request->validate([
            'code' => ['required', 'string', 'max:16', 'regex:/^[A-Z0-9_-]+$/', Rule::unique('dimension_values', 'code')->where('organization_id', $this->organizationId())->where('kind', $kind)->ignore($value?->id)],
            'name' => ['required', 'string', 'max:255'],
            'manager' => ['nullable', 'string', 'max:255'],
            'active' => ['sometimes', 'boolean'],
            'parent_id' => ['nullable', 'uuid', $this->ours('dimension_values')->where('kind', $kind)],
            'starts_on' => ['nullable', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
        ]);

        $parentId = isset($data['parent_id']) ? (string) $data['parent_id'] : null;
        // A value cannot sit under itself or under anything below it.
        if ($value !== null && $parentId !== null && in_array($parentId, DimensionValue::withDescendants($value->id), true)) {
            throw ValidationException::withMessages(['parent_id' => 'A value cannot sit under itself or one of its own values.']);
        }

        return [
            'code' => (string) $data['code'],
            'name' => (string) $data['name'],
            'manager' => ($manager = trim((string) ($data['manager'] ?? ''))) === '' ? null : $manager,
            'active' => (bool) ($data['active'] ?? true),
            'parent_id' => $parentId,
            'starts_on' => isset($data['starts_on']) ? CarbonImmutable::parse($data['starts_on']) : null,
            'ends_on' => isset($data['ends_on']) ? CarbonImmutable::parse($data['ends_on']) : null,
        ];
    }
}
