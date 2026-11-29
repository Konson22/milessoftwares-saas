<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PresentsWork;
use App\Logbook\Attachments;
use App\Logbook\Departments;
use App\Logbook\EntryContexts;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogException;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\MeterEvent;
use App\Logbook\Models\RentalAgreement;
use App\Logbook\Models\RentalExtension;
use App\Logbook\Models\RentalItem;
use App\Logbook\Models\RentalParty;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\Models\WorkFile;
use App\Logbook\RentalHandovers;
use App\Logbook\RentalReports;
use App\Logbook\Rentals;
use App\Logbook\Tasks;
use App\Logbook\WorkFiles;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Rentals and hire on the web (ADR-0035 R1): agreements, customers and
 * providers, reservations, extensions and documents. No amounts anywhere.
 */
class RentalController extends Controller
{
    use PresentsWork;

    private const TABS = ['reservations', 'on_hire', 'due', 'awaiting', 'drafts', 'closed', 'any', 'parties'];

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'tab' => ['nullable', Rule::in(self::TABS)],
            'direction' => ['nullable', Rule::in(array_keys(RentalAgreement::DIRECTIONS))],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $tab = $filters['tab'] ?? 'reservations';
        $now = CarbonImmutable::now();
        $scope = fn (Builder $q, string $tab) => match ($tab) {
            'reservations' => $q->where('status', 'reserved'),
            'on_hire' => $q->where('status', 'active'),
            'due' => $q->where('status', 'active')->where('ends_at', '<=', $now->addDays(7)),
            'awaiting' => $q->where('status', 'returned'),
            'drafts' => $q->where('status', 'draft'),
            'closed' => $q->whereIn('status', ['closed', 'cancelled']),
            default => $q,
        };
        $base = fn () => Rentals::visible()
            ->when(($filters['direction'] ?? null) !== null, fn (Builder $q) => $q->where('direction', $filters['direction']))
            ->when(($filters['q'] ?? '') !== '', function (Builder $q) use ($filters) {
                $term = '%'.mb_strtolower((string) $filters['q']).'%';
                $q->where(fn (Builder $w) => $w->whereRaw('lower(reference) like ?', [$term])
                    ->orWhereHas('party', fn (Builder $p) => $p->whereRaw('lower(name) like ?', [$term])));
            });
        $counts = [];
        foreach (['reservations', 'on_hire', 'due', 'awaiting', 'drafts'] as $name) {
            $counts[$name] = $scope($base(), $name)->count();
        }
        $counts['parties'] = RentalParty::query()->where('active', true)->count();

