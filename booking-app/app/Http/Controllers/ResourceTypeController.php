<?php

namespace App\Http\Controllers;

use App\Enums\ApprovalPolicy;
use App\Enums\CapacityMode;
use App\Enums\HoursMode;
use App\Enums\ResourceKind;
use App\Models\Resource;
use App\Models\ResourceType;
use App\Support\Audit;
use App\Support\Present;
use App\Support\Rules;
use App\Support\Settings;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The categories a workspace books ("Meeting room", "Vehicle", "Camera
 * kit"), with the defaults new resources start from and the details they
 * record. The kind is fixed once created.
 */
class ResourceTypeController extends Controller
{
    public function index(): Response
    {
        $counts = Resource::query()->selectRaw('resource_type_id, count(*) as n')->groupBy('resource_type_id')->pluck('n', 'resource_type_id');

        return Inertia::render('resources/types', [
            'types' => ResourceType::query()->orderBy('sort_order')->orderBy('name')->get()
                ->map(fn (ResourceType $t) => Present::type($t) + ['resources' => (int) ($counts[$t->id] ?? 0)])->values(),
            'kinds' => collect(ResourceKind::available())->map(fn ($k) => ['value' => $k->value, 'label' => $k->label()]),
            'capacityModes' => collect(CapacityMode::cases())->map(fn ($c) => ['value' => $c->value, 'label' => $c->label()]),
            'hoursModes' => collect(HoursMode::cases())->map(fn ($h) => ['value' => $h->value, 'label' => $h->label()]),
            'policies' => collect(ApprovalPolicy::cases())->map(fn ($p) => ['value' => $p->value, 'label' => $p->label()]),
            'ruleLabels' => Rules::KEYS,
            'workspaceRules' => collect(array_keys(Rules::KEYS))->mapWithKeys(fn ($k) => [$k => (int) Settings::get($k)]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $type = ResourceType::query()->create($this->validated($request));
        Audit::record('resource_type.created', $type, null, $type->only(['name', 'code', 'kind', 'capacity_mode', 'hours_mode', 'rules', 'fields']));

        return back()->with('success', "{$type->name} added.");
    }

    public function update(Request $request, ResourceType $type): RedirectResponse
    {
        $type->fill($this->validated($request, $type));
        [$old, $new] = Audit::diff($type);
        $type->save();
        Audit::record('resource_type.updated', $type, $old, $new);

        return back()->with('success', "{$type->name} saved.");
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?ResourceType $type = null): array
    {
        $v = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'code' => ['required', 'string', 'max:30', 'alpha_dash', Tenant::unique('resource_types', 'code')->ignore($type?->id)],
            'kind' => [$type ? 'nullable' : 'required', Rule::in(array_map(fn ($k) => $k->value, ResourceKind::available()))],
            'description' => ['nullable', 'string', 'max:1000'],
            'capacity_mode' => ['required', Rule::enum(CapacityMode::class)],
            'hours_mode' => ['required', Rule::enum(HoursMode::class)],
            'approval_policy' => ['nullable', Rule::enum(ApprovalPolicy::class)],
            'rules' => ['nullable', 'array'],
            'rules.*' => ['nullable', 'integer', 'min:0'],
            'fields' => ['nullable', 'array', 'max:12'],
            'fields.*.label' => ['required', 'string', 'max:60'],
            'fields.*.type' => ['required', Rule::in(['text', 'number'])],
            'fields.*.key' => ['nullable', 'string', 'max:40'],
            'is_active' => ['boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ]);

        $fields = [];
        foreach ($v['fields'] ?? [] as $i => $field) {
            $key = Str::slug((string) (($field['key'] ?? null) ?: $field['label']), '_');
            if ($key === '' || isset($fields[$key])) {
                throw ValidationException::withMessages(["fields.{$i}.label" => 'Each detail needs its own name.']);
            }
            $fields[$key] = ['key' => $key, 'label' => $field['label'], 'type' => $field['type']];
        }

        return [
            'name' => $v['name'],
            'code' => $v['code'],
            'description' => $v['description'] ?? null,
            'capacity_mode' => $v['capacity_mode'],
            'hours_mode' => $v['hours_mode'],
            'approval_policy' => $v['approval_policy'] ?? null,
            'rules' => Rules::clean($v['rules'] ?? null),
            'fields' => array_values($fields) ?: null,
            'is_active' => (bool) ($v['is_active'] ?? true),
            'sort_order' => (int) ($v['sort_order'] ?? 0),
        ] + ($type === null ? ['kind' => $v['kind']] : []);
    }
}
