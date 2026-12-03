<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PresentsWork;
use App\Logbook\AllocationPolicy;
use App\Logbook\AssetCosts;
use App\Logbook\AssetDocuments;
use App\Logbook\AssetQr;
use App\Logbook\Assets;
use App\Logbook\Assignments;
use App\Logbook\Attachments;
use App\Logbook\Departments;
use App\Logbook\Disposals;
use App\Logbook\Member;
use App\Logbook\MemberScopes;
use App\Logbook\Models\AssetDisposal;
use App\Logbook\Models\AssetExpense;
use App\Logbook\Models\AssetTransfer;
use App\Logbook\Models\Branch;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Person;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\Models\ResourceSubcategory;
use App\Logbook\Models\Verification;
use App\Logbook\Models\VerificationItem;
use App\Logbook\Models\WorkFile;
use App\Logbook\Movements;
use App\Logbook\Tasks;
use App\Logbook\Transfers;
use App\Logbook\Verifications;
use App\Models\WorkspaceMember;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * ADR-0034 phase 3 on the web: transfers, disposals, verification counts,
 * asset documents and expenses, QR labels and the cost report.
 */
class AccountabilityController extends Controller
{
    use PresentsWork;

    // ---- Transfers ----

    public function transfers(Request $request): Response
    {
        $tab = $request->validate(['tab' => ['nullable', Rule::in(['to_approve', 'to_dispatch', 'to_receive', 'in_transit', 'disputed', 'open', 'done', 'any'])]])['tab'] ?? 'open';
        $member = Member::current();
        $scope = fn (Builder $q, string $tab) => match ($tab) {
            'to_approve' => $q->where('status', 'requested'),
            'to_dispatch' => $q->where('status', 'approved')->whereNotNull('to_location_id'),
            'to_receive' => $q->where(fn ($w) => $w->where('status', 'in_transit')->orWhere(fn ($a) => $a->where('status', 'approved')->whereNull('to_location_id'))),
            'in_transit' => $q->where('status', 'in_transit'),
            'disputed' => $q->where('status', 'disputed'),
            'open' => $q->whereIn('status', AssetTransfer::OPEN),
            'done' => $q->whereNotIn('status', AssetTransfer::OPEN),
            default => $q,
        };
        $counts = [];
        foreach (['to_approve', 'to_dispatch', 'to_receive', 'disputed', 'open', 'done'] as $name) {
            $counts[$name] = $scope(Transfers::visible(), $name)->count();
        }

        return Inertia::render('transfers/index', [
            'tab' => $tab,
            'counts' => $counts,
            'transfers' => $scope(Transfers::visible(), $tab)->with('resource:id,code,name')->latest('created_at')->paginate(25)->withQueryString()
                ->through(fn ($t) => $t instanceof AssetTransfer ? self::transferRow($t, $member) : []),
            'conditions' => LogResource::CONDITIONS,
            // ADR-0039 B2: several assets in one request.
            'requestOptions' => Transfers::requests($member) ? [
                ...self::scopeOptions(),
                'members' => WorkspaceMember::options(),
                'people' => Person::query()->whereNull('user_id')->whereNotIn('employment_status', Person::INACTIVE)->orderBy('name')
                    ->get(['id', 'name'])->map(fn (Person $p) => ['value' => $p->id, 'label' => $p->name])->values()->all(),
                'assets' => LogResource::query()->where('kind', 'asset')->whereNotIn('lifecycle_stage', ['disposed', 'retired'])
                    ->whereNotIn('id', AssetTransfer::query()->whereIn('status', AssetTransfer::OPEN)->select('resource_id'))
                    ->orderBy('code')->limit(500)->get(['id', 'code', 'name'])->map(fn (LogResource $r) => ['value' => $r->id, 'label' => $r->label()])->values()->all(),
            ] : null,
        ]);
    }

    public function requestTransfer(Request $request, string $resource): RedirectResponse
    {
        $data = $request->validate([
            'to_type' => ['nullable', Rule::in(['user', 'person', 'department', 'location'])],
            'to_id' => ['nullable', 'uuid'],
            'to_location_id' => ['nullable', 'uuid'],
            'reason' => ['required', 'string', 'max:2000'],
            'planned_on' => ['nullable', 'date'],
        ]);
        $transfer = Transfers::request(LogResource::query()->findOrFail($resource), $data, $this->user());

        return back()->with('success', "Transfer {$transfer->reference} requested.");
    }

