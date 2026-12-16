<?php

namespace App\Procurement;

use App\Models\User;
use App\Models\Workspace;
use App\Procurement\Models\Award;
use App\Procurement\Models\EvaluationCriterion;
use App\Procurement\Models\EvaluationScore;
use App\Procurement\Models\PolicyProfile;
use App\Procurement\Models\ProcurementCategory;
use App\Procurement\Models\PurchaseOrder;
use App\Procurement\Models\Quotation;
use App\Procurement\Models\QuotationLine;
use App\Procurement\Models\QuotationRevision;
use App\Procurement\Models\Requisition;
use App\Procurement\Models\SourcingEvent;
use App\Procurement\Models\SourcingItem;
use App\Procurement\Models\Supplier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sourcing (ADR-0023 §3): one engine for requests for quotation, requests
 * for proposal, tenders and single-source purchases; the method sets the
 * rules (limits, sealing, the number of offers expected).
 *
 * Integrity: evaluation criteria are fixed when the event is issued (set
 * before any offer is seen); quotations are fixed when it closes; a sealed
 * event shows no prices until then.
 */
final class Sourcing
{
    public const LABELS = [
        'direct' => 'Direct purchase',
        'rfq' => 'Request for quotation',
        'rfp' => 'Request for proposal',
        'tender' => 'Competitive tender',
        'single_source' => 'Single source',
        'framework' => 'Framework agreement',
    ];

    /** Methods that expect competing offers (the minimum number applies). */
    private const COMPETITIVE = ['rfq', 'rfp', 'tender'];

    /**
     * @param  array<string, mixed>  $data
     */
    public static function create(Requisition $requisition, array $data, User $by): SourcingEvent
    {
        return DB::transaction(function () use ($requisition, $data, $by) {
            $requisition = Requisition::query()->lockForUpdate()->findOrFail($requisition->id);
            Requisitions::requireBuyable($requisition);

            $method = (string) $data['method'];
            // ADR-0041 D10: the profile named, or the one the requisition's funding matches.
            $profile = array_key_exists('policy_profile_id', $data) && $data['policy_profile_id'] !== null && $data['policy_profile_id'] !== ''
                ? PolicyProfiles::active((string) $data['policy_profile_id'])
                : PolicyProfiles::matchFor($requisition);
            self::checkMethod($method, $requisition->total_base_minor, $data['method_reason'] ?? null, $profile);

            $event = SourcingEvent::query()->create([
                'number' => Numbers::next('sourcing'),
                'requisition_id' => $requisition->id,
                'method' => $method,
                'title' => $data['title'] ?? $requisition->title,
                'description' => $data['description'] ?? null,
                'delivery_location' => $data['delivery_location'] ?? $requisition->getAttribute('delivery_location'),
                'quotes_due_at' => $data['quotes_due_at'],
                'required_by' => $data['required_by'] ?? $requisition->getAttribute('needed_by'),
                'sealed' => PolicyProfiles::sealedFor($method, $profile) ? true : (bool) ($data['sealed'] ?? false),
                'policy_profile_id' => $profile?->id,
                'method_reason' => $data['method_reason'] ?? null,
                'category_id' => self::categoryId($data['category_id'] ?? null),
                'status' => 'draft',
                'created_by' => $by->id,
            ]);

            foreach ($requisition->lines as $line) {
                SourcingItem::query()->create([
                    'sourcing_event_id' => $event->id,
                    'requisition_line_id' => $line->id,
                    'line_no' => $line->line_no,
                    'kind' => $line->kind,
                    'description' => $line->description,
                    'specification' => $line->specification,
                    'quantity' => $line->quantity,
                    'unit' => $line->unit,
                ]);
            }

            AuditTrail::record('sourcing.created', $event, $by, ['method' => self::LABELS[$method], 'requisition' => $requisition->number]);

            return $event;
        });
    }

    /** ADR-0041 D7: an active category of this organization, or none. */
    private static function categoryId(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        if (! ProcurementCategory::query()->whereKey($value)->where('active', true)->exists()) {
            throw ValidationException::withMessages(['category_id' => 'Choose one of your active categories.']);
        }

        return $value;
    }

