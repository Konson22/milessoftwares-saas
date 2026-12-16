<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Procurement\Access;
use App\Procurement\Auctions;
use App\Procurement\Categories;
use App\Procurement\Committees;
use App\Procurement\Models\Award;
use App\Procurement\Models\Committee;
use App\Procurement\Models\ConflictDeclaration;
use App\Procurement\Models\EvaluationCriterion;
use App\Procurement\Models\EvaluationScore;
use App\Procurement\Models\PolicyProfile;
use App\Procurement\Models\ProcurementCategory;
use App\Procurement\Models\PurchaseOrder;
use App\Procurement\Models\Quotation;
use App\Procurement\Models\QuotationLine;
use App\Procurement\Models\SourcingEvent;
use App\Procurement\Models\SourcingItem;
use App\Procurement\Models\Supplier;
use App\Procurement\Money;
use App\Procurement\Packages;
use App\Procurement\PolicyProfiles;
use App\Procurement\Sourcing;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Miles\PlatformClient\Money\EntryCurrencies;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Sourcing events, their quotations, evaluation and award.
 */
class SourcingController extends Controller
{
    public function index(Request $request): Response
    {
        $status = $request->string('status')->toString();

        return Inertia::render('sourcing/index', [
            'status' => $status,
            'events' => SourcingEvent::query()->with('requisition:id,number')->withCount(['quotations' => fn ($q) => $q->where('status', 'received')])
                ->when($status !== '', fn ($q) => $q->where('status', $status))
                ->latest()->limit(200)->get()
                ->map(fn (SourcingEvent $e) => [
                    'id' => $e->id, 'number' => $e->number, 'title' => $e->title, 'method' => Sourcing::LABELS[$e->method],
                    'status' => $e->status, 'requisition' => $e->requisition->number,
                    'deadline' => self::time($e->quotes_due_at), 'quotations' => $e->getAttribute('quotations_count'),
                ]),
            'statuses' => SourcingEvent::STATUSES,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'requisition_id' => ['required', 'uuid'],
            'method' => ['required', Rule::in(SourcingEvent::METHODS)],
            'title' => ['nullable', 'string', 'max:255'],
            'quotes_due_at' => ['required', 'date', 'after:now'],
            'method_reason' => ['nullable', 'string', 'max:2000'],
            'category_id' => ['nullable', 'uuid'],
            'policy_profile_id' => ['nullable', 'uuid'],
        ]);
        $event = Sourcing::create(Access::requisition($data['requisition_id']), $data, $this->user());

        return to_route('sourcing.show', $event)->with('success', 'Sourcing event drafted. Invite suppliers and set the evaluation criteria before issuing it.');
    }