    public function decideTransfer(Request $request, string $transfer, string $decision): RedirectResponse
    {
        $this->reason($request, 'decision_note');
        $note = $request->validate(['decision_note' => [$decision === 'reject' ? 'required' : 'nullable', 'string', 'max:2000']])['decision_note'] ?? null;
        $transfer = Transfers::find($transfer);
        $transfer = $decision === 'approve' ? Transfers::approve($transfer, $this->user(), $note) : Transfers::reject($transfer, $this->user(), $note);

        return back()->with('success', "{$transfer->reference} ".($decision === 'approve' ? 'approved.' : 'rejected.'));
    }

    public function receiveTransfer(Request $request, string $transfer): RedirectResponse
    {
        $data = $request->validate([
            'received_condition' => ['nullable', Rule::in(array_keys(LogResource::CONDITIONS))], 'received_note' => ['nullable', 'string', 'max:2000'],
            'outcome' => ['nullable', Rule::in(array_keys(AssetTransfer::OUTCOMES))],
        ]);
        $outcome = $data['outcome'] ?? 'received';
        $transfer = Transfers::receive(Transfers::find($transfer), $this->user(), $data['received_condition'] ?? null, $data['received_note'] ?? null, $outcome);

        return back()->with('success', $outcome === 'received'
            ? "{$transfer->reference} received: custody and location updated."
            : "{$transfer->reference} recorded as ".mb_strtolower(AssetTransfer::OUTCOMES[$outcome]).': it stays disputed until resolved.');
    }

    /** ADR-0039 B2: approved transfers leave together, in the carrier's charge. */
    public function dispatchTransfers(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'transfer_ids' => ['required', 'array', 'min:1', 'max:100'], 'transfer_ids.*' => ['uuid'],
            'carrier' => ['required', 'string', 'max:200'], 'expected_arrival_on' => ['nullable', 'date_format:Y-m-d'],
            'dispatch_condition' => ['nullable', Rule::in(array_keys(LogResource::CONDITIONS))], 'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $consignment = Transfers::dispatch($data['transfer_ids'], $data, $this->user());

        return back()->with('success', "Consignment {$consignment->reference} dispatched: ".count($data['transfer_ids']).' asset(s) in transit.');
    }

    public function resolveTransfer(Request $request, string $transfer): RedirectResponse
    {
        $this->reason($request, 'resolution_note');
        $data = $request->validate(['resolution' => ['required', Rule::in(array_keys(AssetTransfer::RESOLUTIONS))], 'resolution_note' => ['required', 'string', 'max:2000']]);
        $transfer = Transfers::resolve(Transfers::find($transfer), $this->user(), $data['resolution'], $data['resolution_note']);

        return back()->with('success', "{$transfer->reference}: ".mb_strtolower(AssetTransfer::RESOLUTIONS[$data['resolution']]).'.');
    }