    /**
     * Refuses a method above its limit (settings, or the policy profile's,
     * ADR-0041 D10), and a single source without a reason.
     */
    public static function checkMethod(string $method, int $baseMinor, ?string $reason, ?PolicyProfile $profile = null): void
    {
        $limit = PolicyProfiles::methodLimit($method, $profile);
        if ($limit !== null && $baseMinor > $limit) {
            throw ValidationException::withMessages(['method' => self::LABELS[$method].' is limited to '.Money::format($limit, Money::base()).' here. Use a more competitive method.']);
        }
        if ($method === 'single_source' && trim((string) $reason) === '') {
            throw ValidationException::withMessages(['method_reason' => 'Explain why only one supplier can provide this.']);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function update(SourcingEvent $event, array $data, User $by): void
    {
        self::requireStatus($event, ['draft'], 'Only a draft is changed.');

        DB::transaction(function () use ($event, $data, $by) {
            $event->fill([
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'delivery_location' => $data['delivery_location'] ?? null,
                'quotes_due_at' => $data['quotes_due_at'],
                'required_by' => $data['required_by'] ?? null,
            ]);
            if (array_key_exists('category_id', $data)) {
                $event->category_id = self::categoryId($data['category_id']);
            }
            // ADR-0044: published to every supplier that may compete, or to the invited only; and when questions close.
            if (array_key_exists('visibility', $data)) {
                $visibility = (string) $data['visibility'];
                if (! in_array($visibility, ['invited', 'open'], true) || ($visibility === 'open' && $event->method === 'single_source')) {
                    throw ValidationException::withMessages(['visibility' => 'A single-source purchase goes to its one invited supplier.']);
                }
                $event->visibility = $visibility;
            }
            if (array_key_exists('questions_due_at', $data)) {
                $event->questions_due_at = $data['questions_due_at'] !== null && $data['questions_due_at'] !== '' ? CarbonImmutable::parse((string) $data['questions_due_at']) : null;
            }
            // ADR-0041 D10: another policy profile (or none) while a draft; its limits and sealing apply.
            if (array_key_exists('policy_profile_id', $data)) {
                $profile = $data['policy_profile_id'] === null || $data['policy_profile_id'] === '' ? null : PolicyProfiles::active((string) $data['policy_profile_id']);
                self::checkMethod($event->method, self::demandBase($event), $event->getAttribute('method_reason'), $profile);
                $event->policy_profile_id = $profile?->id;
            }
            $profile = PolicyProfiles::of($event);
            $event->sealed = PolicyProfiles::sealedFor($event->method, $profile) || (bool) ($data['sealed'] ?? $event->sealed);
            $event->save();

            foreach ((array) ($data['specifications'] ?? []) as $itemId => $specification) {
                SourcingItem::query()->where('sourcing_event_id', $event->id)->whereKey($itemId)->update(['specification' => $specification]);
            }
            AuditTrail::record('sourcing.updated', $event, $by);
        });
    }

    /** ADR-0044 Phase 6: the event's whole demand (its requisition and any joined), in the workspace currency. */
    public static function demandBase(SourcingEvent $event): int
    {
        return (int) $event->requisition->total_base_minor + (int) Requisition::query()
            ->whereIn('id', DB::table('sourcing_event_requisitions')->where('sourcing_event_id', $event->id)->select('requisition_id'))
            ->sum('total_base_minor');
    }

    /**
     * Join another approved requisition to a draft event, so the same need
     * from several departments is bought together. Its lines become items;
     * the method's limits apply to the combined demand (no splitting).
     */
    public static function addRequisition(SourcingEvent $event, Requisition $requisition, User $by): void
    {
        DB::transaction(function () use ($event, $requisition, $by) {
            $event = SourcingEvent::query()->lockForUpdate()->findOrFail($event->id);
            self::requireStatus($event, ['draft'], 'Requisitions are joined while the event is a draft.');
            $requisition = Requisition::query()->lockForUpdate()->with('lines')->findOrFail($requisition->id);
            Requisitions::requireBuyable($requisition);

            DB::table('sourcing_event_requisitions')->insert([
                'id' => (string) str()->uuid7(), 'organization_id' => $event->organization_id, 'sourcing_event_id' => $event->id,
                'requisition_id' => $requisition->id, 'created_at' => now(),
            ]);
            $next = (int) $event->items()->max('line_no');
            foreach ($requisition->lines as $line) {
                SourcingItem::query()->create([
                    'sourcing_event_id' => $event->id, 'requisition_line_id' => $line->id, 'line_no' => ++$next, 'kind' => $line->kind,
                    'description' => $line->description, 'specification' => $line->specification, 'quantity' => $line->quantity, 'unit' => $line->unit,
                ]);
            }
            self::checkMethod($event->method, self::demandBase($event), $event->getAttribute('method_reason'), PolicyProfiles::of($event));
            AuditTrail::record('sourcing.requisition_added', $event, $by, ['requisition' => $requisition->number]);
        });
    }

    /**
     * Demand signals: lines of approved requisitions not yet being bought,
     * grouped by item, where the same item is asked for more than once, so
     * recurring needs can be bought together or put on a framework.
     *
     * @return list<array{item: string, unit: string|null, quantity: string, requisitions: list<array{id: string, number: string, department: string|null}>}>
     */
    public static function demandSignals(): array
    {
        $busy = SourcingEvent::query()->where('status', '!=', 'cancelled')->select('requisition_id');
        $joined = DB::table('sourcing_event_requisitions')->whereIn('sourcing_event_id', SourcingEvent::query()->where('status', '!=', 'cancelled')->select('id'))->select('requisition_id');
        $ordered = PurchaseOrder::query()->where('status', '!=', 'cancelled')->whereNotNull('requisition_id')->select('requisition_id');
        $open = Requisition::query()->where('status', 'approved')->whereNotIn('id', $busy)->whereNotIn('id', $joined)->whereNotIn('id', $ordered)
            ->with('lines')->orderBy('number')->get();

        $groups = [];
        foreach ($open as $requisition) {
            foreach ($requisition->lines as $line) {
                $key = Categories::key((string) $line->description).'|'.mb_strtolower((string) $line->unit);
                $groups[$key] ??= ['item' => (string) $line->description, 'unit' => $line->unit, 'quantity' => '0.000', 'requisitions' => []];
                $groups[$key]['quantity'] = bcadd($groups[$key]['quantity'], Money::quantity($line->quantity), 3);
                $groups[$key]['requisitions'][$requisition->id] = ['id' => $requisition->id, 'number' => $requisition->number, 'department' => $requisition->department_name];
            }
        }

        return array_values(collect($groups)->filter(fn ($g) => count($g['requisitions']) > 1)
            ->map(fn ($g) => [...$g, 'requisitions' => array_values($g['requisitions'])])
            ->sortByDesc(fn ($g) => count($g['requisitions']))->all());
    }

    /**
     * @param  list<string>  $supplierIds
     */
    public static function invite(SourcingEvent $event, array $supplierIds, User $by): void
    {
        self::requireStatus($event, ['draft', 'issued'], 'Suppliers are invited before the event closes.');

        DB::transaction(function () use ($event, $supplierIds, $by) {
            $names = [];
            foreach ($supplierIds as $id) {
                // ADR-0044: qualified when the organization requires it; a pool's event invites its admitted members only.
                $supplier = Suppliers::competing($id, 'supplier_ids');
                SupplierPools::requireMember($event, $supplier, 'supplier_ids');
                if (! $event->invited()->whereKey($supplier->id)->exists()) {
                    $event->invited()->attach($supplier->id, ['id' => (string) str()->uuid7(), 'organization_id' => $event->organization_id]);
                    $names[] = $supplier->name;
                    if ($event->status === 'issued') {
                        Notifications::later(SupplierNotices::class, 'eventIssued', [$event->id, $supplier->id]);
                    }
                }
            }
            if ($event->method === 'single_source' && $event->invited()->count() > 1) {
                throw ValidationException::withMessages(['supplier_ids' => 'A single-source purchase invites one supplier.']);
            }
            if ($names !== []) {
                AuditTrail::record('sourcing.invited', $event, $by, ['suppliers' => implode(', ', $names)]);
            }
        });
    }

    public static function uninvite(SourcingEvent $event, Supplier $supplier, User $by): void
    {
        self::requireStatus($event, ['draft'], 'Invitations are withdrawn only before the event is issued.');

        DB::transaction(function () use ($event, $supplier, $by) {
            $event->invited()->detach($supplier->id);
            AuditTrail::record('sourcing.uninvited', $event, $by, ['supplier' => $supplier->name]);
        });
    }

    /**
     * Replaces the evaluation criteria. Draft only: they are set before
     * any offer is seen.
     *
     * ADR-0041 D5: with the evaluation method and, for weighted methods, the
     * weights (scored criteria + price = 100) and the technical minimum.
     *
     * @param  list<array{name: string, kind: string, mandatory?: bool, max_score?: int|null, weight?: numeric-string|int|float|null}>  $criteria
     * @param  array<string, mixed>  $method  evaluation_method, financial_weight, min_technical_score
     */
    public static function setCriteria(SourcingEvent $event, array $criteria, User $by, array $method = []): void
    {
        self::requireStatus($event, ['draft'], 'Criteria are fixed once the event is issued.');
        $evaluation = (string) ($method['evaluation_method'] ?? $event->evaluation_method ?? 'lowest_compliant');
        $financial = $evaluation === 'weighted' && is_numeric($method['financial_weight'] ?? null) ? (int) $method['financial_weight'] : ($evaluation === 'weighted' ? 0 : null);
        $minimum = in_array($evaluation, ['weighted', 'technical_then_financial'], true) && is_numeric($method['min_technical_score'] ?? null)
            ? round((float) $method['min_technical_score'], 2) : null;
        self::checkWeights($evaluation, $criteria, $financial, $minimum);

        DB::transaction(function () use ($event, $criteria, $by, $evaluation, $financial, $minimum) {
            $event->criteria()->delete();
            foreach ($criteria as $i => $criterion) {
                $scored = $criterion['kind'] === 'score';
                EvaluationCriterion::query()->create([
                    'sourcing_event_id' => $event->id,
                    'name' => $criterion['name'],
                    'kind' => $scored ? 'score' : 'pass_fail',
                    'mandatory' => ! $scored && (bool) ($criterion['mandatory'] ?? false),
                    'max_score' => $scored ? max(1, (int) ($criterion['max_score'] ?? 10)) : null,
                    'weight' => $scored && $evaluation !== 'lowest_compliant' ? round((float) ($criterion['weight'] ?? 0), 2) : null,
                    'sort' => $i,
                ]);
            }
            $event->forceFill(['evaluation_method' => $evaluation, 'financial_weight' => $financial, 'min_technical_score' => $minimum])->save();
            AuditTrail::record('sourcing.criteria_set', $event, $by, [
                'criteria' => count($criteria), 'method' => $evaluation, 'financial_weight' => $financial, 'min_technical_score' => $minimum,
            ]);
        });
    }

    public const EVALUATION_METHODS = [
        'lowest_compliant' => 'Lowest compliant price',
        'weighted' => 'Weighted technical and financial',
        'technical_then_financial' => 'Technical threshold, then lowest price',
    ];

    /**
     * Weights must describe the whole evaluation: in a weighted evaluation the
     * scored criteria and the price add up to 100; with a technical
     * threshold the scored criteria add up to 100.
     *
     * @param  array<int, array<string, mixed>>  $criteria
     */
    private static function checkWeights(string $evaluation, array $criteria, ?int $financial, ?float $minimum): void
    {
        if (! array_key_exists($evaluation, self::EVALUATION_METHODS)) {
            throw ValidationException::withMessages(['evaluation_method' => 'Choose one of the evaluation methods.']);
        }
        if ($evaluation === 'lowest_compliant') {
            return;
        }
        $weights = [];
        foreach ($criteria as $i => $criterion) {
            if ($criterion['kind'] === 'score') {
                $weight = (float) ($criterion['weight'] ?? 0);
                if ($weight <= 0 || $weight > 100) {
                    throw ValidationException::withMessages(["criteria.{$i}.weight" => 'Give each scored criterion a weight above 0.']);
                }
                $weights[] = $weight;
            }
        }
        $technical = array_sum($weights);
        if ($evaluation === 'weighted') {
            if ($financial === null || $financial < 0 || $financial > 100) {
                throw ValidationException::withMessages(['financial_weight' => 'Give the price a weight between 0 and 100.']);
            }
            if (abs($technical + $financial - 100) > 0.01) {
                throw ValidationException::withMessages(['financial_weight' => 'The scored criteria and the price must add up to 100 (now '.round($technical + $financial, 2).').']);
            }
            if ($financial < 100 && $weights === []) {
                throw ValidationException::withMessages(['criteria' => 'Add the scored criteria that carry the technical weight.']);
            }
        } else {
            if ($weights === [] || abs($technical - 100) > 0.01) {
                throw ValidationException::withMessages(['criteria' => 'The scored criteria must add up to 100 (now '.round($technical, 2).').']);
            }
            if ($minimum === null) {
                throw ValidationException::withMessages(['min_technical_score' => 'Set the minimum technical score offers must reach.']);
            }
        }
        if ($minimum !== null && ($minimum < 0 || $minimum > 100)) {
            throw ValidationException::withMessages(['min_technical_score' => 'The minimum is a percentage between 0 and 100.']);
        }
    }

    public static function issue(SourcingEvent $event, User $by): void
    {
        DB::transaction(function () use ($event, $by) {
            $event = SourcingEvent::query()->lockForUpdate()->findOrFail($event->id);
            self::requireStatus($event, ['draft'], 'Only a draft is issued.');
            // ADR-0044 Phase 5: a pool's competition goes to every admitted member.
            SupplierPools::inviteMembers($event);
            // An open (published) event may go out without invitations: suppliers come to it.
            if (! $event->invited()->exists() && $event->visibility !== 'open') {
                throw ValidationException::withMessages(['supplier_ids' => 'Invite at least one supplier.']);
            }
            if ($event->quotes_due_at->isPast()) {
                throw ValidationException::withMessages(['quotes_due_at' => 'Set a deadline in the future.']);
            }
            if ($event->questions_due_at !== null && $event->questions_due_at->gt($event->quotes_due_at)) {
                throw ValidationException::withMessages(['questions_due_at' => 'Questions close before offers are due.']);
            }
            // ADR-0041 D5: a weighted evaluation goes out only with complete weights.
            self::checkWeights($event->evaluation_method ?? 'lowest_compliant', $event->criteria()->get()
                ->map(fn (EvaluationCriterion $c) => ['kind' => $c->kind, 'weight' => $c->weight])->all(), $event->financial_weight, $event->min_technical_score !== null ? (float) $event->min_technical_score : null);
            // ADR-0044: a sensitive category is never bought on price alone.
            if (($event->evaluation_method ?? 'lowest_compliant') === 'lowest_compliant' && Categories::sensitive($event->category_id)) {
                throw ValidationException::withMessages(['evaluation_method' => 'This category is marked sensitive: evaluate quality as well as price (weighted, or a technical threshold first).']);
            }

            $needsApproval = Approvals::start('sourcing', $event, self::demandBase($event), $event->requisition->department_id, $event->method, $by);
            // ADR-0041 D2: the policy is fixed when the event goes out; later settings never change it.
            $policy = $event->policy();
            // ADR-0041 D6: the committee the policy asks for, with its members as they are now.
            Committees::fixAtIssue($event, $policy);
            $event->forceFill([
                ...($needsApproval ? ['status' => 'pending_approval'] : ['status' => 'issued', 'issued_at' => now()]),
                'policy_snapshot' => $policy, 'late_policy' => $policy['late_policy'],
            ])->save();
            AuditTrail::record($needsApproval ? 'sourcing.submitted' : 'sourcing.issued', $event, $by);
            if (! $needsApproval) {
                Notifications::later(SupplierNotices::class, 'eventIssued', [$event->id]);
            }
        });
    }

    public static function decide(SourcingEvent $event, string $decision, ?string $note, User $by): void
    {
        DB::transaction(function () use ($event, $decision, $note, $by) {
            $event = SourcingEvent::query()->lockForUpdate()->findOrFail($event->id);
            self::requireStatus($event, ['pending_approval'], 'This event is not waiting for approval.');

            $outcome = Approvals::decide('sourcing', $event, $by, $decision, $note);
            match ($outcome) {
                'complete' => $event->forceFill(['status' => 'issued', 'issued_at' => now()])->save(),
                'rejected', 'returned' => $event->forceFill(['status' => 'draft', 'status_reason' => $note])->save(),
                default => null,
            };
            if ($outcome === 'complete') {
                Notifications::later(SupplierNotices::class, 'eventIssued', [$event->id]);
            }
            AuditTrail::record($outcome === 'complete' ? 'sourcing.issued' : 'sourcing.'.$outcome, $event, $by, ['note' => $note]);
        });
    }

    /**
     * Records (or, while the event is open, replaces) a supplier's offer:
     * entered by staff, or sent by the supplier in the portal ($via
     * "portal", ADR-0044). Every replaced version is kept; a sealed event's
     * prices are stored encrypted until its bids are opened.
     *
     * @param  array<string, mixed>  $data
     */
    public static function recordQuotation(SourcingEvent $event, array $data, User $by, string $via = 'staff'): Quotation
    {
        return DB::transaction(function () use ($event, $data, $by, $via) {
            $event = SourcingEvent::query()->lockForUpdate()->findOrFail($event->id);
            self::requireStatus($event, ['issued'], 'Quotations are recorded while the event is open. Closed quotations stay as they are.');

            $supplier = Suppliers::competing((string) $data['supplier_id']);
            $invitation = $event->invited()->whereKey($supplier->id)->first();
            if ($invitation === null) {
                // An open tender, or an event published to all (ADR-0044), takes offers from any supplier that may compete.
                if ($event->method !== 'tender' && ! ($event->visibility === 'open' && $event->method !== 'single_source')) {
                    throw ValidationException::withMessages(['supplier_id' => "{$supplier->name} was not invited to this event."]);
                }
                SupplierPools::requireMember($event, $supplier);
                $event->invited()->attach($supplier->id, ['id' => (string) str()->uuid7(), 'organization_id' => $event->organization_id]);
            }
            // A round of revised offers (ADR-0044) is open only to the suppliers asked to revise.
            if ($event->round > 1 && (int) ($invitation?->getAttribute('pivot')->revision_round ?? 0) !== $event->round) {
                throw ValidationException::withMessages(['supplier_id' => "{$supplier->name} was not asked for a revised offer in this round."]);
            }

            $currency = strtoupper((string) $data['currency']);
            $rate = Money::rate($currency);
            $items = $event->items()->get()->keyBy('id');
            $lines = collect((array) $data['lines'])->keyBy('sourcing_item_id');
            if ($lines->keys()->diff($items->keys())->isNotEmpty() || $lines->isEmpty()) {
                throw ValidationException::withMessages(['lines' => 'Price the items of this event.']);
            }

            $quotation = Quotation::query()->where('sourcing_event_id', $event->id)->where('supplier_id', $supplier->id)->first()
                ?? new Quotation(['sourcing_event_id' => $event->id, 'supplier_id' => $supplier->id, 'created_by' => $by->id]);
            $replacing = $quotation->exists;

            // ADR-0041 D3: after the deadline (server time, under the event's lock) the event's policy decides.
            $late = now()->greaterThan($event->quotes_due_at);
            $lateReason = trim((string) ($data['late_reason'] ?? ''));
            if ($late) {
                // The portal closes at the deadline: late exceptions are the organization's to record, never self-granted.
                if ($via === 'portal') {
                    throw ValidationException::withMessages(['quoted_on' => 'The deadline has passed: offers are no longer accepted.']);
                }
                if ($replacing && $quotation->status === 'received') {
                    throw ValidationException::withMessages(['supplier_id' => 'The deadline has passed: a quotation received in time is not changed afterwards.']);
                }
                $policy = $event->late_policy ?? $event->policy()['late_policy'];
                if ($policy === 'strict') {
                    throw ValidationException::withMessages(['quoted_on' => 'The deadline has passed: this event accepts no late quotations.']);
                }
                if ($policy === 'exception' && $lateReason === '') {
                    throw ValidationException::withMessages(['late_reason' => 'The deadline has passed: give the reason this late quotation is accepted.']);
                }
            }

            if ($replacing) {
                self::keepRevision($quotation, $event, $by);
            }

            $quotation->fill([
                'revision' => $replacing ? $quotation->revision + 1 : 1,
                'submitted_via' => $via,
                'sealed_payload' => null,
                'reference' => $data['reference'] ?? null,
                'quoted_on' => $data['quoted_on'],
                'received_at' => now(),
                'late' => $late,
                // record_late keeps a late offer for the record, outside the competition; an exception keeps it in.
                'eligible' => ! $late || ($event->late_policy ?? $event->policy()['late_policy']) === 'exception',
                'late_reason' => $late && $lateReason !== '' ? $lateReason : null,
                'late_accepted_by' => $late && $lateReason !== '' ? $by->id : null,
                'currency' => $currency,
                'rate_minor' => $rate,
                'subtotal_minor' => 0,
                'discount_minor' => Money::parse($data['discount'] ?? '0', $currency, 'discount'),
                'tax_minor' => Money::parse($data['tax'] ?? '0', $currency, 'tax'),
                'delivery_minor' => Money::parse($data['delivery'] ?? '0', $currency, 'delivery'),
                'total_minor' => 0,
                'total_base_minor' => 0,
                'delivery_days' => $data['delivery_days'] ?? null,
                'warranty' => $data['warranty'] ?? null,
                'payment_terms' => $data['payment_terms'] ?? null,
                'valid_until' => $data['valid_until'] ?? null,
                'status' => 'received',
            ])->save();

            $quotation->lines()->delete();
            $subtotal = 0;
            foreach ($lines as $itemId => $line) {
                /** @var SourcingItem $item */
                $item = $items[$itemId];
                $price = Money::parse($line['unit_price'], $currency, "lines.{$itemId}.unit_price");
                $amount = Money::lineAmount($item->quantity, $price);
                $subtotal += $amount;
                QuotationLine::query()->create([
                    'quotation_id' => $quotation->id,
                    'sourcing_item_id' => $item->id,
                    'quantity' => $item->quantity,
                    'unit_price_minor' => $price,
                    'amount_minor' => $amount,
                    'compliant' => (bool) ($line['compliant'] ?? true),
                    'note' => $line['note'] ?? null,
                ]);
            }

            $total = $subtotal - $quotation->discount_minor + $quotation->tax_minor + $quotation->delivery_minor;
            if ($total < 0) {
                throw ValidationException::withMessages(['discount' => 'The discount is larger than the quotation.']);
            }
            $quotation->forceFill(['subtotal_minor' => $subtotal, 'total_minor' => $total, 'total_base_minor' => Money::toBase($total, $currency, $rate)])->save();
            // ADR-0044: a sealed event's prices are kept encrypted until the bids are opened.
            if ($event->sealed) {
                SealedBids::seal($quotation);
            }

            AuditTrail::record($replacing ? 'quotation.replaced' : 'quotation.recorded', $quotation->load('supplier', 'event'), $by, [
                'total' => $event->sealed ? 'sealed' : Money::format($total, $currency),
                'late' => $quotation->late ? 'yes' : null,
                'late_reason' => $quotation->late_reason,
                'eligible' => $quotation->eligible ? null : 'no (late)',
                'via' => $via === 'portal' ? 'supplier portal' : null,
                'revision' => $quotation->revision > 1 ? $quotation->revision : null,
                'round' => $event->round > 1 ? $event->round : null,
            ]);

            return $quotation;
        });
    }

    /** The version being replaced, kept as it was (still encrypted when sealed). */
    public static function keepRevision(Quotation $quotation, SourcingEvent $event, User $by): void
    {
        $sealed = $quotation->sealed_payload !== null;
        $terms = $quotation->only(['reference', 'currency', 'rate_minor', 'delivery_days', 'warranty', 'payment_terms', 'status', 'submitted_via']);
        QuotationRevision::query()->create([
            'quotation_id' => $quotation->id,
            'revision' => $quotation->revision,
            // The round it was replaced in.
            'round' => $event->round,
            'payload' => $sealed
                ? (string) json_encode(['terms' => $terms, 'sealed' => $quotation->sealed_payload])
                : (string) json_encode(['terms' => $terms, 'prices' => SealedBids::prices($quotation)]),
            'sealed' => $sealed,
            'created_by' => $by->id,
            'created_at' => now(),
        ]);
    }

    /**
     * A round of revised offers (ADR-0044): after evaluation has seen the
     * offers, some suppliers (each with a received, eligible offer) may
     * revise theirs by a new deadline. The event reopens for them only; a
     * sealed event seals again until its bids are opened again. Scores
     * already given stay; evaluators review them on the revised offers.
     *
     * @param  list<string>  $supplierIds
     */
    public static function requestRevisedOffers(SourcingEvent $event, array $supplierIds, string $dueAt, string $reason, User $by): void
    {
        DB::transaction(function () use ($event, $supplierIds, $dueAt, $reason, $by) {
            $event = SourcingEvent::query()->lockForUpdate()->findOrFail($event->id);
            self::requireStatus($event, ['closed', 'evaluation'], 'Revised offers are asked for after the event closes, before an award.');
            if (! $event->pricesOpen()) {
                throw ValidationException::withMessages(['supplier_ids' => 'Open the sealed bids first.']);
            }
            if ($event->awards()->whereIn('status', ['pending_approval', 'approved'])->exists()) {
                throw ValidationException::withMessages(['supplier_ids' => 'An award is already recommended. Withdraw it first.']);
            }
            if (trim($reason) === '') {
                throw ValidationException::withMessages(['reason' => 'Say why revised offers are asked for.']);
            }
            $due = CarbonImmutable::parse($dueAt);
            if ($due->isPast()) {
                throw ValidationException::withMessages(['quotes_due_at' => 'Set a deadline in the future.']);
            }
            $eligible = $event->quotations()->where('status', 'received')->where('eligible', true)->pluck('supplier_id')->all();
            $chosen = array_values(array_unique($supplierIds));
            if ($chosen === [] || array_diff($chosen, $eligible) !== []) {
                throw ValidationException::withMessages(['supplier_ids' => 'Choose suppliers whose offers are in the competition.']);
            }
            $round = $event->round + 1;
            foreach ($chosen as $supplierId) {
                $event->invited()->updateExistingPivot($supplierId, ['revision_round' => $round]);
            }
            $event->forceFill([
                'round' => $round, 'status' => 'issued', 'quotes_due_at' => $due, 'closed_at' => null,
                ...($event->sealed ? ['bids_opened_at' => null, 'bids_opened_by' => null] : []),
            ])->save();
            $names = Supplier::query()->whereIn('id', $chosen)->orderBy('name')->pluck('name')->implode(', ');
            AuditTrail::record('sourcing.revised_offers_requested', $event, $by, ['round' => $round, 'suppliers' => $names, 'due' => $due->toIso8601String(), 'reason' => $reason]);
            foreach ($chosen as $supplierId) {
                Notifications::later(SupplierNotices::class, 'revisedOffers', [$event->id, $supplierId]);
            }
        });
    }

    public static function withdrawQuotation(Quotation $quotation, string $reason, User $by): void
    {
        DB::transaction(function () use ($quotation, $reason, $by) {
            self::requireStatus($quotation->event, ['issued'], 'Closed quotations stay as they are.');
            $quotation->forceFill(['status' => 'withdrawn'])->save();
            AuditTrail::record('quotation.withdrawn', $quotation, $by, ['reason' => $reason]);
        });
    }

    public static function close(SourcingEvent $event, User $by): void
    {
        DB::transaction(function () use ($event, $by) {
            $event = SourcingEvent::query()->lockForUpdate()->findOrFail($event->id);
            self::requireStatus($event, ['issued'], 'Only an open event is closed.');
            $event->forceFill(['status' => 'closed', 'closed_at' => now()])->save();
            AuditTrail::record('sourcing.closed', $event, $by, ['quotations' => $event->quotations()->where('status', 'received')->count()]);
            if ($event->sealed) {
                Notifications::later(Notices::class, 'bidsReady', [$event->id, $by->id]);
            }
        });
    }

    /**
     * Opens a sealed event's bids (ADR-0041 D4): after closing, by a holder
     * of procurement.bids.open, never by the event's own creator unless
     * the event's policy allows self-approval. Recorded; done once.
     */
    public static function openBids(SourcingEvent $event, User $by): void
    {
        DB::transaction(function () use ($event, $by) {
            $event = SourcingEvent::query()->lockForUpdate()->findOrFail($event->id);
            if (! $event->sealed) {
                throw ValidationException::withMessages(['event' => 'This event is not sealed: its prices are read as they come.']);
            }
            self::requireStatus($event, ['closed', 'evaluation'], 'Sealed bids are opened after the event closes.');
            if ($event->bids_opened_at !== null) {
                throw ValidationException::withMessages(['event' => 'The bids were already opened.']);
            }
            if ($event->created_by === $by->id && ! $event->policy()['allow_self_approval']) {
                throw ValidationException::withMessages(['event' => 'Whoever prepared the event does not open its sealed bids: another authorized person does.']);
            }
            $event->forceFill(['bids_opened_at' => now(), 'bids_opened_by' => $by->id])->save();
            // ADR-0044: the encrypted prices are read back now, and only now.
            foreach ($event->quotations()->whereNotNull('sealed_payload')->get() as $quotation) {
                SealedBids::unseal($quotation);
            }
            // Who and when, and how many offers: never their amounts.
            AuditTrail::record('sourcing.bids_opened', $event, $by, [
                'quotations' => $event->quotations()->where('status', 'received')->count(),
                'late' => $event->quotations()->where('status', 'received')->where('eligible', false)->count(),
            ]);
        });
    }

    public static function startEvaluation(SourcingEvent $event, User $by): void
    {
        DB::transaction(function () use ($event, $by) {
            $event = SourcingEvent::query()->lockForUpdate()->findOrFail($event->id);
            self::requireStatus($event, ['closed'], 'Evaluation opens once the event is closed.');
            if (! $event->quotations()->where('status', 'received')->exists()) {
                throw ValidationException::withMessages(['event' => 'No quotation was received. Cancel the event or issue a new one.']);
            }
            $event->forceFill(['status' => 'evaluation'])->save();
            AuditTrail::record('sourcing.evaluation_started', $event, $by);
            Notifications::later(Notices::class, 'evaluationOpen', [$event->id, $by->id]);
        });
    }

    /**
     * One evaluator's results for one quotation.
     *
     * @param  array<string, array{passed?: bool|null, score?: numeric-string|int|float|null, note?: string|null}>  $results  by criterion id
     */
    public static function evaluate(Quotation $quotation, array $results, User $by): void
    {
        $event = $quotation->event;
        self::requireStatus($event, ['evaluation'], 'Quotations are evaluated while the event is in evaluation.');
        if ($quotation->status !== 'received') {
            throw ValidationException::withMessages(['quotation' => 'A withdrawn quotation is not evaluated.']);
        }

        // ADR-0041 D6: the committee scores, and nobody with a declared conflict does.
        $refusal = Committees::scoringRefusal($event, $by);
        if ($refusal !== null) {
            throw ValidationException::withMessages(['results' => $refusal]);
        }

        DB::transaction(function () use ($event, $quotation, $results, $by) {
            $criteria = $event->criteria()->get()->keyBy('id');
            foreach ($results as $criterionId => $result) {
                /** @var EvaluationCriterion|null $criterion */
                $criterion = $criteria[$criterionId] ?? null;
                if ($criterion === null) {
                    throw ValidationException::withMessages(['results' => 'Use this event\'s criteria.']);
                }
                $score = $criterion->kind === 'score' ? ($result['score'] ?? null) : null;
                if ($score !== null && ($score < 0 || $score > $criterion->max_score)) {
                    throw ValidationException::withMessages(["results.{$criterionId}.score" => "Score between 0 and {$criterion->max_score}."]);
                }
                EvaluationScore::query()->updateOrCreate(
                    ['quotation_id' => $quotation->id, 'criterion_id' => $criterion->id, 'evaluator_id' => $by->id],
                    [
                        'evaluator_name' => $by->name,
                        'passed' => $criterion->kind === 'pass_fail' ? (bool) ($result['passed'] ?? false) : null,
                        'score' => $score,
                        'note' => $result['note'] ?? null,
                    ],
                );
            }
            AuditTrail::record('quotation.evaluated', $quotation, $by);
        });
    }

    /**
     * The comparison: every received quotation in the workspace currency,
     * with its compliance, scores and rank among the compliant ones.
     *
     * Compliant: every line marked compliant and, on each mandatory
     * criterion, more evaluators passed it than failed it. A mandatory
     * criterion nobody has evaluated yet leaves it "not evaluated".
     *
     * @return list<array<string, mixed>>
     */
    public static function comparison(SourcingEvent $event): array
    {
        $criteria = $event->criteria()->get();
        $quotations = $event->quotations()->with(['supplier', 'lines', 'scores'])->where('status', 'received')->get();
        $method = $event->evaluation_method ?? 'lowest_compliant';
        $financialWeight = (float) ($event->financial_weight ?? 0);
        $technicalWeight = $method === 'weighted' ? 100 - $financialWeight : 100.0;
        $minimum = $event->min_technical_score !== null ? (float) $event->min_technical_score : null;
        // ADR-0041 D6: scores by anyone who declared a conflict do not count.
        $conflicted = Committees::conflicted($event);

        $rows = $quotations->map(function (Quotation $q) use ($criteria, $method, $technicalWeight, $minimum, $conflicted) {
            $compliance = $q->lines->every(fn (QuotationLine $l) => $l->compliant) ? 'compliant' : 'non_compliant';
            $scores = [];
            $points = 0.0;
            $complete = true;
            foreach ($criteria as $criterion) {
                $given = $q->scores->where('criterion_id', $criterion->id)->whereNotIn('evaluator_id', $conflicted);
                if ($criterion->kind === 'pass_fail') {
                    $passes = $given->where('passed', true)->count();
                    $fails = $given->where('passed', false)->count();
                    $outcome = $given->isEmpty() ? null : $passes > $fails;
                    $scores[$criterion->id] = ['passed' => $outcome, 'evaluations' => $given->count()];
                    if ($criterion->mandatory && $compliance === 'compliant') {
                        $compliance = $outcome === null ? 'not_evaluated' : ($outcome ? 'compliant' : 'non_compliant');
                    }
                } else {
                    $average = $given->isEmpty() ? null : round((float) $given->avg('score'), 2);
                    $scores[$criterion->id] = ['score' => $average, 'evaluations' => $given->count()];
                    // ADR-0041 D5: a scored criterion contributes its weight in proportion to its maximum.
                    if ($method !== 'lowest_compliant') {
                        if ($average === null) {
                            $complete = false;
                        } else {
                            $points += $average / max(1, (int) $criterion->max_score) * (float) $criterion->weight;
                        }
                    }
                }
            }
            $technicalPercent = null;
            if ($method !== 'lowest_compliant') {
                if (! $complete && $compliance === 'compliant') {
                    $compliance = 'not_evaluated';
                }
                $technicalPercent = $technicalWeight > 0 ? round($points / $technicalWeight * 100, 2) : 100.0;
                // Below the technical threshold an offer is out, whatever its price.
                // (Still compliant here means every scored criterion was evaluated.)
                if ($compliance === 'compliant' && $minimum !== null && $technicalPercent < $minimum) {
                    $compliance = 'below_technical_minimum';
                }
            }
            if (! $q->eligible) {
                $compliance = 'late';
            }

            return [
                'quotation' => $q,
                'compliance' => $compliance,
                'scores' => $scores,
                'technical' => round(array_sum(array_map(fn ($s) => $s['score'] ?? 0, $scores)), 2),
                'technical_points' => $method === 'lowest_compliant' ? null : round($points, 2),
                'technical_percent' => $technicalPercent,
                'financial_points' => null,
                'total_points' => null,
            ];
        })->all();

        $qualified = collect($rows)->where('compliance', 'compliant');
        if ($method === 'weighted') {
            // Financial points: the lowest qualified price earns the full price weight, others in proportion.
            $lowest = $event->pricesOpen() ? $qualified->min(fn ($r) => $r['quotation']->total_base_minor) : null;
            foreach ($rows as &$row) {
                if ($lowest !== null && $row['compliance'] === 'compliant') {
                    $price = max(1, (int) $row['quotation']->total_base_minor);
                    $row['financial_points'] = round($financialWeight * $lowest / $price, 2);
                    $row['total_points'] = round(($row['technical_points'] ?? 0) + $row['financial_points'], 2);
                }
            }
            unset($row);
            $ranked = collect($rows)->where('compliance', 'compliant')->whereNotNull('total_points')
                ->sortBy(fn (array $r) => [-(float) $r['total_points'], (int) $r['quotation']->total_base_minor])->values();
        } else {
            // Lowest compliant price; with a threshold, among offers at or above it.
            $ranked = $qualified->sortBy(fn ($r) => $r['quotation']->total_base_minor)->values();
        }
        foreach ($rows as &$row) {
            $position = $ranked->search(fn ($r) => $r['quotation']->id === $row['quotation']->id);
            $row['rank'] = $position === false ? null : $position + 1;
        }

        return array_values($rows);
    }

    /**
     * Recommends a supplier for approval. The lowest compliant offer is the
     * expected choice; anything else, or fewer offers than the minimum on a
     * competitive method, needs a written reason.
     */
    public static function recommend(SourcingEvent $event, Quotation $quotation, string $justification, ?string $deviation, User $by): Award
    {
        return DB::transaction(function () use ($event, $quotation, $justification, $deviation, $by) {
            $event = SourcingEvent::query()->lockForUpdate()->findOrFail($event->id);
            self::requireStatus($event, ['evaluation'], 'An award is recommended once quotations are evaluated.');
            if ($quotation->sourcing_event_id !== $event->id || $quotation->status !== 'received') {
                throw ValidationException::withMessages(['quotation_id' => 'Choose a quotation received on this event.']);
            }
            // ADR-0041 D4: nobody chooses among sealed prices before they are opened.
            if (! $event->pricesOpen()) {
                throw ValidationException::withMessages(['quotation_id' => 'Open the sealed bids first.']);
            }
            if ($event->awards()->whereIn('status', ['pending_approval', 'approved'])->exists()) {
                throw ValidationException::withMessages(['quotation_id' => 'An award is already recommended. Wait for its decision or withdraw it.']);
            }
            // ADR-0044 Phase 7: not during an auction; a finished one is applied first.
            if (in_array(Auctions::status($event), ['scheduled', 'running'], true)) {
                throw ValidationException::withMessages(['quotation_id' => 'The auction is not over yet.']);
            }
            if (Auctions::finish($event, $by)) {
                $quotation->refresh();
            }
            $quotation->loadMissing('supplier');
            if (! $quotation->supplier->isActive()) {
                throw ValidationException::withMessages(['quotation_id' => "{$quotation->supplier->name} is {$quotation->supplier->status}."]);
            }

            $rows = collect(self::comparison($event));
            $row = $rows->first(fn ($r) => $r['quotation']->id === $quotation->id);
            if ($row['compliance'] !== 'compliant') {
                throw ValidationException::withMessages(['quotation_id' => match ($row['compliance']) {
                    'not_evaluated' => 'Evaluate this quotation against every criterion first.',
                    'below_technical_minimum' => 'This quotation is below the minimum technical score; it cannot be awarded.',
                    'late' => 'This quotation came after the deadline; it is kept for the record and cannot be awarded.',
                    default => 'This quotation does not meet the requirements; it cannot be awarded.',
                }]);
            }

            $needs = [];
            if ($row['rank'] !== 1) {
                $needs[] = ($event->evaluation_method ?? 'lowest_compliant') === 'weighted' ? 'it is not the highest-scoring offer' : 'it is not the lowest compliant offer';
            }
            // The minimum is the event's (fixed at issue), counted on offers in the competition.
            $received = $rows->where('compliance', '!=', 'late')->count();
            $minimum = $event->policy()['min_quotations'];
            if (in_array($event->method, self::COMPETITIVE, true) && $received < $minimum) {
                $needs[] = "only {$received} of the {$minimum} quotations expected were received";
            }
            if ($needs !== [] && trim((string) $deviation) === '') {
                throw ValidationException::withMessages(['deviation_reason' => 'Explain the choice: '.implode(', and ', $needs).'.']);
            }

            $award = Award::query()->create([
                'sourcing_event_id' => $event->id,
                'quotation_id' => $quotation->id,
                'supplier_id' => $quotation->supplier_id,
                'recommended_by' => $by->id,
                'justification' => $justification,
                'deviation_reason' => $needs === [] ? null : $deviation,
                'status' => 'pending_approval',
            ]);
            $award->setRelation('event', $event)->setRelation('supplier', $quotation->supplier);

            if (! Approvals::start('award', $award, $quotation->total_base_minor, $event->requisition->department_id, $event->method, $by)) {
                self::approveAward($award, $event);
            }
            AuditTrail::record('award.recommended', $award, $by, ['total' => Money::format($quotation->total_minor, $quotation->currency), 'deviation' => $award->deviation_reason]);

            return $award;
        });
    }

    public static function decideAward(Award $award, string $decision, ?string $note, User $by): void
    {
        DB::transaction(function () use ($award, $decision, $note, $by) {
            $award = Award::query()->lockForUpdate()->with(['event', 'supplier'])->findOrFail($award->id);
            if ($award->status !== 'pending_approval') {
                throw ValidationException::withMessages(['decision' => 'This award is not waiting for approval.']);
            }

            $outcome = Approvals::decide('award', $award, $by, $decision, $note);
            if ($outcome === 'complete') {
                self::approveAward($award, $award->event);
            } elseif ($outcome !== 'pending') {
                // Returned or rejected: the recommendation is closed; evaluation goes on.
                $award->forceFill(['status' => 'rejected', 'decided_at' => now()])->save();
            }
            AuditTrail::record('award.'.match ($outcome) {
                'complete' => 'approved',
                'pending' => 'step_approved',
                default => $outcome,
            }, $award, $by, ['note' => $note]);
        });
    }

    public static function withdrawAward(Award $award, User $by): void
    {
        DB::transaction(function () use ($award, $by) {
            if ($award->status !== 'pending_approval') {
                throw ValidationException::withMessages(['award' => 'Only a recommendation waiting for approval is withdrawn.']);
            }
            Approvals::withdraw('award', $award);
            $award->forceFill(['status' => 'withdrawn'])->save();
            AuditTrail::record('award.withdrawn', $award, $by);
        });
    }

    public static function cancel(SourcingEvent $event, string $reason, User $by): void
    {
        DB::transaction(function () use ($event, $reason, $by) {
            $event = SourcingEvent::query()->lockForUpdate()->findOrFail($event->id);
            self::requireStatus($event, ['draft', 'pending_approval', 'issued', 'closed', 'evaluation'], 'An awarded or cancelled event stays as it is.');

            Approvals::withdraw('sourcing', $event);
            foreach ($event->awards()->where('status', 'pending_approval')->get() as $award) {
                Approvals::withdraw('award', $award);
                $award->forceFill(['status' => 'withdrawn'])->save();
            }
            $event->forceFill(['status' => 'cancelled', 'status_reason' => $reason])->save();
            AuditTrail::record('sourcing.cancelled', $event, $by, ['reason' => $reason]);
        });
    }

    private static function approveAward(Award $award, SourcingEvent $event): void
    {
        $award->forceFill(['status' => 'approved', 'decided_at' => now()])->save();
        $event->forceFill(['status' => 'awarded'])->save();
        // ADR-0044: every bidder learns the outcome (never the prices).
        Notifications::later(SupplierNotices::class, 'awardOutcome', [$event->id]);
    }

    /**
     * @param  list<string>  $statuses
     */
    private static function requireStatus(SourcingEvent $event, array $statuses, string $message): void
    {
        if (! in_array($event->status, $statuses, true)) {
            throw ValidationException::withMessages(['event' => $message]);
        }
    }
}