        return Inertia::render('rentals/index', [
            'filters' => ['tab' => $tab, 'direction' => $filters['direction'] ?? '', 'q' => $filters['q'] ?? ''],
            'counts' => $counts,
            'agreements' => $tab === 'parties' ? null : $scope($base(), $tab)->with(['party:id,name', 'items.resource:id,code,name'])
                ->orderBy($tab === 'closed' ? 'updated_at' : 'starts_at', $tab === 'closed' ? 'desc' : 'asc')
                ->paginate(25)->withQueryString()->through(fn ($a) => $a instanceof RentalAgreement ? self::agreementRow($a, $now) : []),
            'parties' => $tab === 'parties' ? self::partyRows() : null,
            'labels' => self::labels(),
            'canManage' => Rentals::manages(),
        ]);
    }

    public function create(Request $request): Response
    {
        abort_unless(Rentals::manages(), 403);
        $data = $request->validate(['resource' => ['nullable', 'uuid'], 'direction' => ['nullable', Rule::in(array_keys(RentalAgreement::DIRECTIONS))]]);

        return Inertia::render('rentals/form', [
            'agreement' => null,
            'initial' => ['resource_ids' => isset($data['resource']) ? [$data['resource']] : [], 'direction' => $data['direction'] ?? 'outbound'],
            ...self::formOptions(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $agreement = Rentals::create($this->agreementInput($request), $this->user());

        return to_route('rentals.show', $agreement->id)->with('success', "{$agreement->reference} drafted. Reserve it to hold the assets.");
    }

    public function show(string $rental): Response
    {
        $agreement = Rentals::find($rental);
        $agreement->load(['party', 'items.resource.location', 'extensions']);
        $now = CarbonImmutable::now();
        $manages = Rentals::manages();

        return Inertia::render('rentals/show', [
            'agreement' => [
                ...self::agreementRow($agreement, $now),
                'terms' => $agreement->terms,
                'maintenanceBy' => $agreement->maintenance_by,
                'maintenanceNote' => $agreement->maintenance_note,
                'pickupLocation' => $agreement->pickup_location_id !== null ? Location::query()->find($agreement->pickup_location_id)?->path() : null,
                'returnLocation' => $agreement->return_location_id !== null ? Location::query()->find($agreement->return_location_id)?->path() : null,
                'department' => $agreement->department_id !== null ? (Departments::names()[$agreement->department_id] ?? null) : null,
                'createdBy' => Tasks::name($agreement->created_by),
                'reservedBy' => $agreement->reserved_by !== null ? Tasks::name($agreement->reserved_by) : null,
                'cancelledReason' => $agreement->cancelled_reason,
                'endsAtInput' => Rentals::inputValue($agreement->ends_at),
                'revision' => $agreement->revision,
                'party' => self::partyRow($agreement->party),
            ],
            'items' => $agreement->items->map(fn (RentalItem $i) => self::itemRow($i, $agreement))->values()->all(),
            // ADR-0037 A12: entries started from each item while it was out.
            'itemEntries' => (object) EntryContexts::entriesFor('rental_item', $agreement->items->pluck('id')->all()),
            'canRecord' => Gate::allows('logbook.entries.create'),
            'issues' => LogException::query()->where('rental_agreement_id', $agreement->id)->latest('created_at')->get()
                ->map(fn (LogException $e) => ['id' => $e->id, 'reference' => $e->reference, 'title' => $e->title, 'status' => $e->status,
                    'open' => in_array($e->status, LogException::OPEN, true), 'severity' => $e->severity])->values()->all(),
            'maintenance' => self::maintenanceDuring($agreement),
            'conditions' => LogResource::CONDITIONS,
            'severities' => array_combine(LogException::SEVERITIES, array_map('ucfirst', LogException::SEVERITIES)),
            'restrictions' => LogException::RESTRICTIONS,
            'extensions' => $agreement->extensions->sortByDesc('created_at')->map(fn (RentalExtension $e) => [
                'id' => $e->id, 'from' => Rentals::local($e->previous_ends_at), 'to' => Rentals::local($e->new_ends_at),
                'reason' => $e->reason, 'by' => Tasks::name($e->extended_by), 'at' => self::moment($e->created_at),
            ])->values()->all(),
            'files' => WorkFile::query()->where('rental_agreement_id', $agreement->id)->latest()->get()->map(fn (WorkFile $f) => WorkFiles::row($f))->values()->all(),
            'history' => self::history('rental', $agreement->id),
            'labels' => self::labels(),
            'can' => [
                'edit' => $manages && in_array($agreement->status, RentalAgreement::EDITABLE, true),
                'reserve' => $manages && $agreement->status === 'draft',
                'cancel' => $manages && in_array($agreement->status, RentalAgreement::EDITABLE, true),
                'extend' => $manages && in_array($agreement->status, RentalAgreement::HOLDING, true),
                'files' => $manages && ! in_array($agreement->status, ['closed', 'cancelled'], true),
                'handover' => RentalHandovers::hands() && in_array($agreement->status, ['reserved', 'active'], true),
                'return' => RentalHandovers::hands() && $agreement->status === 'active',
                'report' => RentalHandovers::hands() && in_array($agreement->status, ['active', 'returned'], true),
                'verify' => RentalHandovers::closes() && in_array($agreement->status, ['active', 'returned'], true),
                'close' => RentalHandovers::closes() && $agreement->status === 'returned'
                    && $agreement->items->every(fn (RentalItem $i) => $i->verified_at !== null),
            ],
            'me' => auth()->id(),
            'closedBy' => $agreement->closed_by !== null ? Tasks::name($agreement->closed_by) : null,
            'closingNote' => $agreement->closing_note,
        ]);
    }

    public function edit(string $rental): Response
    {
        abort_unless(Rentals::manages(), 403);
        $agreement = Rentals::find($rental);
        abort_unless(in_array($agreement->status, RentalAgreement::EDITABLE, true), 404);

        return Inertia::render('rentals/form', [
            'agreement' => ['id' => $agreement->id, 'reference' => $agreement->reference, 'status' => $agreement->status, 'revision' => $agreement->revision],
            'initial' => [
                'direction' => $agreement->direction, 'party_id' => $agreement->party_id,
                'starts_at' => Rentals::inputValue($agreement->starts_at), 'ends_at' => Rentals::inputValue($agreement->ends_at),
                'terms' => $agreement->terms ?? '', 'maintenance_by' => $agreement->maintenance_by, 'maintenance_note' => $agreement->maintenance_note ?? '',
                'pickup_location_id' => $agreement->pickup_location_id ?? '', 'return_location_id' => $agreement->return_location_id ?? '',
                'department_id' => $agreement->department_id ?? '', 'responsible_id' => $agreement->responsible_id ?? '',
                'remind_days_before' => (string) $agreement->remind_days_before,
                'resource_ids' => $agreement->items()->pluck('log_resource_id')->map(fn ($id) => (string) $id)->all(),
            ],
            ...self::formOptions(),
        ]);
    }

    public function update(Request $request, string $rental): RedirectResponse
    {
        $agreement = Rentals::update(Rentals::find($rental), [...$this->agreementInput($request), 'revision' => $request->input('revision')], $this->user());

        return to_route('rentals.show', $agreement->id)->with('success', "{$agreement->reference} saved.");
    }

    public function reserve(string $rental): RedirectResponse
    {
        $agreement = Rentals::reserve(Rentals::find($rental), $this->user());

        return back()->with('success', "{$agreement->reference} reserved: its assets are held for the period.");
    }

    public function cancel(Request $request, string $rental): RedirectResponse
    {
        $reason = $request->input('cancelled_reason', $request->input('reason'));
        $agreement = Rentals::cancel(Rentals::find($rental), is_string($reason) ? $reason : null, $this->user());

        return back()->with('success', "{$agreement->reference} cancelled.");
    }

    public function extend(Request $request, string $rental): RedirectResponse
    {
        $data = $request->validate(['new_ends_at' => ['required', 'string', 'max:20'], 'reason' => ['required', 'string', 'max:2000']]);
        $agreement = Rentals::extend(Rentals::find($rental), $data['new_ends_at'], $data['reason'], $this->user());

        return back()->with('success', "{$agreement->reference} now ends ".Rentals::local($agreement->ends_at).'.');
    }

    public function upload(Request $request, string $rental): RedirectResponse
    {
        $agreement = Rentals::find($rental);
        $data = $request->validate([
            'file' => ['required', 'file', 'max:'.Attachments::MAX_KILOBYTES, 'mimes:'.Attachments::MIMES],
            'kind' => ['required', Rule::in(WorkFiles::ASSET_KINDS)],
        ]);
        WorkFiles::add($agreement, $data['kind'], $data['file'], $this->user());

        return back()->with('success', 'File added.');
    }

    public function removeFile(string $file): RedirectResponse
    {
        $file = WorkFile::query()->whereNotNull('rental_agreement_id')->findOrFail($file);
        Rentals::find((string) $file->rental_agreement_id);
        WorkFiles::remove($file, $this->user());

        return back()->with('success', 'File removed.');
    }

    // ---- Handover, return, verification, closing (R2) ----

    public function handover(Request $request, string $rental, string $item): RedirectResponse
    {
        $agreement = Rentals::find($rental);
        $data = $request->validate([
            'handed_over_at' => ['nullable', 'string', 'max:20'], 'reading_measure' => ['nullable', Rule::in(MeterEvent::MEASURES)],
            'opening_reading' => ['nullable', 'numeric', 'min:0', 'max:99999999'], 'condition' => ['required', Rule::in(array_keys(LogResource::CONDITIONS))],
            'note' => ['nullable', 'string', 'max:2000'], 'entry_id' => ['nullable', 'uuid'],
        ]);
        RentalHandovers::handover($agreement, RentalItem::query()->findOrFail($item), $data, $this->user());

        return back()->with('success', 'Handover recorded.');
    }

    public function receive(Request $request, string $rental, string $item): RedirectResponse
    {
        $agreement = Rentals::find($rental);
        $data = $request->validate([
            'returned_at' => ['nullable', 'string', 'max:20'], 'closing_reading' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'condition' => ['required', Rule::in(array_keys(LogResource::CONDITIONS))], 'note' => ['nullable', 'string', 'max:2000'],
            'entry_id' => ['nullable', 'uuid'],
            'damage' => ['nullable', 'array'], 'damage.title' => ['nullable', 'string', 'max:160'], 'damage.description' => ['nullable', 'string', 'max:2000'],
            'damage.severity' => ['nullable', Rule::in(LogException::SEVERITIES)], 'damage.restriction' => ['nullable', Rule::in(array_keys(LogException::RESTRICTIONS))],
        ]);
        RentalHandovers::receive($agreement, RentalItem::query()->findOrFail($item), $data, $this->user());

        return back()->with('success', 'Return recorded. Someone who closes rentals verifies it.');
    }

    public function reportIssue(Request $request, string $rental, string $item): RedirectResponse
    {
        $agreement = Rentals::find($rental);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'], 'description' => ['nullable', 'string', 'max:2000'],
            'severity' => ['nullable', Rule::in(LogException::SEVERITIES)], 'category' => ['nullable', Rule::in(array_keys(LogException::CATEGORIES))],
            'restriction' => ['nullable', Rule::in(array_keys(LogException::RESTRICTIONS))],
        ]);
        $issue = RentalHandovers::reportIssue($agreement, RentalItem::query()->findOrFail($item), $data, $this->user());

        return back()->with('success', "{$issue->reference} raised.");
    }

    public function verify(Request $request, string $rental, string $item): RedirectResponse
    {
        $agreement = Rentals::find($rental);
        $data = $request->validate(['verification_note' => ['nullable', 'string', 'max:2000'], 'override' => ['nullable', 'boolean']]);
        RentalHandovers::verify($agreement, RentalItem::query()->findOrFail($item), $data['verification_note'] ?? null, (bool) ($data['override'] ?? false), $this->user());

        return back()->with('success', 'Return verified.');
    }

    public function close(Request $request, string $rental): RedirectResponse
    {
        $agreement = Rentals::find($rental);
        $note = $request->input('closing_note', $request->input('reason'));
        $agreement = RentalHandovers::close($agreement, is_string($note) ? $note : null, $this->user());

        return back()->with('success', "{$agreement->reference} closed.");
    }

    // ---- Report (R3) ----

    public function report(Request $request): Response
    {
        abort_unless(Rentals::views() && Gate::any(['logbook.reports.view', Rentals::MANAGE, 'logbook.manage']), 403);
        $tz = Workspace::current()->timezone ?? 'UTC';
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'direction' => ['nullable', Rule::in(array_keys(RentalAgreement::DIRECTIONS))], 'category' => ['nullable', 'uuid'],
        ]);
        $filters = [
            'from' => $data['from'] ?? CarbonImmutable::now($tz)->subDays(29)->toDateString(),
            'to' => $data['to'] ?? CarbonImmutable::now($tz)->toDateString(),
            'direction' => $data['direction'] ?? '', 'category' => $data['category'] ?? '',
        ];

        return Inertia::render('reports/rentals', [
            'filters' => $filters,
            'report' => RentalReports::report($filters),
            'tiles' => RentalReports::tiles(),
            'directions' => RentalAgreement::DIRECTIONS,
            'categories' => ResourceCategory::query()->orderBy('sort')->get(['id', 'name'])->map(fn ($c) => ['value' => $c->id, 'label' => $c->name])->values()->all(),
        ]);
    }

    // ---- Customers and providers ----

    public function storeParty(Request $request): RedirectResponse
    {
        $party = Rentals::saveParty(null, $this->partyInput($request), $this->user());

        return back()->with('success', "{$party->name} added.");
    }

    public function updateParty(Request $request, string $party): RedirectResponse
    {
        abort_unless(Rentals::views(), 403);
        $party = Rentals::saveParty(RentalParty::query()->findOrFail($party), $this->partyInput($request), $this->user());

        return back()->with('success', "{$party->name} saved.");
    }

    public function partyActive(Request $request, string $party): RedirectResponse
    {
        abort_unless(Rentals::views(), 403);
        $active = (bool) $request->validate(['active' => ['required', 'boolean']])['active'];
        $party = Rentals::setPartyActive(RentalParty::query()->findOrFail($party), $active, $this->user());

        return back()->with('success', $active ? "{$party->name} restored." : "{$party->name} archived.");
    }

    /**
     * The asset page's Rentals tab.
     *
     * @return array<string, mixed>|null
     */
    public static function forAsset(LogResource $resource): ?array
    {
        if (! Rentals::views()) {
            return null;
        }
        $now = CarbonImmutable::now();
        $agreements = RentalAgreement::query()->whereHas('items', fn (Builder $q) => $q->where('log_resource_id', $resource->id))
            ->with(['party:id,name', 'items.resource:id,code,name'])->orderByDesc('starts_at')->limit(50)->get();

        return [
            'state' => Rentals::stateOf($resource->id, $now),
            'agreements' => $agreements->map(fn (RentalAgreement $a) => self::agreementRow($a, $now))->values()->all(),
            'canCreate' => Rentals::manages() && ! in_array($resource->lifecycle_stage, ['disposed', 'retired'], true),
            'labels' => self::labels(),
        ];
    }

    /** @return array<string, mixed> */
    private static function agreementRow(RentalAgreement $a, CarbonImmutable $now): array
    {
        return [
            'id' => $a->id, 'reference' => $a->reference, 'direction' => $a->direction, 'status' => $a->status,
            'party' => $a->party->name, 'startsAt' => Rentals::local($a->starts_at), 'endsAt' => Rentals::local($a->ends_at),
            'overdue' => $a->overdue($now),
            'dueSoon' => $a->status === 'active' && ! $a->overdue($now) && $a->ends_at->lte($now->addDays(7)),
            'assets' => $a->items->map(fn (RentalItem $i) => $i->resource->label())->values()->all(),
            'responsible' => $a->responsible_id !== null ? Tasks::name($a->responsible_id) : null,
        ];
    }

    /** @return array<string, mixed> */
    private static function itemRow(RentalItem $i, RentalAgreement $a): array
    {
        $usage = $i->opening_reading !== null && $i->closing_reading !== null ? round((float) $i->closing_reading - (float) $i->opening_reading, 2) : null;

        return [
            'id' => $i->id, 'resourceId' => $i->log_resource_id, 'label' => $i->resource->label(),
            'location' => $i->resource->location?->path(), 'condition' => $i->resource->condition,
            'operationalStatus' => $i->resource->operational_status,
            'measure' => $i->reading_measure,
            'handedOverAt' => Rentals::local($i->handed_over_at) ?: null, 'handedOverBy' => $i->handed_over_by !== null ? Tasks::name($i->handed_over_by) : null,
            'openingReading' => $i->opening_reading, 'handoverCondition' => $i->handover_condition, 'handoverNote' => $i->handover_note,
            'handoverEntryId' => $i->handover_entry_id,
            'returnedAt' => Rentals::local($i->returned_at) ?: null, 'returnedBy' => $i->returned_by !== null ? Tasks::name($i->returned_by) : null,
            'returnedById' => $i->returned_by,
            'closingReading' => $i->closing_reading, 'returnCondition' => $i->return_condition, 'returnNote' => $i->return_note,
            'returnEntryId' => $i->return_entry_id, 'usage' => $usage,
            'verifiedAt' => Rentals::local($i->verified_at) ?: null, 'verifiedBy' => $i->verified_by !== null ? Tasks::name($i->verified_by) : null,
            'verificationNote' => $i->verification_note,
            'overdue' => $a->status === 'active' && $i->handed_over_at !== null && $i->returned_at === null && $a->ends_at->isPast(),
        ];
    }

    /**
     * Maintenance on the agreement's assets while they were out (derived, ADR-0035 §2).
     *
     * @return list<array<string, mixed>>
     */
    private static function maintenanceDuring(RentalAgreement $a): array
    {
        $rows = [];
        foreach ($a->items as $item) {
            if ($item->handed_over_at === null) {
                continue;
            }
            $records = Maintenance::query()->where('resource_id', $item->log_resource_id)
                ->where(fn ($q) => $q->where('rental_agreement_id', $a->id)
                    ->orWhereBetween('created_at', [$item->handed_over_at, $item->returned_at ?? CarbonImmutable::now()]))
                ->orderBy('created_at')->get();
            foreach ($records as $m) {
                $rows[] = ['id' => $m->id, 'reference' => $m->reference, 'title' => $m->title, 'status' => $m->status, 'asset' => $item->resource->label()];
            }
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private static function partyRow(RentalParty $p): array
    {
        return [
            'id' => $p->id, 'kind' => $p->kind, 'name' => $p->name, 'contactPerson' => $p->contact_person, 'phone' => $p->phone,
            'email' => $p->email, 'address' => $p->address, 'reference' => $p->reference, 'notes' => $p->notes, 'active' => $p->active,
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function partyRows(): array
    {
        $open = RentalAgreement::query()->whereIn('status', ['draft', 'reserved', 'active', 'returned'])
            ->selectRaw('party_id, count(*) as open')->groupBy('party_id')->pluck('open', 'party_id');
        $rows = [];
        foreach (RentalParty::query()->orderByDesc('active')->orderBy('name')->get() as $p) {
            $rows[] = [...self::partyRow($p), 'openAgreements' => (int) ($open[$p->id] ?? 0)];
        }

        return $rows;
    }

    /** @return array<string, array<string, string>> */
    private static function labels(): array
    {
        return [
            'statuses' => RentalAgreement::STATUSES, 'directions' => RentalAgreement::DIRECTIONS,
            'kinds' => RentalParty::KINDS, 'maintenanceBy' => RentalAgreement::MAINTENANCE_BY,
        ];
    }

    /** @return array<string, mixed> */
    private static function formOptions(): array
    {
        $locations = [];
        foreach (Location::query()->where('active', true)->get() as $l) {
            $locations[] = ['value' => (string) $l->id, 'label' => $l->path()];
        }
        usort($locations, fn ($a, $b) => strcmp($a['label'], $b['label']));
        $departments = [];
        foreach (Departments::names() as $id => $name) {
            $departments[] = ['value' => (string) $id, 'label' => (string) $name];
        }

        return [
            'parties' => RentalParty::query()->where('active', true)->orderBy('name')->get(['id', 'name', 'kind'])
                ->map(fn (RentalParty $p) => ['value' => $p->id, 'label' => $p->name, 'kind' => $p->kind])->values()->all(),
            'assets' => LogResource::query()->where('kind', 'asset')->whereNotIn('lifecycle_stage', ['disposed', 'retired'])->orderBy('code')->limit(1000)->get()
                ->map(fn (LogResource $r) => ['value' => $r->id, 'label' => $r->label(), 'ownership' => $r->ownership_type])->values()->all(),
            'locations' => $locations,
            'departments' => $departments,
            'members' => WorkspaceMember::options(),
            'labels' => self::labels(),
        ];
    }

    /** @return array<string, mixed> */
    private function agreementInput(Request $request): array
    {
        return $request->validate([
            'direction' => ['required', Rule::in(array_keys(RentalAgreement::DIRECTIONS))],
            'party_id' => ['required', 'uuid'],
            'starts_at' => ['required', 'string', 'max:20'],
            'ends_at' => ['required', 'string', 'max:20'],
            'terms' => ['nullable', 'string', 'max:20000'],
            'maintenance_by' => ['nullable', Rule::in(array_keys(RentalAgreement::MAINTENANCE_BY))],
            'maintenance_note' => ['nullable', 'string', 'max:2000'],
            'remind_days_before' => ['nullable', 'integer', 'min:0', 'max:30'],
            'pickup_location_id' => ['nullable', 'uuid'],
            'return_location_id' => ['nullable', 'uuid'],
            'department_id' => ['nullable', 'uuid'],
            'responsible_id' => ['nullable', 'uuid'],
            'resource_ids' => ['nullable', 'array', 'max:50'],
            'resource_ids.*' => ['uuid'],
        ]);
    }

    /** @return array<string, mixed> */
    private function partyInput(Request $request): array
    {
        return $request->validate([
            'kind' => ['required', Rule::in(array_keys(RentalParty::KINDS))],
            'name' => ['required', 'string', 'max:160'],
            'contact_person' => ['nullable', 'string', 'max:160'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'string', 'max:160'],
            'address' => ['nullable', 'string', 'max:300'],
            'reference' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);
    }
}