    public function show(SourcingEvent $event): Response
    {
        Auctions::finish($event);
        $event->load(['requisition:id,number,title,currency,total_minor', 'items', 'invited', 'criteria']);
        $pricesOpen = $event->pricesOpen();
        $comparison = collect(Sourcing::comparison($event));
        $mine = EvaluationScore::query()->whereIn('quotation_id', $comparison->map(fn ($r) => $r['quotation']->id))->where('evaluator_id', $this->user()->id)->get();
        $award = $event->awards()->with(['supplier:id,name', 'recommender:id,name', 'quotation'])->first();
        $base = Money::base();

        return Inertia::render('sourcing/show', [
            'event' => [
                'id' => $event->id, 'number' => $event->number, 'title' => $event->title, 'description' => $event->getAttribute('description'),
                'method' => $event->method, 'methodLabel' => Sourcing::LABELS[$event->method], 'methodReason' => $event->getAttribute('method_reason'),
                'status' => $event->status, 'statusReason' => $event->getAttribute('status_reason'), 'sealed' => $event->sealed, 'pricesOpen' => $pricesOpen,
                // ADR-0041: the deadline policy fixed at issue, and the recorded opening of sealed bids.
                'latePolicy' => $event->late_policy ?? $event->policy()['late_policy'],
                // ADR-0041 D10: the policy profile it follows, and whether sealing is required.
                'policyProfileId' => $event->policy_profile_id,
                'policyProfile' => $event->policy()['profile'],
                'sealedRequired' => PolicyProfiles::sealedFor($event->method, PolicyProfiles::of($event)),
                // ADR-0041 D5: how offers are compared.
                'evaluationMethod' => $event->evaluation_method ?? 'lowest_compliant',
                // ADR-0041 D7: what it buys, and which suppliers serve that.
                'categoryId' => $event->category_id,
                'category' => $event->category_id !== null ? ProcurementCategory::query()->with('parent')->find($event->category_id)?->path() : null,
                'servingSupplierIds' => $event->category_id !== null ? Categories::suppliersFor($event->category_id) : [],
                'evaluationMethodLabel' => Sourcing::EVALUATION_METHODS[$event->evaluation_method ?? 'lowest_compliant'],
                'financialWeight' => $event->financial_weight,
                'minTechnicalScore' => $event->min_technical_score !== null ? (float) $event->min_technical_score : null,
                'bidsOpenedAt' => self::time($event->bids_opened_at),
                'bidsOpenedBy' => $event->bids_opened_by !== null ? User::query()->whereKey($event->bids_opened_by)->value('name') : null,
                'canOpenBids' => $event->sealed && $event->bids_opened_at === null && in_array($event->status, ['closed', 'evaluation'], true)
                    && Gate::allows('procurement.bids.open'),
                'deliveryLocation' => $event->getAttribute('delivery_location'),
                'quotesDueAt' => self::time($event->quotes_due_at), 'requiredBy' => self::date($event->getAttribute('required_by')),
                'requisition' => ['id' => $event->requisition_id, 'number' => $event->requisition->number, 'title' => $event->requisition->title],
                'items' => $event->items->map(fn (SourcingItem $i) => [
                    'id' => $i->id, 'kind' => $i->kind, 'description' => $i->description, 'specification' => $i->specification,
                    'quantity' => $i->quantity, 'unit' => $i->unit,
                ]),
                'invited' => $event->invited->map(fn (Supplier $s) => ['id' => $s->id, 'name' => $s->name, 'status' => $s->status]),
                'criteria' => $event->criteria->map(fn (EvaluationCriterion $c) => [
                    'id' => $c->id, 'name' => $c->name, 'kind' => $c->kind, 'mandatory' => $c->mandatory, 'maxScore' => $c->max_score,
                    'weight' => $c->weight !== null ? (float) $c->weight : null,
                ]),
            ],
            'baseCurrency' => $base,
            'quotations' => $comparison->map(function (array $row) use ($pricesOpen, $mine) {
                /** @var Quotation $q */
                $q = $row['quotation'];

                return [
                    'id' => $q->id,
                    'supplier' => $q->supplier->name,
                    'supplierId' => $q->supplier_id,
                    'reference' => $q->getAttribute('reference'),
                    'late' => $q->late, 'eligible' => $q->eligible, 'lateReason' => $q->late_reason,
                    'currency' => $q->currency,
                    'rate' => $q->rate_minor === null ? null : Money::major($q->rate_minor, Money::base()),
                    'total' => $pricesOpen ? self::major($q->total_minor, $q->currency) : null,
                    'totalBase' => $pricesOpen ? self::major($q->total_base_minor, Money::base()) : null,
                    'deliveryDays' => $q->delivery_days,
                    'warranty' => $q->getAttribute('warranty'),
                    'paymentTerms' => $q->getAttribute('payment_terms'),
                    'validUntil' => self::date($q->getAttribute('valid_until')),
                    'lines' => $q->lines->map(fn (QuotationLine $l) => [
                        'itemId' => $l->sourcing_item_id, 'compliant' => $l->compliant, 'note' => $l->note,
                        'unitPrice' => $pricesOpen ? self::major($l->unit_price_minor, $q->currency) : null,
                        'amount' => $pricesOpen ? self::major($l->amount_minor, $q->currency) : null,
                    ]),
                    'compliance' => $row['compliance'],
                    'scores' => $row['scores'],
                    'technical' => $row['technical'],
                    'technicalPercent' => $row['technical_percent'],
                    'financialPoints' => $pricesOpen ? $row['financial_points'] : null,
                    'totalPoints' => $pricesOpen ? $row['total_points'] : null,
                    'rank' => $pricesOpen ? $row['rank'] : null,
                    'myScores' => $mine->where('quotation_id', $q->id)->mapWithKeys(fn (EvaluationScore $s) => [$s->criterion_id => ['passed' => $s->passed, 'score' => $s->score, 'note' => $s->getAttribute('note')]]),
                ];
            })->values(),
            'award' => $award === null ? null : [
                'id' => $award->id, 'status' => $award->status, 'supplier' => $award->supplier->name,
                'total' => self::major($award->quotation->total_minor, $award->quotation->currency), 'currency' => $award->quotation->currency,
                'justification' => $award->justification, 'deviationReason' => $award->deviation_reason,
                'recommendedBy' => $award->recommender->name,
                'approval' => $this->approval('award', $award),
                'order' => PurchaseOrder::query()->where('award_id', $award->id)->where('status', '!=', 'cancelled')->first(['id', 'number']),
            ],
            'approval' => $this->approval('sourcing', $event),
            'documents' => $this->documents('sourcing', $event),
            'suppliers' => Supplier::query()->where('status', 'active')->orderBy('name')->get(['id', 'name'])->map(fn ($s) => ['value' => $s->id, 'label' => $s->name]),
            'categories' => Categories::all(true)->map(fn (ProcurementCategory $c) => ['value' => $c->id, 'label' => $c->path()])->all(),
            'committee' => $this->committee($event),
            'policyProfiles' => PolicyProfiles::all(true)->map(fn (PolicyProfile $p) => ['value' => $p->id, 'label' => $p->name])->values()->all(),
            'currencies' => array_column(app(EntryCurrencies::class)->forPage()['currencies'], 'code'),
            // ADR-0044: questions, addenda, revised offers, joined demand, pool and auction.
            'rounds' => SourcingRoundsController::forEvent($event),
            'can' => [
                'manage' => Gate::allows('procurement.sourcing.manage'),
                'evaluate' => Gate::allows('procurement.evaluate'),
                'order' => Gate::allows('procurement.orders.manage'),
                'package' => Gate::any(['procurement.sourcing.manage', 'procurement.audit.view']),
            ],
        ]);
    }

