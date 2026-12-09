<?php

namespace App\Http\Controllers;

use App\Enums\ApprovalPolicy;
use App\Enums\BlockReason;
use App\Enums\BookingStatus;
use App\Enums\CapacityMode;
use App\Enums\HoursMode;
use App\Enums\ResourceStatus;
use App\Models\Booking;
use App\Models\CalendarFeed;
use App\Models\Resource;
use App\Models\ResourceBlock;
use App\Models\ResourcePhoto;
use App\Models\ResourceType;
use App\Models\User;
use App\Services\ResourceAvailability;
use App\Support\Audit;
use App\Support\Clock;
use App\Support\People;
use App\Support\Present;
use App\Support\Rules;
use App\Support\Settings;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Spaces and assets (ADR-0042). Resources are never deleted (bookings keep
 * pointing at them): one no longer used is set Inactive. The capacity mode
 * is fixed once created, because existing booking lines copy it.
 */
class ResourceController extends Controller
{
    public function index(Request $request, ResourceAvailability $availability): Response
    {
        /** @var User $user */
        $user = $request->user();
        $resources = Resource::query()->with('type', 'schedules', 'managers')
            ->when($request->integer('type'), fn (Builder $q, int $type) => $q->where('resource_type_id', $type))
            ->when(in_array($request->query('kind'), ['space', 'asset'], true), fn (Builder $q) => $q->whereHas('type', fn (Builder $t) => $t->where('kind', $request->query('kind'))))
            ->orderBy('name')->get();
        $now = $availability->now($resources);
        $photos = ResourcePhoto::query()->whereIn('resource_id', $resources->modelKeys())
            ->orderBy('sort_order')->orderBy('id')->get()->unique('resource_id')->keyBy('resource_id');

        return Inertia::render('resources/index', [
            'resources' => $resources->map(fn (Resource $r) => Present::resource($r) + [
                'availability' => $now[$r->id],
                'managers' => $r->managers->pluck('name'),
                'photo' => ($p = $photos->get($r->id)) ? route('resources.photos.show', [$r, $p]) : null,
                'canEdit' => Gate::allows('update', $r),
            ])->values(),
            'types' => $this->typeOptions(),
            'filters' => ['type' => $request->integer('type') ?: null, 'kind' => $request->query('kind')],
            'canCreate' => Gate::allows('create', Resource::class),
            'canBook' => $user->hasPermission('bookings.create'),
            'canManageTypes' => $user->hasPermission('resources.manage'),
        ]);
    }

