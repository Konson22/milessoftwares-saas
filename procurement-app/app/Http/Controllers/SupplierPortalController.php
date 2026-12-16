<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SupplierSession;
use App\Models\User;
use App\Models\Workspace;
use App\Procurement\Auctions;
use App\Procurement\AuditTrail;
use App\Procurement\Clarifications;
use App\Procurement\Documents;
use App\Procurement\Models\Addendum;
use App\Procurement\Models\Clarification;
use App\Procurement\Models\Document;
use App\Procurement\Models\PurchaseOrder;
use App\Procurement\Models\Quotation;
use App\Procurement\Models\SourcingEvent;
use App\Procurement\Models\SourcingItem;
use App\Procurement\Models\Supplier;
use App\Procurement\Models\SupplierContact;
use App\Procurement\Models\SupplierDocumentType;
use App\Procurement\Models\SupplierPool;
use App\Procurement\Models\SupplierPoolMember;
use App\Procurement\Money;
use App\Procurement\Sourcing;
use App\Procurement\SupplierDocuments;
use App\Procurement\SupplierPools;
use App\Procurement\SupplierPortal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Miles\PlatformClient\Money\EntryCurrencies;
use Miles\PlatformClient\PlatformConfig;
use Miles\PlatformClient\SignIn\SignIn;
use Miles\PlatformClient\Tenancy\CurrentTenant;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The supplier portal (ADR-0044 Phases 3–7). A person signs in with their
 * Central account; what they reach is decided here, by the supplier
 * contacts they hold in this workspace, never by workspace membership.
 * Every record is looked up through the acting supplier (404 otherwise),
 * and every change goes through the same domain code staff use.
 */
class SupplierPortalController extends Controller
{
    public function __construct(private readonly SignIn $signIn) {}

    // ── Sign-in ──────────────────────────────────────────────────────────

    public function login(Request $request): RedirectResponse
    {
        abort_unless(SupplierPortal::enabled(), 404);
        $callback = route(app(PlatformConfig::class)->routeName('callback'));

        return redirect()->away($this->signIn->authorizationUrl($request, $callback, 'supplier.signed-in'));
    }