    /**
     * ADR-0041 D6: the event's committee, its members and their declarations,
     * and what the signed-in person may do about them.
     *
     * @return array<string, mixed>
     */
    private function committee(SourcingEvent $event): array
    {
        $user = $this->user();
        $declarations = $event->declarations()->get()->keyBy('user_id');
        $mine = $declarations->get($user->id);
        $members = collect($event->committeeMembers());
        $policy = $event->policy();
        $evaluating = in_array($event->status, ['closed', 'evaluation'], true);

        return [
            'id' => $event->committee_id,
            'name' => $event->committee_id !== null ? Committee::query()->whereKey($event->committee_id)->value('name') : null,
            'fixed' => $event->committee_snapshot !== null,
            'required' => $policy['committee_required'],
            'declarationRequired' => $policy['conflict_declaration'],
            'members' => $members->map(fn (array $m) => [
                'userId' => $m['user_id'], 'name' => $m['name'], 'role' => $m['role'], 'roleLabel' => Committee::ROLES[$m['role']] ?? $m['role'],
                'scores' => in_array($m['role'], Committee::SCORING, true),
                // Whether someone declared, and whether they declared a conflict, is shown; the details only to managers.
                'declaration' => ($d = $declarations->get($m['user_id'])) === null ? null : ['hasConflict' => $d->has_conflict, 'declaredAt' => self::time($d->declared_at)],
            ])->values()->all(),
            // Without a committee: declarations by evaluators.
            'declarations' => Gate::allows('procurement.sourcing.manage') || $members->isEmpty()
                ? $declarations->values()->map(fn (ConflictDeclaration $d) => [
                    'name' => $d->user_name, 'hasConflict' => $d->has_conflict, 'declaredAt' => self::time($d->declared_at),
                    'details' => Gate::allows('procurement.sourcing.manage') ? $d->details : null,
                ])->all()
                : [],
            'options' => $event->status === 'draft' && Gate::allows('procurement.sourcing.manage')
                ? Committees::all(true)->map(fn (Committee $c) => ['value' => $c->id, 'label' => $c->name.' ('.$c->members->count().')'])->values()->all()
                : [],
            'mine' => [
                'role' => Committees::roleOf($event, $user->id),
                'mayDeclare' => Committees::mayDeclare($event, $user) && ! ($mine->has_conflict ?? false),
                'declaration' => $mine === null ? null : ['hasConflict' => $mine->has_conflict, 'details' => $mine->details, 'declaredAt' => self::time($mine->declared_at)],
                'scoringRefusal' => $evaluating ? Committees::scoringRefusal($event, $user) : null,
            ],
        ];
    }