    public function create(Request $request): Response|RedirectResponse
    {
        Gate::authorize('create', Resource::class);
        if (! ResourceType::query()->where('is_active', true)->exists()) {
            return redirect()->route('resource-types.index')->with('success', 'Create a resource type first (for example "Meeting room" or "Vehicle").');
        }

        return Inertia::render('resources/form', [
            'resource' => null,
            'initialType' => $request->integer('type') ?: null,
            ...$this->formOptions(),
            'canAdminister' => true,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', Resource::class);
        $data = $this->validated($request, null, true);

        $resource = DB::transaction(function () use ($data) {
            $resource = Resource::query()->create($data['resource']);
            $this->syncRelations($resource, $data, true);
            Audit::record('resource.created', $resource, null, $data['resource'] + ['managers' => $data['managers'], 'schedule' => $data['schedule']]);

            return $resource;
        });

        return redirect()->route('resources.show', $resource)->with('success', "{$resource->name} created.");
    }

    public function show(Request $request, Resource $resource, ResourceAvailability $availability): Response
    {
        $resource->load('type', 'schedules', 'managers', 'autoApprovers', 'photos');
        /** @var User $user */
        $user = $request->user();

        $upcoming = Booking::query()->with('lines.resource.type', 'organizer', 'department')->forResources($resource->id)
            ->whereIn('status', [BookingStatus::Pending->value, BookingStatus::Approved->value])
            ->where('ends_at', '>', now())->orderBy('starts_at')->limit(10)->get();
        $blocks = ResourceBlock::query()->with('creator')->where('resource_id', $resource->id)
            ->where('ends_at', '>', now()->subDays(30))
            ->orderByDesc('starts_at')->limit(20)->get();

        return Inertia::render('resources/show', [
            'resource' => Present::resource($resource) + [
                'description' => $resource->description,
                'capacityLabel' => $resource->capacity_mode->label(),
                'hoursLabel' => $resource->hours_mode->label(),
                'contact' => ['name' => $resource->contact_name, 'phone' => $resource->contact_phone, 'email' => $resource->contact_email],
                'autoApproveMaxMinutes' => $resource->auto_approve_max_minutes,
                'availability' => $availability->now(collect([$resource]))[$resource->id],
                'hours' => $resource->schedules->map(fn ($s) => ['weekday' => $s->weekday, 'opens' => $s->opens(), 'closes' => $s->closes()]),
                'details' => $this->detailRows($resource),
                'rules' => Rules::for($resource),
                'ownRules' => (object) ($resource->rules ?? []),
                'managers' => $resource->managers->map(fn ($m) => ['id' => $m->id, 'name' => $m->name, 'email' => $m->email]),
                'autoApprovers' => $resource->autoApprovers->map(fn ($m) => ['id' => $m->id, 'name' => $m->name]),
                'photos' => $resource->photos->map(fn (ResourcePhoto $p) => ['id' => $p->id, 'caption' => $p->caption, 'url' => route('resources.photos.show', [$resource, $p])]),
            ],
            'upcoming' => $upcoming->map(fn (Booking $b) => Present::booking($b, $user)),
            'blocks' => $blocks->map(fn (ResourceBlock $b) => [
                'id' => $b->id,
                'reason' => $b->reason->value,
                'reasonLabel' => $b->reason->label(),
                'title' => $b->title,
                'notes' => $b->notes,
                'units' => $b->quantity,
                'startsAt' => Clock::dateTime($b->starts_at),
                'endsAt' => Clock::dateTime($b->ends_at),
                'active' => $b->cancelled_at === null,
                'current' => $b->cancelled_at === null && $b->ends_at->isFuture(),
                'by' => $b->creator?->name,
            ]),
            'blockReasons' => collect(BlockReason::cases())->map(fn ($r) => ['value' => $r->value, 'label' => $r->label()]),
            'ruleLabels' => Rules::KEYS,
            'can' => [
                'update' => Gate::allows('update', $resource),
                'block' => Gate::allows('block', $resource),
                'book' => $user->hasPermission('bookings.create') && $resource->status === ResourceStatus::Active,
                'subscribe' => $user->hasPermission('calendar.view'),
            ],
            // This person's calendar link for the resource, if they made one.
            'feed' => CalendarFeed::query()->with('resource')->where('user_id', $user->id)->where('resource_id', $resource->id)->first()?->present(),
        ]);
    }

    public function edit(Resource $resource): Response
    {
        Gate::authorize('update', $resource);
        $resource->load('type', 'schedules', 'managers', 'autoApprovers');

        return Inertia::render('resources/form', [
            'resource' => [
                'id' => $resource->id,
                'resource_type_id' => $resource->resource_type_id,
                'name' => $resource->name,
                'code' => $resource->code,
                'description' => $resource->description,
                'location' => $resource->location,
                'capacity_mode' => $resource->capacity_mode->value,
                'quantity' => $resource->quantity,
                'seats' => $resource->seats,
                'hours_mode' => $resource->hours_mode->value,
                'details' => (object) ($resource->details ?? []),
                'rules' => (object) ($resource->rules ?? []),
                'contact_name' => $resource->contact_name,
                'contact_phone' => $resource->contact_phone,
                'contact_email' => $resource->contact_email,
                'status' => $resource->status->value,
                'approval_policy' => $resource->approval_policy->value,
                'auto_approve_max_minutes' => $resource->auto_approve_max_minutes,
                'managers' => $resource->managers->pluck('id'),
                'auto_approvers' => $resource->autoApprovers->pluck('id'),
                'schedule' => $this->scheduleRows($resource),
            ],
            'initialType' => $resource->resource_type_id,
            ...$this->formOptions(),
            'canAdminister' => Gate::allows('administer', $resource),
        ]);
    }

    public function update(Request $request, Resource $resource): RedirectResponse
    {
        Gate::authorize('update', $resource);
        $administer = Gate::allows('administer', $resource);
        $data = $this->validated($request, $resource, $administer);

        DB::transaction(function () use ($resource, $data, $administer) {
            $resource = Resource::query()->lockForUpdate()->findOrFail($resource->id);
            $resource->load('schedules', 'managers');
            $oldRelations = [
                'schedule' => $this->scheduleRows($resource),
                'managers' => $resource->managers->pluck('id')->all(),
            ];

            // Fewer units than approved bookings already hold is refused.
            if ($resource->isPooled() && isset($data['resource']['quantity']) && $data['resource']['quantity'] < $resource->quantity) {
                $peak = $this->peakHeld($resource);
                if ($data['resource']['quantity'] < $peak) {
                    throw ValidationException::withMessages(['quantity' => "Approved bookings still to come hold {$peak} units at once; cancel or move them before lowering the number."]);
                }
            }

            $resource->fill($data['resource']);
            [$old, $new] = Audit::diff($resource);
            $resource->save();
            $this->syncRelations($resource, $data, $administer);

            Audit::record('resource.updated', $resource, $old + $oldRelations, $new + [
                'schedule' => $data['schedule'],
                'managers' => $administer ? $data['managers'] : $oldRelations['managers'],
            ]);
        });

        return redirect()->route('resources.show', $resource)->with('success', "{$resource->name} saved.");
    }

    public function addPhoto(Request $request, Resource $resource): RedirectResponse
    {
        Gate::authorize('update', $resource);
        $request->validate([
            'photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096', 'dimensions:max_width=6000,max_height=6000'],
            'caption' => ['nullable', 'string', 'max:120'],
        ]);

        $path = $request->file('photo')->store('resources/'.$resource->id, 'local');
        $photo = $resource->photos()->create(['path' => $path, 'caption' => $request->input('caption'), 'sort_order' => $resource->photos()->count()]);
        Audit::record('resource.photo_added', $resource, null, ['photo_id' => $photo->id, 'caption' => $photo->caption]);

        return back()->with('success', 'Photo added.');
    }

    public function removePhoto(Resource $resource, ResourcePhoto $photo): RedirectResponse
    {
        Gate::authorize('update', $resource);
        abort_unless($photo->resource_id === $resource->id, 404);
        Storage::disk('local')->delete($photo->path);
        $photo->delete();
        Audit::record('resource.photo_removed', $resource, ['photo_id' => $photo->id], null);

        return back()->with('success', 'Photo removed.');
    }

    /** Photos live on the private disk and are served to signed-in people only. */
    public function photo(Resource $resource, ResourcePhoto $photo): StreamedResponse
    {
        $disk = Storage::disk('local');
        abort_unless($photo->resource_id === $resource->id && $disk->exists($photo->path), 404);

        return $disk->response($photo->path, null, ['Cache-Control' => 'private, max-age=86400']);
    }

    /**
     * Most units approved bookings still to come hold at one moment.
     */
    private function peakHeld(Resource $resource): int
    {
        $row = DB::selectOne(
            'SELECT COALESCE(MAX(used), 0) AS peak FROM (
                SELECT (SELECT SUM(o.quantity) FROM booking_lines o
                        WHERE o.resource_id = l.resource_id AND o.holds
                          AND o.starts_at <= l.starts_at AND o.blocked_until > l.starts_at) AS used
                FROM booking_lines l WHERE l.resource_id = ? AND l.holds AND l.blocked_until > ?
            ) s',
            [$resource->id, now()],
        );

        return (int) ($row->peak ?? 0);
    }