    public function signedIn(Request $request): RedirectResponse
    {
        abort_unless(SupplierPortal::enabled(), 404);
        $tenant = app(CurrentTenant::class)->require();
        $identity = $this->signIn->handedOff($request, $tenant->id);
        abort_if($identity === null, 403, 'Sign-in expired. Please try again.');

        $user = User::query()->find($identity->subject) ?? new User;
        $user->forceFill(['id' => $identity->subject, 'name' => $identity->name, 'email' => $identity->signInName()])->save();
        Auth::guard('supplier')->login($user);
        $request->session()->regenerate();
        $request->session()->put(SupplierSession::TENANT, $tenant->id);
        $request->session()->put(SupplierSession::VERIFIED, $identity->emailVerified);

        $join = $request->session()->pull('supplier.join');
        if (is_string($join)) {
            return redirect()->route('supplier.join', ['token' => $join]);
        }

        return redirect()->intended(route('supplier.home'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('supplier')->logout();
        $request->session()->forget([SupplierSession::TENANT, SupplierSession::VERIFIED, SupplierSession::CURRENT]);
        $request->session()->regenerateToken();

        return redirect()->away($request->getSchemeAndHttpHost().'/');
    }

    /** An invitation link: sign in first, then accept with the invited (verified) address. */
    public function join(Request $request, string $token): RedirectResponse|Response
    {
        abort_unless(SupplierPortal::enabled(), 404);
        $tenant = app(CurrentTenant::class)->require();
        if (Auth::guard('supplier')->guest() || $request->session()->get(SupplierSession::TENANT) !== $tenant->id) {
            $request->session()->put('supplier.join', $token);

            return redirect()->route('supplier.login');
        }
        $user = Auth::guard('supplier')->user();
        assert($user instanceof User);
        try {
            $contact = SupplierPortal::accept($token, $user, (bool) $request->session()->get(SupplierSession::VERIFIED));
        } catch (ValidationException $e) {
            return redirect()->route('supplier.home')->withErrors($e->errors());
        }
        $request->session()->put(SupplierSession::CURRENT, $contact->id);

        return redirect()->route('supplier.home')->with('success', "You now act for {$contact->supplier->name}.");
    }

    public function switch(Request $request): RedirectResponse
    {
        $id = (string) $request->validate(['contact_id' => ['required', 'uuid']])['contact_id'];
        abort_unless(SupplierPortal::contactsOf($this->user()->id)->contains('id', $id), 404);
        $request->session()->put(SupplierSession::CURRENT, $id);

        return redirect()->route('supplier.home');
    }

    // ── Home and registration ────────────────────────────────────────────

    public function home(Request $request): Response
    {
        $contact = $this->contactOrNull($request);
        $settings = Workspace::settings();
        if ($contact === null) {
            return Inertia::render('supplier-portal/home', [
                'company' => null,
                'canRegister' => $settings->supplier_self_registration,
                'emailVerified' => (bool) $request->session()->get(SupplierSession::VERIFIED),
                'types' => Supplier::TYPES,
            ]);
        }
        $supplier = $contact->supplier;
        Auctions::finishDue();

        return Inertia::render('supplier-portal/home', [
            'company' => $this->companyRow($supplier),
            'events' => $this->events($supplier),
            'opportunities' => $this->opportunities($supplier),
            'orders' => PurchaseOrder::query()->where('supplier_id', $supplier->id)->whereNotIn('status', ['draft', 'pending_approval', 'approved', 'rejected'])
                ->latest()->limit(50)->get()->map(fn (PurchaseOrder $o) => [
                    'id' => $o->id, 'number' => $o->number, 'status' => $o->status, 'total' => Money::format($o->total_minor, $o->currency),
                    'issuedAt' => self::date($o->getAttribute('issued_at')), 'acknowledgedAt' => self::date($o->getAttribute('acknowledged_at')),
                ])->all(),
            'canRegister' => false,
            'types' => Supplier::TYPES,
        ]);
    }

    public function register(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in(Supplier::TYPES)],
            'contact_person' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:60'],
            'address' => ['nullable', 'string', 'max:1000'],
            'country' => ['nullable', 'string', 'size:2'],
            'registration_number' => ['nullable', 'string', 'max:120'],
            'tax_number' => ['nullable', 'string', 'max:120'],
            'categories' => ['array', 'max:30'],
            'categories.*' => ['string', 'max:120'],
            'declarations' => ['required', 'array'],
        ]);
        SupplierPortal::register($data, $this->user(), (bool) $request->session()->get(SupplierSession::VERIFIED));
        $request->session()->forget(SupplierSession::CURRENT);