    /**
     * The procurement file (ADR-0041): a ZIP of the summary and every
     * attached file, for sourcing managers and auditors. Recorded.
     */
    public function package(SourcingEvent $event): BinaryFileResponse
    {
        abort_unless(Gate::any(['procurement.sourcing.manage', 'procurement.audit.view']), 403);

        return response()->download(Packages::build($event, $this->user()), Packages::downloadName($event), ['Content-Type' => 'application/zip'])
            ->deleteFileAfterSend();
    }

    public function committeeUpdate(Request $request, SourcingEvent $event): RedirectResponse
    {
        $data = $request->validate(['committee_id' => ['nullable', 'uuid']]);
        Committees::assign($event, $data['committee_id'] ?? null, $this->user());

        return back()->with('success', ($data['committee_id'] ?? null) ? 'Committee chosen. Its members are fixed when the event is issued.' : 'Committee removed.');
    }

    public function declare(Request $request, SourcingEvent $event): RedirectResponse
    {
        $data = $request->validate(['has_conflict' => ['required', 'boolean'], 'details' => ['nullable', 'string', 'max:5000']]);
        $declaration = Committees::declare($event, (bool) $data['has_conflict'], $data['details'] ?? null, $this->user());

        return back()->with('success', $declaration->has_conflict
            ? 'Conflict declared. You will not evaluate this event, and any scores you gave no longer count.'
            : 'Declared: no conflict of interest.');
    }