    /** ADR-0039 B2: one request for several assets going to the same place. */
    public function requestTransfers(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'resource_ids' => ['required', 'array', 'min:1', 'max:100'], 'resource_ids.*' => ['uuid'],
            'to_type' => ['nullable', Rule::in(['user', 'person', 'department', 'location'])], 'to_id' => ['nullable', 'uuid'],
            'to_location_id' => ['nullable', 'uuid'], 'reason' => ['required', 'string', 'max:2000'], 'planned_on' => ['nullable', 'date'],
        ]);
        $references = DB::transaction(fn () => array_map(
            fn (string $id) => Transfers::request(LogResource::query()->findOrFail($id), $data, $this->user())->reference,
            array_values(array_unique($data['resource_ids'])),
        ));

        return back()->with('success', count($references).' transfer(s) requested: '.implode(', ', $references).'.');
    }

    public function cancelTransfer(Request $request, string $transfer): RedirectResponse
    {
        $this->reason($request, 'cancelled_reason');
        $data = $request->validate(['cancelled_reason' => ['required', 'string', 'max:2000']]);
        $transfer = Transfers::cancel(Transfers::find($transfer), $this->user(), $data['cancelled_reason']);

        return back()->with('success', "{$transfer->reference} cancelled.");
    }

    // ---- Disposals ----

    public function requestDisposal(Request $request, string $resource): RedirectResponse
    {
        $data = $request->validate([
            'method' => ['required', Rule::in(array_keys(AssetDisposal::METHODS))],
            'reason' => ['required', 'string', 'max:2000'],
            'proposed_on' => ['nullable', 'date'],
            'stores_data' => ['nullable', 'boolean'],
        ]);
        $disposal = Disposals::request(LogResource::query()->findOrFail($resource), $data, $this->user());

        return back()->with('success', "Disposal {$disposal->reference} requested.");
    }

    public function decideDisposal(Request $request, string $disposal, string $decision): RedirectResponse
    {
        $this->reason($request, 'decision_note');
        $note = $request->validate(['decision_note' => [$decision === 'reject' ? 'required' : 'nullable', 'string', 'max:2000']])['decision_note'] ?? null;
        $disposal = Disposals::find($disposal);
        $disposal = $decision === 'approve' ? Disposals::approve($disposal, $this->user(), $note) : Disposals::reject($disposal, $this->user(), $note);

        return back()->with('success', "{$disposal->reference} ".($decision === 'approve' ? 'approved.' : 'rejected.'));
    }

    public function completeDisposal(Request $request, string $disposal): RedirectResponse
    {
        $data = $request->validate([
            'disposed_on' => ['nullable', 'date'], 'recipient' => ['nullable', 'string', 'max:200'],
            'value' => ['nullable', 'numeric', 'min:0', 'max:999999999999'], 'value_currency' => ['nullable', 'string', 'size:3'],
            'completion_note' => ['nullable', 'string', 'max:2000'],
            'sanitization_method' => ['nullable', Rule::in(array_keys(AssetDisposal::SANITIZATION))], 'sanitization_reference' => ['nullable', 'string', 'max:120'],
            'sanitized_on' => ['nullable', 'date_format:Y-m-d'], 'sanitized_by' => ['nullable', 'string', 'max:160'],
        ]);
        $disposal = Disposals::complete(Disposals::find($disposal), $this->user(), $data);

        return back()->with('success', "{$disposal->reference}: the asset is disposed. Its records are kept.");
    }

    public function cancelDisposal(Request $request, string $disposal): RedirectResponse
    {
        $this->reason($request, 'cancelled_reason');
        $data = $request->validate(['cancelled_reason' => ['required', 'string', 'max:2000']]);
        $disposal = Disposals::cancel(Disposals::find($disposal), $this->user(), $data['cancelled_reason']);

        return back()->with('success', "{$disposal->reference} cancelled.");
    }

    // ---- Verification counts ----

    public function verifications(): Response
    {
        return Inertia::render('verifications/index', [
            'sessions' => Verifications::visible()->latest('created_at')->paginate(25)->through(fn (Verification $v) => self::sessionRow($v)),
            'canStart' => Verifications::verifies(),
            'options' => [
                ...self::scopeOptions(),
                'members' => WorkspaceMember::options(),
                'people' => Person::query()->whereNull('user_id')->whereNotIn('employment_status', Person::INACTIVE)->orderBy('name')
                    ->get(['id', 'name'])->map(fn (Person $p) => ['value' => $p->id, 'label' => $p->name])->values()->all(),
                // ADR-0040 O5: by branch and by subcategory too.
                'branches' => Branch::query()->orderByDesc('is_main')->orderBy('name')->get()->filter(fn (Branch $b) => MemberScopes::reachesBranch($b->id))
                    ->map(fn (Branch $b) => ['value' => $b->id, 'label' => $b->name])->values()->all(),
                'subcategories' => ResourceSubcategory::query()->where('active', true)->orderBy('name')->get()
                    ->map(fn (ResourceSubcategory $s) => ['value' => $s->id, 'label' => $s->name, 'categoryId' => $s->category_id])->values()->all(),
            ],
        ]);
    }

    public function startVerification(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'], 'location_id' => ['nullable', 'uuid'], 'department_id' => ['nullable', 'uuid'],
            'category_id' => ['nullable', 'uuid'], 'notes' => ['nullable', 'string', 'max:5000'],
            'due_on' => ['nullable', 'date_format:Y-m-d'], 'officer_ids' => ['nullable', 'array', 'max:20'], 'officer_ids.*' => ['uuid'],
            'holder_type' => ['nullable', Rule::in(['user', 'person'])], 'holder_id' => ['nullable', 'uuid'], 'all_assets' => ['nullable', 'boolean'],
            'branch_id' => ['nullable', 'uuid'], 'subcategory_id' => ['nullable', 'uuid'],
        ]);
        $session = Verifications::start($data, $this->user());

        return to_route('verifications.show', $session->id)->with('success', "{$session->reference} started.");
    }

    public function verification(string $verification): Response
    {
        $session = Verifications::visible()->findOrFail($verification);
        $branches = Branch::query()->pluck('name', 'id')->all();
        $items = $session->items()->with(['resource.location', 'resource.category:id,name'])->get()
            ->sortBy(fn (VerificationItem $i) => [$i->result === null ? 0 : 1, $i->resource->code])->values();

        return Inertia::render('verifications/show', [
            'session' => self::sessionRow($session),
            'items' => $items->map(fn (VerificationItem $i) => [
                'id' => $i->id, 'resourceId' => $i->resource_id, 'label' => $i->resource->label(), 'category' => $i->resource->category?->name,
                'location' => $i->resource->location?->path(), 'expected' => $i->expected, 'result' => $i->result, 'condition' => $i->condition,
                'seenLocation' => $i->seen_location_id !== null ? Location::query()->find($i->seen_location_id)?->path() : null,
                'note' => $i->note, 'checkedBy' => $i->checked_by !== null ? Tasks::name($i->checked_by) : null, 'exceptionId' => $i->exception_id,
                'expectedLocation' => $i->expected_location, 'expectedHolder' => $i->expected_holder, 'expectedCondition' => $i->expected_condition,
                'seenHolder' => $i->seen_holder, 'scanCount' => $i->scan_count,
                // ADR-0040 O5: expected and actual branch, expected assignment and custodian, photo.
                'expectedBranch' => $branches[(string) $i->expected_branch_id] ?? null, 'seenBranch' => $branches[(string) $i->seen_branch_id] ?? null,
                'branchMismatch' => $i->seen_branch_id !== null && $i->expected_branch_id !== null && $i->seen_branch_id !== $i->expected_branch_id,
                'expectedAssignment' => Movements::SIDES[$i->expected_assignment ?? ''] ?? null, 'expectedCustodian' => $i->expected_custodian,
                'photoUrl' => $i->photo_path !== null ? route('verifications.items.photo', [$session->id, $i->id]) : null,
                'resolution' => $i->resolution, 'resolutionNote' => $i->resolution_note,
                'resolvedBy' => $i->resolved_by !== null ? Tasks::name($i->resolved_by) : null,
                'canResolve' => $i->resolution === 'pending' && Verifications::resolves() && $i->checked_by !== $this->user()->id,
            ])->all(),
            'results' => Verification::RESULTS,
            'conditions' => LogResource::CONDITIONS,
            'locations' => self::scopeOptions()['locations'],
            'canWork' => $session->status === 'open' && Verifications::verifies(),
            'pending' => $items->where('resolution', 'pending')->count(),
            'history' => self::history('verification', $session->id),
        ]);
    }

    public function checkItem(Request $request, string $verification, string $item): RedirectResponse
    {
        $session = Verifications::visible()->findOrFail($verification);
        $row = VerificationItem::query()->where('verification_id', $session->id)->findOrFail($item);
        $data = $request->validate([
            'result' => ['required', Rule::in(array_keys(Verification::RESULTS))], 'condition' => ['nullable', Rule::in(array_keys(LogResource::CONDITIONS))],
            'seen_location_id' => ['nullable', 'uuid'], 'note' => ['nullable', 'string', 'max:500'], 'seen_holder' => ['nullable', 'string', 'max:200'],
            'photo' => ['nullable', 'image', 'max:8192'],
        ]);
        Verifications::check($session, $row, $data, $this->user());

        return back();
    }

    /** ADR-0040 O5: a verification photo, to whoever sees the count. */
    public function itemPhoto(string $verification, string $item): StreamedResponse
    {
        $session = Verifications::visible()->findOrFail($verification);
        $row = VerificationItem::query()->where('verification_id', $session->id)->whereNotNull('photo_path')->findOrFail($item);

        return Storage::disk(Attachments::DISK)->response((string) $row->photo_path, 'verification-'.$row->id.'.'.pathinfo((string) $row->photo_path, PATHINFO_EXTENSION));
    }

    public function addFound(Request $request, string $verification): RedirectResponse
    {
        $session = Verifications::visible()->findOrFail($verification);
        $data = $request->validate(['code' => ['required', 'string', 'max:64']]);
        $item = Verifications::addFound($session, $data['code'], $this->user());

        return back()->with('success', $item->expected ? 'Already on the list.' : 'Added as found here.');
    }

    public function closeVerification(Request $request, string $verification): RedirectResponse
    {
        $session = Verifications::visible()->findOrFail($verification);
        $data = $request->validate(['notes' => ['nullable', 'string', 'max:5000']]);
        $session = Verifications::close($session, $this->user(), $data['notes'] ?? null);

        return back()->with('success', "{$session->reference} closed. Discrepancies wait for approval before any record changes.");
    }

    /** ADR-0039 C3: a scan during a count; a repeated scan is reported, never counted twice. */
    public function scanVerification(Request $request, string $verification): RedirectResponse
    {
        $session = Verifications::visible()->findOrFail($verification);
        $data = $request->validate(['code' => ['required', 'string', 'max:300']]);
        $result = Verifications::scan($session, $data['code'], $this->user());
        $label = LogResource::query()->find($result['item']->resource_id)?->label();

        return back()->with($result['duplicate'] ? 'error' : 'success', $result['duplicate']
            ? "Duplicate scan: {$label} was already scanned in this count."
            : ($result['item']->expected ? "{$label} verified." : "{$label} was not expected here: added as unexpected."));
    }

    public function resolveDiscrepancy(Request $request, string $verification, string $item, string $decision): RedirectResponse
    {
        $this->reason($request, 'resolution_note');
        $session = Verifications::visible()->findOrFail($verification);
        $row = VerificationItem::query()->where('verification_id', $session->id)->findOrFail($item);
        Verifications::resolve($row, $decision, $request->string('resolution_note')->toString() ?: null, $this->user());

        return back()->with('success', $decision === 'approve' ? 'Correction approved and recorded.' : 'Correction rejected: records stay as they are.');
    }

    // ---- Documents, expenses, labels ----

    public function describeDocument(Request $request, string $file): RedirectResponse
    {
        $data = $request->validate([
            'doc_type' => ['nullable', Rule::in(array_keys(AssetDocuments::TYPES))], 'doc_reference' => ['nullable', 'string', 'max:80'],
            'issued_on' => ['nullable', 'date'], 'expires_on' => ['nullable', 'date'],
        ]);
        $file = WorkFile::query()->whereNotNull('resource_id')->findOrFail($file);
        Assets::find((string) $file->resource_id);
        AssetDocuments::describe($file, $data, $this->user());

        return back()->with('success', 'Document details saved.');
    }

    public function storeExpense(Request $request, string $resource): RedirectResponse
    {
        $data = $request->validate([
            'spent_on' => ['required', 'date'], 'category' => ['required', Rule::in(array_keys(AssetExpense::CATEGORIES))],
            'description' => ['required', 'string', 'max:300'], 'amount' => ['required', 'numeric', 'min:0', 'max:999999999999'],
            'currency' => ['required', 'string', 'size:3'], 'supplier' => ['nullable', 'string', 'max:160'], 'reference' => ['nullable', 'string', 'max:80'],
        ]);
        AssetCosts::addExpense(LogResource::query()->findOrFail($resource), $data, $this->user());

        return back()->with('success', 'Expense recorded.');
    }

    public function destroyExpense(string $expense): RedirectResponse
    {
        AssetCosts::removeExpense(AssetExpense::query()->findOrFail($expense), $this->user());

        return back()->with('success', 'Expense removed.');
    }

    /** Printable QR labels for the chosen assets (or all of a category). */
    public function labels(Request $request): Response
    {
        abort_unless(Gate::allows('manage-assets'), 403);
        $data = $request->validate([
            'ids' => ['nullable', 'array', 'max:200'], 'ids.*' => ['uuid'], 'category' => ['nullable', 'uuid'], 'location' => ['nullable', 'uuid'],
        ]);
        // ADR-0039 C2: bulk sheets by category or place, within the member's branch reach.
        $places = isset($data['location']) ? Verifications::under($data['location']) : null;
        $assets = Assets::visible()->where('kind', 'asset')->whereNotIn('lifecycle_stage', ['disposed'])
            ->when(isset($data['ids']), fn (Builder $q) => $q->whereIn('id', $data['ids']))
            ->when(isset($data['category']), fn (Builder $q) => $q->where('category_id', $data['category']))
            ->when($places !== null, fn (Builder $q) => $q->whereIn('location_id', $places))
            ->orderBy('code')->limit(300)->get();

        return Inertia::render('resources/labels', [
            'labels' => $assets->map(fn (LogResource $r) => [
                'id' => $r->id, 'code' => $r->code, 'name' => $r->name,
                'url' => route('scan', ['token' => AssetQr::token($r)]),
            ])->values()->all(),
            'categories' => ResourceCategory::query()->where('active', true)->orderBy('sort')->get(['id', 'name'])
                ->map(fn ($c) => ['value' => $c->id, 'label' => $c->name])->values()->all(),
            'locations' => Location::query()->where('active', true)->get()->map(fn (Location $l) => ['value' => $l->id, 'label' => $l->path()])
                ->sortBy('label')->values()->all(),
            'category' => $data['category'] ?? '',
            'location' => $data['location'] ?? '',
        ]);
    }

    public function replaceLabel(string $resource): RedirectResponse
    {
        abort_unless(Gate::allows('manage-assets'), 403);
        AssetQr::replace(LogResource::query()->findOrFail($resource), $this->user());

        return back()->with('success', 'New label made: print it; the old one no longer opens the asset.');
    }

    /** ADR-0039 C2: the scan page (scanner, camera or typing). */
    public function scanner(): Response
    {
        return Inertia::render('resources/scan');
    }

    /**
     * What a scan or typed code names: a label address or token, an asset
     * ID, a barcode or a serial number, among the assets the member reaches.
     */
    public function lookup(Request $request): JsonResponse
    {
        $term = trim((string) $request->validate(['q' => ['required', 'string', 'max:300']])['q']);
        if (preg_match('~/a/([A-Za-z0-9]{24,40})(?:[/?#]|$)~', $term, $m) === 1) {
            $term = $m[1];
        }
        $byToken = AssetQr::find($term);
        $lower = mb_strtolower($term);
        $matches = $byToken !== null
            ? Assets::visible()->whereKey($byToken->id)->get()
            : Assets::visible()->where('kind', 'asset')->where(fn (Builder $q) => $q->whereRaw('lower(code) = ?', [$lower])
                ->orWhereRaw('lower(barcode) = ?', [$lower])->orWhereRaw('lower(serial_number) = ?', [$lower]))->limit(10)->get();
        if ($matches->isEmpty()) {
            return response()->json(['message' => 'No asset you can open has this code.'], 404);
        }

        return response()->json(['matches' => $matches->map(fn (LogResource $r) => [
            'id' => $r->id, 'label' => $r->label(), 'url' => route('resources.show', $r->id),
        ])->values()->all()]);
    }

    /** A scanned label: after sign-in and inside this workspace only. */
    public function scan(string $token): RedirectResponse
    {
        $resource = AssetQr::find($token);
        abort_if($resource === null || ! Assets::reaches($resource->id), 404, 'This label does not belong to an asset you can open here.');

        return to_route('resources.show', $resource->id);
    }

    public function costs(Request $request): Response
    {
        abort_unless(Gate::any(['logbook.reports.view', 'logbook.assets.manage', 'logbook.manage']), 403);
        $filters = $request->validate(['category' => ['nullable', 'uuid'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);

        return Inertia::render('reports/costs', [
            'filters' => ['category' => $filters['category'] ?? '', 'from' => $filters['from'] ?? '', 'to' => $filters['to'] ?? ''],
            'rows' => AssetCosts::report($filters),
            'totals' => AssetCosts::totals(null, $filters['from'] ?? null, $filters['to'] ?? null),
            'categories' => ResourceCategory::query()->orderBy('sort')->get(['id', 'name'])->map(fn ($c) => ['value' => $c->id, 'label' => $c->name])->values()->all(),
        ]);
    }

    /**
     * The asset page's phase 3 parts.
     *
     * @return array<string, mixed>
     */
    public static function forAsset(LogResource $resource): array
    {
        $member = Member::current();
        $open = AssetTransfer::query()->where('resource_id', $resource->id)->whereIn('status', AssetTransfer::OPEN)->first();
        $disposal = AssetDisposal::query()->where('resource_id', $resource->id)->latest('created_at')->first();
        $canTransfer = Transfers::requests($member) && $open === null && ! in_array($resource->lifecycle_stage, ['disposed', 'retired'], true);

        return [
            'targets' => $canTransfer ? [
                'user' => WorkspaceMember::options(),
                'person' => Person::query()->whereNull('user_id')->whereNotIn('employment_status', Person::INACTIVE)->orderBy('name')->get(['id', 'name'])
                    ->map(fn (Person $p) => ['value' => $p->id, 'label' => $p->name])->values()->all(),
                'department' => self::scopeOptions()['departments'],
                'location' => self::scopeOptions()['locations'],
            ] : null,
            'transfers' => AssetTransfer::query()->where('resource_id', $resource->id)->latest('created_at')->limit(30)->get()
                ->map(fn (AssetTransfer $t) => self::transferRow($t->setRelation('resource', $resource), $member))->values()->all(),
            'openTransfer' => $open?->id,
            'disposal' => $disposal === null ? null : [
                'id' => $disposal->id, 'reference' => $disposal->reference, 'method' => AssetDisposal::METHODS[$disposal->method], 'status' => $disposal->status,
                'statusLabel' => AssetDisposal::STATUSES[$disposal->status], 'reason' => $disposal->reason,
                'requestedBy' => Tasks::name($disposal->requested_by), 'decidedBy' => $disposal->decided_by !== null ? Tasks::name($disposal->decided_by) : null,
                'decisionNote' => $disposal->decision_note, 'disposedOn' => $disposal->disposed_on?->toDateString(), 'recipient' => $disposal->recipient,
                'value' => $disposal->value, 'valueCurrency' => $disposal->value_currency,
                'storesData' => $disposal->stores_data,
                'sanitization' => $disposal->sanitization_method !== null ? AssetDisposal::SANITIZATION[$disposal->sanitization_method] : null,
                'sanitizationReference' => $disposal->sanitization_reference, 'sanitizedOn' => $disposal->sanitized_on?->toDateString(),
                'sanitizedBy' => $disposal->sanitized_by,
                'canDecide' => $disposal->status === 'requested' && Disposals::approves($member) && $disposal->requested_by !== $member->id,
                'canComplete' => $disposal->status === 'approved' && Disposals::approves($member),
                'canCancel' => in_array($disposal->status, AssetDisposal::OPEN, true) && ($disposal->requested_by === $member->id || Disposals::approves($member)),
            ],
            'expenses' => AssetExpense::query()->where('resource_id', $resource->id)->orderByDesc('spent_on')->limit(100)->get()
                ->map(fn (AssetExpense $e) => [
                    'id' => $e->id, 'spentOn' => $e->spent_on->toDateString(), 'category' => AssetExpense::CATEGORIES[$e->category] ?? $e->category,
                    'description' => $e->description, 'amount' => $e->amount, 'currency' => $e->currency, 'supplier' => $e->supplier, 'reference' => $e->reference,
                ])->values()->all(),
            'costTotals' => AssetCosts::totals([$resource->id]),
            'expenseCategories' => AssetExpense::CATEGORIES,
            'documentTypes' => AssetDocuments::TYPES,
            'disposalMethods' => AssetDisposal::METHODS,
            'can' => [
                'transfer' => $canTransfer,
                'dispose' => Disposals::requests($member) && $resource->lifecycle_stage !== 'disposed' && ($disposal === null || ! in_array($disposal->status, AssetDisposal::OPEN, true)),
                'costs' => Gate::any(['logbook.assets.manage', 'logbook.manage', 'logbook.reports.view']),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function transferRow(AssetTransfer $t, Member $member): array
    {
        return [
            'id' => $t->id, 'reference' => $t->reference, 'status' => $t->status, 'statusLabel' => AssetTransfer::STATUSES[$t->status],
            'resource' => ['id' => $t->resource->id, 'label' => $t->resource->label()],
            'from' => trim(($t->from_holder ?? '').($t->from_location_id !== null ? ' at '.(Location::query()->find($t->from_location_id)?->path() ?? '') : '')) ?: '—',
            'to' => Transfers::destination($t), 'reason' => $t->reason, 'plannedOn' => $t->planned_on?->toDateString(),
            'requestedBy' => Tasks::name($t->requested_by), 'createdAt' => self::moment($t->created_at),
            'decidedBy' => $t->decided_by !== null ? Tasks::name($t->decided_by) : null, 'decisionNote' => $t->decision_note,
            'receivedBy' => $t->received_by !== null ? Tasks::name($t->received_by) : null, 'receivedAt' => self::moment($t->received_at),
            'receivedCondition' => $t->received_condition, 'receivedNote' => $t->received_note, 'cancelledReason' => $t->cancelled_reason,
            'needsDispatch' => Transfers::needsDispatch($t), 'consignment' => $t->consignment?->reference, 'carrier' => $t->consignment?->carrier,
            'dispatchedAt' => self::moment($t->dispatched_at), 'expectedArrival' => $t->consignment?->expected_arrival_on?->toDateString(),
            'outcome' => $t->receipt_outcome, 'outcomeLabel' => $t->receipt_outcome !== null ? AssetTransfer::OUTCOMES[$t->receipt_outcome] : null,
            'resolution' => $t->resolution !== null ? AssetTransfer::RESOLUTIONS[$t->resolution] : null, 'resolutionNote' => $t->resolution_note,
            'resolutions' => $t->status === 'disputed' ? array_intersect_key(AssetTransfer::RESOLUTIONS, array_flip(match ($t->receipt_outcome) {
                'damaged' => ['accepted_damaged', 'returned_to_source'], 'missing' => ['received_late', 'lost'], default => ['received_late', 'returned_to_source'],
            })) : [],
            'can' => [
                'decide' => $t->status === 'requested' && Transfers::approves($member) && $t->requested_by !== $member->id,
                'receive' => Transfers::receivable($t) && Transfers::receives($t, $member) && $t->dispatched_by !== $member->id,
                'dispatch' => $t->status === 'approved' && Transfers::requests($member) && ! ($t->to_type === 'user' && $t->to_id === $member->id),
                'resolve' => $t->status === 'disputed' && (Transfers::approves($member) || $member->can('logbook.assets.manage')),
                'cancel' => in_array($t->status, ['requested', 'approved'], true) && ($t->requested_by === $member->id || Transfers::approves($member)),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function sessionRow(Verification $v): array
    {
        $items = $v->items();

        return [
            'id' => $v->id, 'reference' => $v->reference, 'title' => $v->title, 'status' => $v->status,
            'location' => $v->location_id !== null ? Location::query()->find($v->location_id)?->path() : null,
            'department' => $v->department_id !== null ? (Departments::names()[$v->department_id] ?? null) : null,
            'category' => $v->category_id !== null ? ResourceCategory::query()->whereKey($v->category_id)->value('name') : null,
            'startedBy' => Tasks::name($v->started_by), 'createdAt' => self::moment($v->created_at),
            'closedBy' => $v->closed_by !== null ? Tasks::name($v->closed_by) : null, 'closedAt' => self::moment($v->closed_at),
            'total' => (clone $items)->count(), 'checked' => (clone $items)->whereNotNull('result')->count(),
            'summary' => $v->summary, 'notes' => $v->notes,
            'dueOn' => $v->due_on?->toDateString(), 'overdue' => $v->status === 'open' && $v->due_on !== null && $v->due_on->toDateString() < Assignments::today(),
            'officers' => array_map(fn ($id) => Tasks::name((string) $id), $v->officer_ids ?? []),
            'holder' => $v->holder_type !== null && $v->holder_id !== null ? AllocationPolicy::holderName($v->holder_type, $v->holder_id) : null,
            'discrepancies' => (clone $items)->where('resolution', 'pending')->count(),
        ];
    }

    /** @return array{locations: list<array{value: string, label: string}>, departments: list<array{value: string, label: string}>, categories: list<array{value: string, label: string}>} */
    private static function scopeOptions(): array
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
        $categories = [];
        foreach (ResourceCategory::query()->where('active', true)->orderBy('sort')->get(['id', 'name']) as $c) {
            $categories[] = ['value' => (string) $c->id, 'label' => (string) $c->name];
        }

        return ['locations' => $locations, 'departments' => $departments, 'categories' => $categories];
    }

    private function reason(Request $request, string $field): void
    {
        if (! $request->filled($field) && $request->filled('reason')) {
            $request->merge([$field => $request->input('reason')]);
        }
    }
}
