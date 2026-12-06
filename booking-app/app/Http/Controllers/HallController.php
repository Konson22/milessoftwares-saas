<?php

namespace App\Http\Controllers;

use App\Enums\ApprovalPolicy;
use App\Enums\BlockReason;
use App\Enums\BookingStatus;
use App\Enums\HallStatus;
use App\Models\Booking;
use App\Models\Equipment;
use App\Models\Hall;
use App\Models\HallBlock;
use App\Models\HallPhoto;
use App\Models\User;
use App\Services\HallAvailability;
use App\Support\Audit;
use App\Support\Clock;
use App\Support\People;
use App\Support\Present;
use App\Support\Settings;
use App\Support\Tenant;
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
 * Halls are never deleted (bookings keep pointing at them): a hall that
 * is no longer used is set Inactive.
 */
class HallController extends Controller
{
    public function index(Request $request, HallAvailability $availability): Response
    {
        $halls = Hall::query()->with('schedules', 'equipment', 'managers')->orderBy('name')->get();
        $now = $availability->now($halls);
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('halls/index', [
            'halls' => $halls->map(fn (Hall $h) => Present::hall($h) + [
                'availability' => $now[$h->id],
                'equipment' => $h->equipment->pluck('name'),
                'managers' => $h->managers->pluck('name'),
                'photo' => ($p = $h->photos()->first()) ? route('halls.photos.show', [$h, $p]) : null,
                'canEdit' => Gate::allows('update', $h),
            ]),
            'canCreate' => Gate::allows('create', Hall::class),
            'canBook' => $user->hasPermission('bookings.create'),
            'canManageEquipment' => $user->hasPermission('halls.manage'),
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('create', Hall::class);

        return Inertia::render('halls/form', [
            'hall' => null,
            ...$this->formOptions(),
            'canAdminister' => true,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', Hall::class);
        $data = $this->validated($request, null, true);

        $hall = DB::transaction(function () use ($data) {
            $hall = Hall::query()->create($data['hall']);
            $this->syncRelations($hall, $data, true);
            Audit::record('hall.created', $hall, null, $data['hall'] + ['managers' => $data['managers'], 'schedule' => $data['schedule'], 'equipment' => $data['equipment']]);

            return $hall;
        });

        return redirect()->route('halls.show', $hall)->with('success', "{$hall->name} created.");
    }

    public function show(Request $request, Hall $hall, HallAvailability $availability): Response
    {
        $hall->load('schedules', 'equipment', 'managers', 'autoApprovers', 'photos');
        /** @var User $user */
        $user = $request->user();

        $upcoming = Booking::query()->with('hall', 'organizer', 'department')->where('hall_id', $hall->id)
            ->whereIn('status', [BookingStatus::Pending->value, BookingStatus::Approved->value])
            ->where('ends_at', '>', now())->orderBy('starts_at')->limit(10)->get();
        $blocks = HallBlock::query()->with('creator')->where('hall_id', $hall->id)
            ->where(fn ($q) => $q->where('ends_at', '>', now()->subDays(30)))
            ->orderByDesc('starts_at')->limit(20)->get();

        return Inertia::render('halls/show', [
            'hall' => Present::hall($hall) + [
                'description' => $hall->description,
                'contact' => ['name' => $hall->contact_name, 'phone' => $hall->contact_phone, 'email' => $hall->contact_email],
                'autoApproveMaxMinutes' => $hall->auto_approve_max_minutes,
                'availability' => $availability->now(collect([$hall]))[$hall->id],
                'hours' => $hall->schedules->map(fn ($s) => ['weekday' => $s->weekday, 'opens' => $s->opens(), 'closes' => $s->closes()]),
                'equipment' => $hall->equipment->map(fn ($e) => ['id' => $e->id, 'name' => $e->name, 'quantity' => (int) $e->pivot->quantity, 'countable' => $e->countable]),
                'managers' => $hall->managers->map(fn ($m) => ['id' => $m->id, 'name' => $m->name, 'email' => $m->email]),
                'autoApprovers' => $hall->autoApprovers->map(fn ($m) => ['id' => $m->id, 'name' => $m->name]),
                'photos' => $hall->photos->map(fn (HallPhoto $p) => ['id' => $p->id, 'caption' => $p->caption, 'url' => route('halls.photos.show', [$hall, $p])]),
            ],
            'upcoming' => $upcoming->map(fn (Booking $b) => Present::booking($b, $user)),
            'blocks' => $blocks->map(fn (HallBlock $b) => [
                'id' => $b->id,
                'reason' => $b->reason->value,
                'reasonLabel' => $b->reason->label(),
                'title' => $b->title,
                'notes' => $b->notes,
                'startsAt' => Clock::dateTime($b->starts_at),
                'endsAt' => Clock::dateTime($b->ends_at),
                'active' => $b->cancelled_at === null,
                'current' => $b->cancelled_at === null && $b->ends_at->isFuture(),
                'by' => $b->creator?->name,
            ]),
            'blockReasons' => collect(BlockReason::cases())->map(fn ($r) => ['value' => $r->value, 'label' => $r->label()]),
            'can' => [
                'update' => Gate::allows('update', $hall),
                'block' => Gate::allows('block', $hall),
                'book' => $user->hasPermission('bookings.create') && $hall->status === HallStatus::Active,
            ],
        ]);
    }

    public function edit(Request $request, Hall $hall): Response
    {
        Gate::authorize('update', $hall);
        $hall->load('schedules', 'equipment', 'managers', 'autoApprovers');

        return Inertia::render('halls/form', [
            'hall' => [
                'id' => $hall->id,
                'name' => $hall->name,
                'code' => $hall->code,
                'description' => $hall->description,
                'location' => $hall->location,
                'capacity' => $hall->capacity,
                'contact_name' => $hall->contact_name,
                'contact_phone' => $hall->contact_phone,
                'contact_email' => $hall->contact_email,
                'status' => $hall->status->value,
                'approval_policy' => $hall->approval_policy->value,
                'auto_approve_max_minutes' => $hall->auto_approve_max_minutes,
                'managers' => $hall->managers->pluck('id'),
                'auto_approvers' => $hall->autoApprovers->pluck('id'),
                'schedule' => $this->scheduleRows($hall),
                'equipment' => $hall->equipment->mapWithKeys(fn ($e) => [$e->id => (int) $e->pivot->quantity]),
            ],
            ...$this->formOptions(),
            'canAdminister' => Gate::allows('administer', $hall),
        ]);
    }

    public function update(Request $request, Hall $hall): RedirectResponse
    {
        Gate::authorize('update', $hall);
        $administer = Gate::allows('administer', $hall);
        $data = $this->validated($request, $hall, $administer);

        DB::transaction(function () use ($hall, $data, $administer) {
            $hall = Hall::query()->lockForUpdate()->findOrFail($hall->id);
            $hall->load('schedules', 'equipment', 'managers');
            $oldRelations = [
                'schedule' => $this->scheduleRows($hall),
                'equipment' => $hall->equipment->mapWithKeys(fn ($e) => [$e->id => (int) $e->pivot->quantity])->all(),
                'managers' => $hall->managers->pluck('id')->all(),
            ];
            $hall->fill($data['hall']);
            [$old, $new] = Audit::diff($hall);
            $hall->save();
            $this->syncRelations($hall, $data, $administer);

            Audit::record('hall.updated', $hall, $old + $oldRelations, $new + [
                'schedule' => $data['schedule'], 'equipment' => $data['equipment'],
                'managers' => $administer ? $data['managers'] : $oldRelations['managers'],
            ]);
        });

        return redirect()->route('halls.show', $hall)->with('success', "{$hall->name} saved.");
    }

    public function addPhoto(Request $request, Hall $hall): RedirectResponse
    {
        Gate::authorize('update', $hall);
        $request->validate([
            'photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096', 'dimensions:max_width=6000,max_height=6000'],
            'caption' => ['nullable', 'string', 'max:120'],
        ]);

        $path = $request->file('photo')->store('halls/'.$hall->id, 'local');
        $photo = $hall->photos()->create(['path' => $path, 'caption' => $request->input('caption'), 'sort_order' => $hall->photos()->count()]);
        Audit::record('hall.photo_added', $hall, null, ['photo_id' => $photo->id, 'caption' => $photo->caption]);

        return back()->with('success', 'Photo added.');
    }

    public function removePhoto(Hall $hall, HallPhoto $photo): RedirectResponse
    {
        Gate::authorize('update', $hall);
        abort_unless($photo->hall_id === $hall->id, 404);
        Storage::disk('local')->delete($photo->path);
        $photo->delete();
        Audit::record('hall.photo_removed', $hall, ['photo_id' => $photo->id], null);

        return back()->with('success', 'Photo removed.');
    }

    /** Photos live on the private disk and are served to signed-in people only. */
    public function photo(Hall $hall, HallPhoto $photo): StreamedResponse
    {
        abort_unless($photo->hall_id === $hall->id && Storage::disk('local')->exists($photo->path), 404);

        return Storage::disk('local')->response($photo->path, null, ['Cache-Control' => 'private, max-age=86400']);
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(): array
    {
        return [
            'equipment' => Equipment::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'countable']),
            'people' => People::all()
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'role' => implode(', ', People::roleNames($u->id)), 'canApprove' => $u->hasPermission('approvals.manage') || $u->hasPermission('approvals.manage_all')])->values(),
            'statuses' => collect(HallStatus::cases())->map(fn ($s) => ['value' => $s->value, 'label' => $s->label()]),
            'policies' => collect(ApprovalPolicy::cases())->map(fn ($p) => ['value' => $p->value, 'label' => $p->label()]),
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
    private function scheduleRows(Hall $hall): array
    {
        $rows = [];
        for ($day = 1; $day <= 7; $day++) {
            $s = $hall->scheduleFor($day);
            $rows[] = ['weekday' => $day, 'open' => $s !== null, 'opens' => $s?->opens() ?? '08:00', 'closes' => $s?->closes() ?? '17:00'];
        }

        return $rows;
    }

    /**
     * @return array{hall: array<string, mixed>, managers: list<int>, auto_approvers: list<int>, schedule: list<array<string, mixed>>, equipment: array<int, int>}
     */
    private function validated(Request $request, ?Hall $hall, bool $administer): array
    {
        $time = ['required_if_accepted:schedule.*.open', 'nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'];
        $v = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'code' => ['required', 'string', 'max:20', 'alpha_dash', Tenant::unique('halls', 'code')->ignore($hall?->id)],
            'description' => ['nullable', 'string', 'max:2000'],
            'location' => ['nullable', 'string', 'max:200'],
            'capacity' => ['required', 'integer', 'min:1', 'max:10000'],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'contact_phone' => ['nullable', 'string', 'max:40'],
            'contact_email' => ['nullable', 'email', 'max:200'],
            'status' => [$administer ? 'required' : 'nullable', Rule::enum(HallStatus::class)],
            'approval_policy' => [$administer ? 'required' : 'nullable', Rule::enum(ApprovalPolicy::class)],
            'auto_approve_max_minutes' => ['nullable', 'integer', 'min:15', 'max:1440'],
            'managers' => ['nullable', 'array'],
            'managers.*' => ['uuid', Rule::in(People::ids())],
            'auto_approvers' => ['nullable', 'array'],
            'auto_approvers.*' => ['uuid', Rule::in(People::ids())],
            'schedule' => ['required', 'array', 'size:7'],
            'schedule.*.weekday' => ['required', 'integer', 'between:1,7', 'distinct'],
            'schedule.*.open' => ['boolean'],
            'schedule.*.opens' => $time,
            'schedule.*.closes' => $time,
            'equipment' => ['nullable', 'array'],
            'equipment.*' => ['integer', 'min:0', 'max:1000'],
        ]);

        foreach ($v['schedule'] as $i => $row) {
            if (! empty($row['open']) && $row['closes'] <= $row['opens']) {
                throw ValidationException::withMessages(["schedule.{$i}.closes" => 'Closing time must be after opening time.']);
            }
        }

        $fields = ['name', 'code', 'description', 'location', 'capacity', 'contact_name', 'contact_phone', 'contact_email'];
        if ($administer) {
            $fields = [...$fields, 'status', 'approval_policy', 'auto_approve_max_minutes'];
        }

        return [
            'hall' => array_intersect_key($v, array_flip($fields)) + ($administer ? ['auto_approve_max_minutes' => $v['auto_approve_max_minutes'] ?? null] : []),
            'managers' => array_values(array_map('intval', $v['managers'] ?? [])),
            'auto_approvers' => array_values(array_map('intval', $v['auto_approvers'] ?? [])),
            'schedule' => array_values(array_filter($v['schedule'], fn ($row) => ! empty($row['open']))),
            'equipment' => array_filter(array_map('intval', $v['equipment'] ?? []), fn (int $q) => $q > 0),
        ];
    }

    /**
     * @param  array{hall: array<string, mixed>, managers: list<int>, auto_approvers: list<int>, schedule: list<array<string, mixed>>, equipment: array<int, int>}  $data
     */
    private function syncRelations(Hall $hall, array $data, bool $administer): void
    {
        if ($administer) {
            $hall->managers()->sync($data['managers']);
            $hall->autoApprovers()->sync($data['auto_approvers']);
        }

        $hall->schedules()->delete();
        foreach ($data['schedule'] as $row) {
            $hall->schedules()->create(['weekday' => $row['weekday'], 'opens_at' => $row['opens'], 'closes_at' => $row['closes']]);
        }

        $hall->equipment()->sync(collect($data['equipment'])->mapWithKeys(fn ($q, $id) => [$id => ['quantity' => $q]])->all());
    }
}