    public function update(Request $request, SourcingEvent $event): RedirectResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'delivery_location' => ['nullable', 'string', 'max:255'],
            'quotes_due_at' => ['required', 'date'],
            'required_by' => ['nullable', 'date'],
            'sealed' => ['boolean'],
            'category_id' => ['nullable', 'uuid'],
            'policy_profile_id' => ['sometimes', 'nullable', 'uuid'],
            'visibility' => ['sometimes', 'in:invited,open'],
            'questions_due_at' => ['sometimes', 'nullable', 'date'],
            'specifications' => ['nullable', 'array'],
            'specifications.*' => ['nullable', 'string', 'max:5000'],
        ]);
        Sourcing::update($event, $data, $this->user());

        return back()->with('success', 'Saved.');
    }

    public function invite(Request $request, SourcingEvent $event): RedirectResponse
    {
        $data = $request->validate(['supplier_ids' => ['required', 'array', 'min:1'], 'supplier_ids.*' => ['uuid']]);
        Sourcing::invite($event, $data['supplier_ids'], $this->user());

        return back()->with('success', 'Suppliers invited.');
    }

    public function uninvite(SourcingEvent $event, Supplier $supplier): RedirectResponse
    {
        Sourcing::uninvite($event, $supplier, $this->user());

        return back()->with('success', 'Invitation withdrawn.');
    }

    public function criteria(Request $request, SourcingEvent $event): RedirectResponse
    {
        $data = $request->validate([
            'criteria' => ['present', 'array', 'max:30'],
            'criteria.*.name' => ['required', 'string', 'max:255'],
            'criteria.*.kind' => ['required', Rule::in(['pass_fail', 'score'])],
            'criteria.*.mandatory' => ['boolean'],
            'criteria.*.max_score' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'criteria.*.weight' => ['nullable', 'numeric', 'min:0', 'max:100'],
            // ADR-0041 D5.
            'evaluation_method' => ['nullable', Rule::in(array_keys(Sourcing::EVALUATION_METHODS))],
            'financial_weight' => ['nullable', 'integer', 'min:0', 'max:100'],
            'min_technical_score' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);
        Sourcing::setCriteria($event, $data['criteria'], $this->user(), $data);

        return back()->with('success', 'Evaluation criteria saved.');
    }

    public function issue(SourcingEvent $event): RedirectResponse
    {
        Sourcing::issue($event, $this->user());

        return back()->with('success', $event->fresh()?->status === 'issued' ? 'Issued to the invited suppliers.' : 'Submitted for approval.');
    }

    public function decide(Request $request, SourcingEvent $event): RedirectResponse
    {
        $data = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject', 'return'])], 'note' => ['nullable', 'string', 'max:2000']]);
        Sourcing::decide($event, $data['decision'], $data['note'] ?? null, $this->user());

        return back()->with('success', 'Decision recorded.');
    }

    public function storeQuotation(Request $request, SourcingEvent $event): RedirectResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'uuid'],
            'reference' => ['nullable', 'string', 'max:100'],
            'quoted_on' => ['required', 'date'],
            'currency' => ['required', 'string', 'size:3'],
            'discount' => ['nullable'],
            'tax' => ['nullable'],
            'delivery' => ['nullable'],
            'delivery_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'warranty' => ['nullable', 'string', 'max:255'],
            'payment_terms' => ['nullable', 'string', 'max:255'],
            'valid_until' => ['nullable', 'date'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.sourcing_item_id' => ['required', 'uuid'],
            'lines.*.unit_price' => ['required'],
            'lines.*.compliant' => ['boolean'],
            'lines.*.note' => ['nullable', 'string', 'max:255'],
            // ADR-0041 D3: why a late quotation is accepted, when the event's policy allows exceptions.
            'late_reason' => ['nullable', 'string', 'max:2000'],
        ]);
        Sourcing::recordQuotation($event, $data, $this->user());

        return back()->with('success', 'Quotation recorded.');
    }

    public function withdrawQuotation(Request $request, SourcingEvent $event, Quotation $quotation): RedirectResponse
    {
        abort_if($quotation->sourcing_event_id !== $event->id, 404);
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        Sourcing::withdrawQuotation($quotation, $data['reason'], $this->user());

        return back()->with('success', 'Quotation withdrawn.');
    }

    public function close(SourcingEvent $event): RedirectResponse
    {
        Sourcing::close($event, $this->user());

        return back()->with('success', 'Closed: quotations are now fixed.');
    }

    public function openBids(SourcingEvent $event): RedirectResponse
    {
        Sourcing::openBids($event, $this->user());

        return back()->with('success', 'Sealed bids opened. The opening is recorded.');
    }

    public function startEvaluation(SourcingEvent $event): RedirectResponse
    {
        Sourcing::startEvaluation($event, $this->user());

        return back()->with('success', 'Evaluation opened.');
    }

    public function evaluate(Request $request, SourcingEvent $event, Quotation $quotation): RedirectResponse
    {
        abort_if($quotation->sourcing_event_id !== $event->id, 404);
        $data = $request->validate([
            'results' => ['required', 'array'],
            'results.*.passed' => ['nullable', 'boolean'],
            'results.*.score' => ['nullable', 'numeric', 'min:0'],
            'results.*.note' => ['nullable', 'string', 'max:255'],
        ]);
        Sourcing::evaluate($quotation->load('event'), $data['results'], $this->user());

        return back()->with('success', 'Evaluation saved.');
    }

    public function recommend(Request $request, SourcingEvent $event): RedirectResponse
    {
        $data = $request->validate([
            'quotation_id' => ['required', 'uuid'],
            'justification' => ['required', 'string', 'max:5000'],
            'deviation_reason' => ['nullable', 'string', 'max:5000'],
        ]);
        $quotation = Quotation::query()->where('sourcing_event_id', $event->id)->whereKey($data['quotation_id'])->firstOrFail();
        Sourcing::recommend($event, $quotation, $data['justification'], $data['deviation_reason'] ?? null, $this->user());

        return back()->with('success', 'Award recommended for approval.');
    }

    public function decideAward(Request $request, SourcingEvent $event, Award $award): RedirectResponse
    {
        abort_if($award->sourcing_event_id !== $event->id, 404);
        $data = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject', 'return'])], 'note' => ['nullable', 'string', 'max:2000']]);
        Sourcing::decideAward($award, $data['decision'], $data['note'] ?? null, $this->user());

        return back()->with('success', 'Decision recorded.');
    }

    public function withdrawAward(SourcingEvent $event, Award $award): RedirectResponse
    {
        abort_if($award->sourcing_event_id !== $event->id, 404);
        Sourcing::withdrawAward($award->load(['event', 'supplier']), $this->user());

        return back()->with('success', 'Recommendation withdrawn.');
    }

    public function cancel(Request $request, SourcingEvent $event): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        Sourcing::cancel($event, $data['reason'], $this->user());

        return back()->with('success', 'Sourcing event cancelled.');
    }
}