    /**
     * @return list<array{key: string, label: string, value: mixed}>
     */
    private function detailRows(Resource $resource): array
    {
        $rows = [];
        foreach ($resource->type->fields ?? [] as $field) {
            $value = $resource->details[$field['key']] ?? null;
            if ($value !== null && $value !== '') {
                $rows[] = ['key' => $field['key'], 'label' => $field['label'], 'value' => $value];
            }
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function typeOptions(): array
    {
        return array_values(ResourceType::query()->orderBy('sort_order')->orderBy('name')->get()
            ->map(fn (ResourceType $t) => Present::type($t))->all());
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(): array
    {
        return [
            'types' => ResourceType::query()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get()
                ->map(fn (ResourceType $t) => Present::type($t) + [
                    'effectiveRules' => collect(array_keys(Rules::KEYS))->mapWithKeys(fn ($k) => [$k => Rules::forType($t, $k)]),
                ])->values(),
            'people' => People::all()
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'role' => implode(', ', People::roleNames($u->id)), 'canApprove' => $u->hasPermission('approvals.manage') || $u->hasPermission('approvals.manage_all')])->values(),
            'statuses' => collect(ResourceStatus::cases())->map(fn ($s) => ['value' => $s->value, 'label' => $s->label()]),
            'policies' => collect(ApprovalPolicy::cases())->map(fn ($p) => ['value' => $p->value, 'label' => $p->label()]),
            'capacityModes' => collect(CapacityMode::cases())->map(fn ($c) => ['value' => $c->value, 'label' => $c->label()]),
            'hoursModes' => collect(HoursMode::cases())->map(fn ($h) => ['value' => $h->value, 'label' => $h->label()]),
            'ruleLabels' => Rules::KEYS,
            'defaults' => [
                'approval_policy' => Settings::get('default_approval_policy'),
                'working_days' => Settings::get('working_days'),
                'opens' => Settings::get('default_opens_at'),
                'closes' => Settings::get('default_closes_at'),
            ],
        ];
    }

    /**
     * @return list<array{weekday: int, open: bool, opens: string, closes: string}>
     */
    private function scheduleRows(Resource $resource): array
    {
        $rows = [];
        for ($day = 1; $day <= 7; $day++) {
            $s = $resource->scheduleFor($day);
            $rows[] = ['weekday' => $day, 'open' => $s !== null, 'opens' => $s?->opens() ?? '08:00', 'closes' => $s?->closes() ?? '17:00'];
        }

        return $rows;
    }

    /**
     * @return array{resource: array<string, mixed>, managers: list<string>, auto_approvers: list<string>, schedule: list<array<string, mixed>>}
     */
    private function validated(Request $request, ?Resource $resource, bool $administer): array
    {
        $time = ['required_if_accepted:schedule.*.open', 'nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'];
        $v = $request->validate([
            'resource_type_id' => [$resource ? 'nullable' : 'required', 'integer', Tenant::exists('resource_types')],
            'name' => ['required', 'string', 'max:120'],
            'code' => ['required', 'string', 'max:30', 'alpha_dash', Tenant::unique('resources', 'code')->ignore($resource?->id)],
            'description' => ['nullable', 'string', 'max:2000'],
            'location' => ['nullable', 'string', 'max:200'],
            'capacity_mode' => [$resource ? 'nullable' : 'required', Rule::enum(CapacityMode::class)],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'seats' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'hours_mode' => ['required', Rule::enum(HoursMode::class)],
            'details' => ['nullable', 'array'],
            'details.*' => ['nullable', 'max:500'],
            'rules' => ['nullable', 'array'],
            'rules.*' => ['nullable', 'integer', 'min:0'],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'contact_phone' => ['nullable', 'string', 'max:40'],
            'contact_email' => ['nullable', 'email', 'max:200'],
            'status' => [$administer ? 'required' : 'nullable', Rule::enum(ResourceStatus::class)],
            'approval_policy' => [$administer ? 'required' : 'nullable', Rule::enum(ApprovalPolicy::class)],
            'auto_approve_max_minutes' => ['nullable', 'integer', 'min:15', 'max:'.(60 * 24 * 90)],
            'managers' => ['nullable', 'array'],
            'managers.*' => ['uuid', Rule::in(People::ids())],
            'auto_approvers' => ['nullable', 'array'],
            'auto_approvers.*' => ['uuid', Rule::in(People::ids())],
            'schedule' => ['required', 'array', 'size:7'],
            'schedule.*.weekday' => ['required', 'integer', 'between:1,7', 'distinct'],
            'schedule.*.open' => ['boolean'],
            'schedule.*.opens' => $time,
            'schedule.*.closes' => $time,
        ]);

        foreach ($v['schedule'] as $i => $row) {
            if (! empty($row['open']) && $row['closes'] <= $row['opens']) {
                throw ValidationException::withMessages(["schedule.{$i}.closes" => 'Closing time must be after opening time.']);
            }
        }

        $type = ResourceType::query()->findOrFail((int) ($v['resource_type_id'] ?? $resource?->resource_type_id));
        if ($resource !== null && $type->kind !== $resource->type->kind) {
            throw ValidationException::withMessages(['resource_type_id' => 'Choose a type of the same kind ('.$resource->type->kind->label().').']);
        }

        $mode = $resource !== null ? $resource->capacity_mode : CapacityMode::from($v['capacity_mode']);
        $quantity = $mode === CapacityMode::Pooled ? (int) ($v['quantity'] ?? 1) : 1;
        if ($mode === CapacityMode::Pooled && $quantity < 1) {
            throw ValidationException::withMessages(['quantity' => 'Give how many identical units there are.']);
        }

        // Details: only the fields the type defines.
        $details = [];
        foreach ($type->fields ?? [] as $field) {
            $value = $v['details'][$field['key']] ?? null;
            if ($value !== null && $value !== '') {
                $details[$field['key']] = $field['type'] === 'number' ? (is_numeric($value) ? $value + 0 : throw ValidationException::withMessages(["details.{$field['key']}" => "{$field['label']} must be a number."])) : (string) $value;
            }
        }

        $fields = [
            'resource_type_id' => $type->id,
            'name' => $v['name'],
            'code' => $v['code'],
            'description' => $v['description'] ?? null,
            'location' => $v['location'] ?? null,
            'seats' => $type->kind->value === 'space' ? ($v['seats'] ?? null) : null,
            'hours_mode' => $v['hours_mode'],
            'details' => $details ?: null,
            'rules' => Rules::clean($v['rules'] ?? null),
            'contact_name' => $v['contact_name'] ?? null,
            'contact_phone' => $v['contact_phone'] ?? null,
            'contact_email' => $v['contact_email'] ?? null,
        ];
        if ($resource === null) {
            $fields['capacity_mode'] = $mode;
        }
        if ($administer) {
            $fields += [
                'quantity' => $quantity,
                'status' => $v['status'],
                'approval_policy' => $v['approval_policy'],
                'auto_approve_max_minutes' => $v['auto_approve_max_minutes'] ?? null,
            ];
        }

        return [
            'resource' => $fields,
            'managers' => array_values($v['managers'] ?? []),
            'auto_approvers' => array_values($v['auto_approvers'] ?? []),
            'schedule' => array_values(array_filter($v['schedule'], fn ($row) => ! empty($row['open']))),
        ];
    }

    /**
     * @param  array{resource: array<string, mixed>, managers: list<string>, auto_approvers: list<string>, schedule: list<array<string, mixed>>}  $data
     */
    private function syncRelations(Resource $resource, array $data, bool $administer): void
    {
        if ($administer) {
            $resource->managers()->sync($data['managers']);
            $resource->autoApprovers()->sync($data['auto_approvers']);
        }

        $resource->schedules()->delete();
        foreach ($data['schedule'] as $row) {
            $resource->schedules()->create(['weekday' => $row['weekday'], 'opens_at' => $row['opens'], 'closes_at' => $row['closes']]);
        }
    }
}