        return redirect()->route('supplier.company')->with('success', 'Registered. Add your documents, then the organization reviews your company.');
    }

    // ── The company ──────────────────────────────────────────────────────

    public function company(Request $request): Response
    {
        $contact = $this->contact($request);
        $supplier = $contact->supplier;

        return Inertia::render('supplier-portal/company', [
            'company' => $this->companyRow($supplier),
            'details' => $supplier->only(['name', 'type', 'contact_person', 'email', 'phone', 'address', 'country', 'registration_number', 'tax_number']),
            'compliance' => array_map(fn (array $row) => [
                'typeId' => $row['type']->id, 'type' => $row['type']->name, 'required' => $row['type']->required, 'expires' => $row['type']->expires,
                'state' => $row['state'], 'expiresOn' => $row['document']?->expires_on?->toDateString(), 'note' => $row['document']?->verification_note,
            ], SupplierDocuments::compliance($supplier)),
            'documentTypes' => SupplierDocuments::types(true)->map(fn ($t) => ['value' => $t->id, 'label' => $t->name, 'expires' => $t->expires])->all(),
            'contacts' => $contact->role === 'admin'
                ? SupplierContact::query()->where('supplier_id', $supplier->id)->where('status', '!=', 'revoked')->orderBy('email')->get()
                    ->map(fn (SupplierContact $c) => ['id' => $c->id, 'email' => $c->email, 'name' => $c->name, 'role' => $c->role, 'status' => $c->status, 'me' => $c->id === $contact->id])->all()
                : null,
            'declarations' => $supplier->declarations,
            'isAdmin' => $contact->role === 'admin',
            'types' => Supplier::TYPES,
        ]);
    }

    public function updateCompany(Request $request): RedirectResponse
    {
        $contact = $this->admin($request);
        $data = $request->validate([
            'contact_person' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:60'],
            'address' => ['nullable', 'string', 'max:1000'],
        ]);
        $supplier = $contact->supplier;
        // Identity (name, registration, tax number) is the organization's to change; contact details are the supplier's.
        DB::transaction(function () use ($supplier, $data) {
            $supplier->fill($data);
            $changes = array_keys($supplier->getDirty());
            $supplier->save();
            AuditTrail::record('supplier.updated', $supplier, $this->user(), ['changed' => $changes, 'via' => 'supplier portal']);
        });

        return back()->with('success', 'Saved.');
    }

    public function declarations(Request $request): RedirectResponse
    {
        $contact = $this->admin($request);
        $data = $request->validate(['declarations' => ['required', 'array']]);
        $declarations = SupplierPortal::declarations($data, $this->user());
        DB::transaction(function () use ($contact, $declarations) {
            $contact->supplier->forceFill(['declarations' => $declarations])->save();
            AuditTrail::record('supplier.declarations', $contact->supplier, $this->user(), ['via' => 'supplier portal']);
        });

        return back()->with('success', 'Declarations recorded.');
    }

    public function uploadDocument(Request $request): RedirectResponse
    {
        $contact = $this->admin($request);
        $data = $request->validate([
            'type_id' => ['required', 'uuid'],
            'file' => ['required', 'file', 'max:20480', 'mimes:'.Documents::MIMES],
            'reference' => ['nullable', 'string', 'max:120'],
            'issued_on' => ['nullable', 'date'],
            'expires_on' => ['nullable', 'date'],
        ]);
        $type = SupplierDocumentType::query()->whereKey($data['type_id'])->firstOrFail();
        SupplierDocuments::upload($contact->supplier, $type, $request->file('file'), $data, $this->user());

        return back()->with('success', "{$type->name} uploaded; the organization verifies it.");
    }

    public function requestQualification(Request $request): RedirectResponse
    {
        SupplierPortal::requestQualification($this->admin($request)->supplier, $this->user());

        return back()->with('success', 'Sent for review.');
    }

    public function inviteContact(Request $request): RedirectResponse
    {
        $contact = $this->admin($request);
        $data = $request->validate(['email' => ['required', 'email', 'max:255'], 'name' => ['nullable', 'string', 'max:255'], 'role' => ['required', Rule::in(array_keys(SupplierContact::ROLES))]]);
        SupplierPortal::invite($contact->supplier, $data['email'], $data['name'] ?? null, $data['role'], $this->user(), $contact);

        return back()->with('success', "Invitation sent to {$data['email']}.");
    }

    public function revokeContact(Request $request, string $contactId): RedirectResponse
    {
        $contact = $this->admin($request);
        $other = SupplierContact::query()->where('supplier_id', $contact->supplier_id)->findOrFail($contactId);
        SupplierPortal::revoke($other, $this->user(), $contact);

        return back()->with('success', 'Removed.');
    }

    // ── Events ───────────────────────────────────────────────────────────

    public function event(Request $request, string $eventId): Response
    {
        $supplier = $this->contact($request)->supplier;
        $event = $this->visibleEvent($supplier, $eventId);
        $invitation = $event->invited()->whereKey($supplier->id)->first();
        $quotation = Quotation::query()->where('sourcing_event_id', $event->id)->where('supplier_id', $supplier->id)->with('lines')->first();
        $mayRevise = $event->round <= 1 || (int) ($invitation?->getAttribute('pivot')->revision_round ?? 0) === $event->round;

        return Inertia::render('supplier-portal/event', [
            'event' => [
                'id' => $event->id, 'number' => $event->number, 'title' => $event->title, 'description' => $event->description,
                'method' => Sourcing::LABELS[$event->method] ?? $event->method, 'status' => $event->status, 'round' => $event->round,
                'deliveryLocation' => $event->delivery_location, 'requiredBy' => self::date($event->getAttribute('required_by')),
                'quotesDueAt' => self::time($event->quotes_due_at), 'questionsDueAt' => self::time($event->questions_due_at),
                'sealed' => (bool) $event->sealed, 'invited' => $invitation !== null,
                'open' => $event->status === 'issued' && now()->lt($event->quotes_due_at) && $mayRevise,
                'canAsk' => $event->status === 'issued' && ($event->questions_due_at === null || $event->questions_due_at->isFuture()),
            ],
            'items' => SourcingItem::query()->where('sourcing_event_id', $event->id)->orderBy('line_no')->get()
                ->map(fn (SourcingItem $i) => $i->only(['id', 'line_no', 'kind', 'description', 'specification', 'quantity', 'unit']))->all(),
            'addenda' => Addendum::query()->where('sourcing_event_id', $event->id)->orderBy('number')->get()
                ->map(fn (Addendum $a) => ['number' => $a->number, 'title' => $a->title, 'body' => $a->body, 'newDueAt' => self::time($a->new_due_at), 'at' => self::time($a->created_at)])->all(),
            'clarifications' => Clarifications::visibleTo($event, $supplier->id)
                ->map(fn (Clarification $c) => ['question' => $c->question, 'answer' => $c->answer, 'mine' => $c->supplier_id === $supplier->id, 'shared' => $c->shared, 'answeredAt' => self::time($c->answered_at)])->values()->all(),
            // The supplier's own offer: its prices, unless they are sealed (stored encrypted, shown to nobody until opening).
            'quotation' => $quotation === null ? null : [
                'id' => $quotation->id, 'status' => $quotation->status, 'revision' => $quotation->revision, 'currency' => $quotation->currency,
                'receivedAt' => self::time($quotation->received_at), 'sealed' => $quotation->sealed_payload !== null,
                'total' => $quotation->sealed_payload !== null ? null : Money::format($quotation->total_minor, $quotation->currency),
                'files' => Documents::for('quotation', $quotation),
            ],
            'currencies' => array_column(app(EntryCurrencies::class)->forPage()['currencies'], 'code'),
            'auction' => in_array($event->getAttribute('auction_status'), ['scheduled', 'running', 'closed'], true) && in_array($supplier->id, Auctions::participants($event), true)
                ? Auctions::board($event, $supplier->id) : null,
        ]);
    }

    public function submitQuotation(Request $request, string $eventId): RedirectResponse
    {
        $supplier = $this->contact($request)->supplier;
        $event = $this->visibleEvent($supplier, $eventId);
        $data = $request->validate([
            'currency' => ['required', 'string', 'size:3'],
            'reference' => ['nullable', 'string', 'max:120'],
            'lines' => ['required', 'array', 'max:500'],
            'lines.*.sourcing_item_id' => ['required', 'uuid'],
            'lines.*.unit_price' => ['required'],
            'lines.*.note' => ['nullable', 'string', 'max:1000'],
            'discount' => ['nullable'], 'tax' => ['nullable'], 'delivery' => ['nullable'],
            'delivery_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'warranty' => ['nullable', 'string', 'max:255'],
            'payment_terms' => ['nullable', 'string', 'max:255'],
            'valid_until' => ['nullable', 'date', 'after:today'],
        ]);
        // The supplier states its offer; compliance is the organization's evaluation.
        $data['lines'] = array_map(fn ($l) => [...$l, 'compliant' => true], $data['lines']);
        Sourcing::recordQuotation($event, [...$data, 'supplier_id' => $supplier->id, 'quoted_on' => now()->toDateString()], $this->user(), 'portal');

        return back()->with('success', $event->sealed ? 'Offer received and sealed until the opening.' : 'Offer received.');
    }

    public function withdrawQuotation(Request $request, string $eventId): RedirectResponse
    {
        $supplier = $this->contact($request)->supplier;
        $event = $this->visibleEvent($supplier, $eventId);
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'max:1000']])['reason'];
        abort_if(now()->gte($event->quotes_due_at), 422, 'The deadline has passed.');
        Sourcing::withdrawQuotation(Quotation::query()->where('sourcing_event_id', $event->id)->where('supplier_id', $supplier->id)->firstOrFail(), $reason, $this->user());

        return back()->with('success', 'Offer withdrawn.');
    }

    public function uploadQuotationFile(Request $request, string $eventId): RedirectResponse
    {
        $supplier = $this->contact($request)->supplier;
        $event = $this->visibleEvent($supplier, $eventId);
        $request->validate(['file' => ['required', 'file', 'max:20480', 'mimes:'.Documents::MIMES]]);
        abort_unless($event->status === 'issued' && now()->lt($event->quotes_due_at), 422, 'The event is not taking offers.');
        $quotation = Quotation::query()->where('sourcing_event_id', $event->id)->where('supplier_id', $supplier->id)->where('status', 'received')->firstOrFail();
        DB::transaction(function () use ($quotation, $request) {
            Documents::attach('quotation', $quotation, $request->file('file'), $this->user());
            AuditTrail::record('quotation.file_added', $quotation->load('supplier', 'event'), $this->user(), ['via' => 'supplier portal']);
        });

        return back()->with('success', 'File attached to your offer.');
    }

    /** The supplier's own files only. */
    public function download(Request $request, string $documentId): StreamedResponse
    {
        $supplier = $this->contact($request)->supplier;
        $document = Document::query()->where('subject_type', 'quotation')
            ->whereIn('subject_id', Quotation::query()->where('supplier_id', $supplier->id)->select('id'))->findOrFail($documentId);

        return Storage::disk('local')->download($document->getAttribute('path'), $document->getAttribute('name'));
    }

    public function ask(Request $request, string $eventId): RedirectResponse
    {
        $supplier = $this->contact($request)->supplier;
        $event = $this->visibleEvent($supplier, $eventId);
        $question = (string) $request->validate(['question' => ['required', 'string', 'max:5000']])['question'];
        Clarifications::ask($event, $supplier, $question, $this->user());

        return back()->with('success', 'Question sent. Answers come here, and by email.');
    }

    public function bid(Request $request, string $eventId): RedirectResponse
    {
        $supplier = $this->contact($request)->supplier;
        $event = $this->visibleEvent($supplier, $eventId);
        $total = $request->validate(['total' => ['required']])['total'];
        Auctions::bid($event, $supplier, $total, $this->user());

        return back()->with('success', 'Bid placed.');
    }

    // ── Orders ───────────────────────────────────────────────────────────

    public function order(Request $request, string $orderId): Response
    {
        $order = $this->order_($request, $orderId);

        return Inertia::render('supplier-portal/order', [
            'order' => [
                'id' => $order->id, 'number' => $order->number, 'status' => $order->status, 'currency' => $order->currency,
                'deliveryDate' => self::date($order->getAttribute('delivery_date')), 'deliveryAddress' => $order->getAttribute('delivery_address'),
                'paymentTerms' => $order->getAttribute('payment_terms'), 'notes' => $order->getAttribute('notes'),
                'total' => Money::format($order->total_minor, $order->currency),
                'acknowledgedAt' => self::time($order->getAttribute('acknowledged_at')), 'acknowledgementNote' => $order->getAttribute('acknowledgement_note'),
            ],
            'lines' => $order->lines()->get()->map(fn ($l) => [
                'lineNo' => $l->line_no, 'description' => $l->description, 'quantity' => $l->quantity, 'unit' => $l->unit,
                'unitPrice' => Money::format($l->unit_price_minor, $order->currency), 'amount' => Money::format($l->amount_minor, $order->currency),
            ])->all(),
        ]);
    }

    public function acknowledge(Request $request, string $orderId): RedirectResponse
    {
        $order = $this->order_($request, $orderId);
        $note = $request->validate(['note' => ['nullable', 'string', 'max:2000']])['note'] ?? null;
        DB::transaction(function () use ($order, $note) {
            $order = PurchaseOrder::query()->lockForUpdate()->findOrFail($order->id);
            if ($order->getAttribute('acknowledged_at') !== null) {
                throw ValidationException::withMessages(['note' => 'Already acknowledged.']);
            }
            $order->forceFill(['acknowledged_at' => now(), 'acknowledged_by' => $this->user()->id, 'acknowledgement_note' => $note])->save();
            AuditTrail::record('order.acknowledged', $order->load('supplier'), $this->user(), ['via' => 'supplier portal']);
        });

        return back()->with('success', 'Order acknowledged.');
    }

    // ── Pools ────────────────────────────────────────────────────────────

    public function pools(Request $request): Response
    {
        $supplier = $this->contact($request)->supplier;
        $enabled = SupplierPools::enabled();
        $mine = SupplierPoolMember::query()->where('supplier_id', $supplier->id)->get()->keyBy('pool_id');

        return Inertia::render('supplier-portal/pools', [
            'pools' => ! $enabled ? [] : SupplierPool::query()->with('category')->orderBy('name')->get()
                ->filter(fn (SupplierPool $p) => $p->takesApplications() || $mine->has($p->id))
                ->map(fn (SupplierPool $p) => [
                    'id' => $p->id, 'name' => $p->name, 'category' => $p->category?->path(), 'description' => $p->description,
                    'criteria' => $p->admission_criteria, 'validUntil' => self::date($p->valid_until), 'open' => $p->takesApplications(),
                    'membership' => $mine->get($p->id)?->status, 'decisionNote' => $mine->get($p->id)?->decision_note,
                    'missing' => SupplierPools::missingDocuments($p, $supplier),
                ])->values()->all(),
        ]);
    }

    public function applyToPool(Request $request, string $poolId): RedirectResponse
    {
        $contact = $this->admin($request);
        $note = $request->validate(['note' => ['nullable', 'string', 'max:2000']])['note'] ?? null;
        SupplierPools::apply(SupplierPool::query()->findOrFail($poolId), $contact->supplier, $note, $this->user());

        return back()->with('success', 'Application sent.');
    }

    public function withdrawFromPool(Request $request, string $poolId): RedirectResponse
    {
        $contact = $this->admin($request);
        SupplierPools::withdraw(SupplierPoolMember::query()->where('pool_id', $poolId)->where('supplier_id', $contact->supplier_id)->firstOrFail(), $this->user());

        return back()->with('success', 'Withdrawn from the pool.');
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function contactOrNull(Request $request): ?SupplierContact
    {
        $contact = $request->attributes->get('supplierContact');

        return $contact instanceof SupplierContact ? $contact : null;
    }

    private function contact(Request $request): SupplierContact
    {
        return $this->contactOrNull($request) ?? abort(404);
    }

    /** Company changes, documents, colleagues and pool applications are the supplier's administrators'. */
    private function admin(Request $request): SupplierContact
    {
        $contact = $this->contact($request);
        abort_unless($contact->role === 'admin', 403, 'Ask your company\'s portal administrator.');

        return $contact;
    }

    /**
     * An event this supplier may see: invited to it (once issued), or one
     * published to every supplier that may compete, while it is open.
     */
    private function visibleEvent(Supplier $supplier, string $eventId): SourcingEvent
    {
        $event = SourcingEvent::query()->whereNotIn('status', ['draft', 'pending_approval'])->findOrFail($eventId);
        if ($event->invited()->whereKey($supplier->id)->exists()) {
            return $event;
        }
        abort_unless($this->opportunityQuery($supplier)->whereKey($event->id)->exists(), 404);

        return $event;
    }

    /** @return Builder<SourcingEvent> */
    private function opportunityQuery(Supplier $supplier): Builder
    {
        $pools = SupplierPoolMember::query()->where('supplier_id', $supplier->id)->where('status', 'admitted')->select('pool_id');

        return SourcingEvent::query()->where('status', 'issued')->where('visibility', 'open')->where('method', '!=', 'single_source')
            ->where('quotes_due_at', '>', now())->where('round', 1)
            ->where(fn ($q) => $q->whereNull('pool_id')->orWhereIn('pool_id', $pools));
    }

    /** @return list<array<string, mixed>> */
    private function events(Supplier $supplier): array
    {
        return array_values(SourcingEvent::query()->whereNotIn('status', ['draft', 'pending_approval'])
            ->whereIn('id', DB::table('sourcing_invitations')->where('supplier_id', $supplier->id)->select('sourcing_event_id'))
            ->latest()->limit(100)->get()->map(fn (SourcingEvent $e) => $this->eventRow($e))->all());
    }

    /** @return list<array<string, mixed>> */
    private function opportunities(Supplier $supplier): array
    {
        if (! $supplier->isActive()) {
            return [];
        }

        return array_values($this->opportunityQuery($supplier)
            ->whereNotIn('id', DB::table('sourcing_invitations')->where('supplier_id', $supplier->id)->select('sourcing_event_id'))
            ->orderBy('quotes_due_at')->limit(100)->get()->map(fn (SourcingEvent $e) => $this->eventRow($e))->all());
    }

    /** @return array<string, mixed> */
    private function eventRow(SourcingEvent $e): array
    {
        return ['id' => $e->id, 'number' => $e->number, 'title' => $e->title, 'status' => $e->status, 'quotesDueAt' => self::time($e->quotes_due_at), 'auction' => $e->getAttribute('auction_status')];
    }

    /** @return array<string, mixed> */
    private function companyRow(Supplier $supplier): array
    {
        return [
            'id' => $supplier->id, 'name' => $supplier->name, 'status' => $supplier->status, 'qualification' => $supplier->qualification,
            'qualifiedUntil' => self::date($supplier->qualified_until), 'qualificationNote' => $supplier->qualification_note,
            'requireQualification' => (bool) Workspace::settings()->require_qualification,
        ];
    }

    private function order_(Request $request, string $orderId): PurchaseOrder
    {
        $supplier = $this->contact($request)->supplier;

        return PurchaseOrder::query()->where('supplier_id', $supplier->id)->whereNotIn('status', ['draft', 'pending_approval', 'approved', 'rejected'])->findOrFail($orderId);
    }
}
