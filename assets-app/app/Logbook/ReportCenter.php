<?php

namespace App\Logbook;

use App\Logbook\Models\ApprovalDecision;
use App\Logbook\Models\AssetDisposal;
use App\Logbook\Models\AssetPolicy;
use App\Logbook\Models\AssetReplacement;
use App\Logbook\Models\AssetTransfer;
use App\Logbook\Models\AuditEvent;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\PolicyException;
use App\Logbook\Models\ResourceAssignment;
use App\Logbook\Models\Verification;
use App\Logbook\Models\VerificationItem;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * The reporting centre (ADR-0039 D3, brief §25): the RFP's report groups,
 * each a filtered table that pages, prints and exports (CSV, Excel, PDF).
 * Every report reads the records themselves, inside the viewer's branch
 * reach (Assets::visible), so totals reconcile with the registers.
 */
final class ReportCenter
{
    public const LIMIT = 5000;

    /** Reports that live on their own pages, listed in the centre too. */
    public const LINKS = [
        'assets' => ['Asset reports', 'Complete asset register, by branch, department, category, location, status, condition and ownership', 'reports.index'],
        'movements' => ['Movement', 'Asset movement history and internal movements', 'movements.index'],
        'audit' => ['Governance', 'Audit trail', 'audit.index'],
    ];

    /**
     * group, title, columns, rows(filters).
     *
     * @return array<string, array{group: string, title: string, columns: array<string, string>, rows: Closure, subject?: string}>
     */
    public static function reports(): array
    {
        $asset = fn (): Builder => Assets::visible()->where('kind', 'asset');
        $ids = fn () => $asset()->select('id');
        $date = fn (?CarbonImmutable $d): ?string => $d?->toDateString();
        $custodyRow = fn (ResourceAssignment $a) => [
            'asset' => $a->resource->label(), 'holder' => $a->holder(), 'type' => AllocationPolicy::TYPES[$a->allocation_type ?? 'individual'] ?? $a->allocation_type,
            'from' => $date($a->starts_on), 'due' => $date($a->expected_return_on), 'to' => $date($a->ends_on),
            'department' => Departments::names()[(string) $a->resource->department_id] ?? null,
        ];
        $custodyColumns = ['asset' => 'Asset', 'holder' => 'Custodian', 'type' => 'Allocation', 'department' => 'Department', 'from' => 'From', 'due' => 'Due back', 'to' => 'Until'];

        return [
            // ADR-0040 O5: organization, assignment and branch movement reports.
            ...OrgReports::reports(),
            // Custody and allocation.
            'current_allocations' => ['group' => 'Custody and allocation', 'title' => 'Current allocations', 'columns' => $custodyColumns,
                'rows' => fn (array $f) => self::open(self::custody($ids()))->when($f['search'] ?? null, fn ($q, $s) => $q->whereHas('resource', fn ($r) => $r->where('code', 'like', "%{$s}%")))
                    ->orderBy('starts_on')->limit(self::LIMIT)->get()->map($custodyRow)->values()->all()],
            'allocation_history' => ['group' => 'Custody and allocation', 'title' => 'Allocation history', 'columns' => $custodyColumns,
                'rows' => fn (array $f) => self::range(self::custody($ids()), 'starts_on', $f)->orderByDesc('starts_on')->limit(self::LIMIT)->get()->map($custodyRow)->values()->all()],
            'outstanding_returns' => ['group' => 'Custody and allocation', 'title' => 'Outstanding returns', 'columns' => $custodyColumns,
                'rows' => fn (array $f) => self::open(self::custody($ids()))->whereNotNull('expected_return_on')->orderBy('expected_return_on')->limit(self::LIMIT)->get()->map($custodyRow)->values()->all()],
            'overdue_returns' => ['group' => 'Custody and allocation', 'title' => 'Overdue returns', 'columns' => $custodyColumns,
                'rows' => fn (array $f) => self::open(self::custody($ids()))->whereDate('expected_return_on', '<', Assignments::today())->orderBy('expected_return_on')->limit(self::LIMIT)->get()->map($custodyRow)->values()->all()],
            'shared_equipment' => ['group' => 'Custody and allocation', 'title' => 'Shared equipment', 'columns' => $custodyColumns,
                'rows' => fn (array $f) => self::open(self::custody($ids()))->where(fn ($q) => $q->where('allocation_type', 'shared')->orWhereNotNull('department_id'))->limit(self::LIMIT)->get()->map($custodyRow)->values()->all()],
            'temporary_replacements' => ['group' => 'Custody and allocation', 'title' => 'Temporary replacements',
                'columns' => ['reference' => 'Reference', 'original' => 'Original', 'replacement' => 'Replacement', 'holder' => 'Holder', 'reason' => 'Reason', 'issued' => 'Issued', 'due' => 'Due back', 'status' => 'Status'],
                'rows' => fn (array $f) => self::range(AssetReplacement::query()->whereIn('original_resource_id', $ids())->with(['original:id,code,name', 'replacement:id,code,name']), 'created_at', $f)
                    ->latest()->limit(self::LIMIT)->get()->map(fn (AssetReplacement $r) => [
                        'reference' => $r->reference, 'original' => $r->original->label(), 'replacement' => $r->replacement->label(),
                        'holder' => AllocationPolicy::holderName($r->holder_type, $r->holder_id), 'reason' => $r->reason,
                        'issued' => $date($r->issued_on), 'due' => $date($r->expected_return_on),
                        'status' => $r->status === 'open' ? ($r->expected_return_on->toDateString() < Assignments::today() ? 'Overdue' : 'Out') : (AssetReplacement::RESOLUTIONS[$r->resolution ?? ''] ?? 'Resolved'),
                    ])->values()->all()],
            'policy_violations' => ['group' => 'Custody and allocation', 'title' => 'Allocation policy violations', 'columns' => $custodyColumns + ['reason' => 'Why flagged'],
                'rows' => fn (array $f) => self::open(self::custody($ids()))->whereNotNull('flagged_at')->limit(self::LIMIT)->get()
                    ->map(fn (ResourceAssignment $a) => [...$custodyRow($a), 'reason' => $a->flag_reason])->values()->all()],
            'policy_exceptions' => ['group' => 'Custody and allocation', 'title' => 'Approved policy exceptions and their history',
                'columns' => ['reference' => 'Reference', 'holder' => 'Holder', 'category' => 'Category', 'status' => 'Status', 'from' => 'From', 'until' => 'Expires', 'justification' => 'Justification', 'decided' => 'Decided by'],
                'rows' => fn (array $f) => self::range(PolicyException::query()->with('category:id,name'), 'created_at', $f)
                    ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))->latest()->limit(self::LIMIT)->get()->map(fn (PolicyException $e) => [
                        'reference' => $e->reference, 'holder' => AllocationPolicy::holderName($e->holder_type, $e->holder_id), 'category' => $e->category->name ?? null,
                        'status' => $e->displayStatus(Assignments::today()), 'from' => $date($e->effective_from), 'until' => $date($e->expires_on),
                        'justification' => $e->justification, 'decided' => $e->decided_by !== null ? Tasks::name($e->decided_by) : null,
                    ])->values()->all()],
            // Movements.
            'assets_in_transit' => ['group' => 'Movement', 'title' => 'Assets in transit',
                'columns' => ['reference' => 'Transfer', 'asset' => 'Asset', 'to' => 'To', 'carrier' => 'Carried by', 'dispatched' => 'Dispatched', 'expected' => 'Expected'],
                'rows' => fn (array $f) => self::transfers(['in_transit'], $ids(), $f, $date)],
            'unconfirmed_receipts' => ['group' => 'Movement', 'title' => 'Unconfirmed receipts (past expected arrival)',
                'columns' => ['reference' => 'Transfer', 'asset' => 'Asset', 'to' => 'To', 'carrier' => 'Carried by', 'dispatched' => 'Dispatched', 'expected' => 'Expected'],
                'rows' => fn (array $f) => array_values(array_filter(self::transfers(['in_transit'], $ids(), $f, $date), fn ($r) => $r['expected'] !== null && $r['expected'] < Assignments::today()))],
            'transfer_discrepancies' => ['group' => 'Movement', 'title' => 'Transfer discrepancies',
                'columns' => ['reference' => 'Transfer', 'asset' => 'Asset', 'to' => 'To', 'outcome' => 'Delivery', 'note' => 'Receiver note', 'resolution' => 'Resolution'],
                'rows' => fn (array $f) => AssetTransfer::query()->whereIn('resource_id', $ids())->whereNotNull('receipt_outcome')->where('receipt_outcome', '!=', 'received')
                    ->with('resource:id,code,name')->latest()->limit(self::LIMIT)->get()->map(fn (AssetTransfer $t) => [
                        'reference' => $t->reference, 'asset' => $t->resource->label(), 'to' => Transfers::destination($t),
                        'outcome' => AssetTransfer::OUTCOMES[$t->receipt_outcome ?? ''] ?? null, 'note' => $t->received_note,
                        'resolution' => $t->resolution !== null ? AssetTransfer::RESOLUTIONS[$t->resolution].': '.$t->resolution_note : 'Unresolved',
                    ])->values()->all()],
            // Maintenance.
            'under_repair' => ['group' => 'Maintenance', 'title' => 'Assets under repair',
                'columns' => ['reference' => 'Record', 'asset' => 'Asset', 'title' => 'Work', 'provider' => 'Provider', 'started' => 'Started', 'due' => 'Expected'],
                'rows' => fn (array $f) => Maintenance::query()->whereIn('resource_id', $ids())->where('status', 'in_progress')->with('resource:id,code,name')->limit(self::LIMIT)->get()
                    ->map(fn (Maintenance $m) => ['reference' => $m->reference, 'asset' => $m->resource->label(), 'title' => $m->title, 'provider' => $m->provider,
                        'started' => $m->started_at?->toDateString(), 'due' => $date($m->due_on)])->values()->all()],
            'repair_costs' => ['group' => 'Maintenance', 'title' => 'Repair cost report',
                'columns' => ['reference' => 'Record', 'asset' => 'Asset', 'title' => 'Work', 'completed' => 'Completed', 'cost' => 'Cost', 'currency' => 'Currency', 'claim' => 'Warranty claim'],
                'rows' => fn (array $f) => self::range(Maintenance::query()->whereIn('resource_id', $ids())->whereNotNull('cost'), 'completed_at', $f)->with('resource:id,code,name')
                    ->orderByDesc('completed_at')->limit(self::LIMIT)->get()->map(fn (Maintenance $m) => [
                        'reference' => $m->reference, 'asset' => $m->resource->label(), 'title' => $m->title, 'completed' => $m->completed_at?->toDateString(),
                        'cost' => $m->cost, 'currency' => $m->cost_currency, 'claim' => $m->warranty_claim_reference,
                    ])->values()->all()],
            'warranty_expiry' => ['group' => 'Maintenance', 'title' => 'Warranty expiry report',
                'columns' => ['asset' => 'Asset', 'supplier' => 'Supplier', 'expires' => 'Warranty until', 'days' => 'Days left'],
                'rows' => fn (array $f) => $asset()->whereNotNull('warranty_expires_on')->whereNotIn('lifecycle_stage', ['disposed', 'retired'])
                    ->when($f['to'] ?? null, fn ($q, $to) => $q->whereDate('warranty_expires_on', '<=', $to))->orderBy('warranty_expires_on')->limit(self::LIMIT)->get()
                    ->map(fn (LogResource $r) => ['asset' => $r->label(), 'supplier' => $r->supplier, 'expires' => $date($r->warranty_expires_on),
                        'days' => (int) CarbonImmutable::parse(Assignments::today())->diffInDays($r->warranty_expires_on, false)])->values()->all()],
            'warranty_claims' => ['group' => 'Maintenance', 'title' => 'Warranty claims',
                'columns' => ['reference' => 'Record', 'asset' => 'Asset', 'claim' => 'Claim reference', 'provider' => 'Provider', 'status' => 'Status'],
                'rows' => fn (array $f) => Maintenance::query()->whereIn('resource_id', $ids())->whereNotNull('warranty_claim_reference')->with('resource:id,code,name')->latest()->limit(self::LIMIT)->get()
                    ->map(fn (Maintenance $m) => ['reference' => $m->reference, 'asset' => $m->resource->label(), 'claim' => $m->warranty_claim_reference,
                        'provider' => $m->provider, 'status' => Maintenance::STATUSES[$m->status] ?? $m->status])->values()->all()],
            // Verification.
            'verification_summary' => ['group' => 'Verification', 'title' => 'Physical verification summary',
                'columns' => ['reference' => 'Campaign', 'title' => 'Title', 'status' => 'Status', 'due' => 'Due', 'expected' => 'Expected', 'verified' => 'Verified', 'missing' => 'Missing', 'discrepancies' => 'Discrepancies', 'unchecked' => 'Not checked'],
                'rows' => fn (array $f) => self::range(Verification::query(), 'created_at', $f)->latest()->limit(500)->get()->map(function (Verification $v) {
                    $items = VerificationItem::query()->where('verification_id', $v->id)->get();

                    return ['reference' => $v->reference, 'title' => $v->title, 'status' => $v->status, 'due' => $v->due_on?->toDateString(),
                        'expected' => $items->where('expected', true)->count(), 'verified' => $items->where('result', 'found')->count(),
                        'missing' => $items->where('result', 'missing')->count(), 'discrepancies' => $items->whereIn('result', Verification::DISCREPANCIES)->count() + $items->where('expected', false)->count(),
                        'unchecked' => $items->whereNull('result')->count()];
                })->values()->all()],
            'verification_findings' => ['group' => 'Verification', 'title' => 'Verification findings and their resolution',
                'columns' => ['campaign' => 'Campaign', 'asset' => 'Asset', 'result' => 'Finding', 'expected' => 'Expected', 'seen' => 'Seen', 'resolution' => 'Resolution', 'by' => 'Resolved by'],
                'rows' => fn (array $f) => VerificationItem::query()->whereIn('resource_id', $ids())
                    ->where(fn ($q) => $q->whereIn('result', Verification::DISCREPANCIES)->orWhere('expected', false)->orWhereNull('result'))
                    ->when($f['status'] ?? null, fn ($q, $s) => $s === 'missing' ? $q->where('result', 'missing') : ($s === 'outstanding' ? $q->whereNull('result') : $q->where('result', $s)))
                    ->with('resource:id,code,name')->latest('updated_at')->limit(self::LIMIT)->get()->map(fn (VerificationItem $i) => [
                        'campaign' => Verification::query()->whereKey($i->verification_id)->value('reference'), 'asset' => $i->resource->label(),
                        'result' => $i->result === null ? 'Not checked yet' : (! $i->expected ? 'Unexpected asset' : (Verification::RESULTS[$i->result] ?? $i->result)),
                        'expected' => trim(($i->expected_location ?? '').' '.($i->expected_holder ?? '')) ?: null,
                        'seen' => trim(($i->seen_holder ?? '').' '.($i->note ?? '')) ?: null,
                        'resolution' => $i->resolution !== null ? ucfirst($i->resolution).($i->resolution_note !== null ? ': '.$i->resolution_note : '') : null,
                        'by' => $i->resolved_by !== null ? Tasks::name($i->resolved_by) : null,
                    ])->values()->all()],
            // Governance.
            'approval_history' => ['group' => 'Governance', 'title' => 'Approval history',
                'columns' => ['when' => 'When', 'type' => 'Request', 'step' => 'Step', 'decision' => 'Decision', 'by' => 'By', 'note' => 'Note'],
                'rows' => fn (array $f) => self::range(ApprovalDecision::query(), 'created_at', $f)->latest('created_at')->limit(self::LIMIT)->get()->map(fn (ApprovalDecision $d) => [
                    'when' => $d->created_at?->toIso8601String(), 'type' => ApprovalFlow::TYPES[$d->subject_type] ?? $d->subject_type, 'step' => $d->step,
                    'decision' => $d->decision === 'approve' ? 'Approved' : 'Rejected', 'by' => Tasks::name($d->decided_by), 'note' => $d->note,
                ])->values()->all()],
            'pending_approvals' => ['group' => 'Governance', 'title' => 'Pending approvals',
                'columns' => ['type' => 'Request', 'reference' => 'Reference', 'title' => 'What', 'by' => 'Asked by', 'due' => 'Due', 'overdue' => 'Overdue'],
                'rows' => fn (array $f) => array_map(fn ($r) => ['type' => $r['typeLabel'], 'reference' => $r['reference'], 'title' => $r['title'], 'by' => $r['requestedBy'],
                    'due' => $r['due'], 'overdue' => $r['overdue'] ? 'Yes' : 'No'], Approvals::pending())],
            'policy_acknowledgements' => ['group' => 'Governance', 'title' => 'Policy acknowledgements',
                'columns' => ['policy' => 'Policy', 'version' => 'Version', 'person' => 'Person', 'acknowledged' => 'Acknowledged', 'how' => 'How'],
                'rows' => function (array $f) {
                    $out = [];
                    foreach (AssetPolicy::query()->whereNull('archived_at')->orderBy('title')->get() as $policy) {
                        $version = AssetPolicies::current($policy);
                        if ($version === null) {
                            continue;
                        }
                        foreach (AssetPolicies::status($policy) as $s) {
                            if (($f['status'] ?? null) === 'outstanding' && $s['acknowledged']) {
                                continue;
                            }
                            $out[] = ['policy' => $policy->title, 'version' => $version->version, 'person' => $s['name'],
                                'acknowledged' => $s['acknowledged'] ? substr((string) $s['at'], 0, 10) : 'Not acknowledged', 'how' => $s['method']];
                        }
                    }

                    return $out;
                }],
            'disposal_history' => ['group' => 'Governance', 'title' => 'Retirement and disposal history',
                'columns' => ['reference' => 'Reference', 'asset' => 'Asset', 'method' => 'Method', 'status' => 'Status', 'on' => 'Disposed on', 'sanitization' => 'Data sanitization', 'approved' => 'Approved by'],
                'rows' => fn (array $f) => self::range(AssetDisposal::query()->whereIn('resource_id', $ids())->with('resource:id,code,name'), 'created_at', $f)->latest()->limit(self::LIMIT)->get()
                    ->map(fn (AssetDisposal $d) => ['reference' => $d->reference, 'asset' => $d->resource->label(), 'method' => AssetDisposal::METHODS[$d->method] ?? $d->method,
                        'status' => AssetDisposal::STATUSES[$d->status] ?? $d->status, 'on' => $date($d->disposed_on),
                        'sanitization' => $d->sanitization_method !== null ? AssetDisposal::SANITIZATION[$d->sanitization_method].' ('.$d->sanitization_reference.')' : ($d->stores_data ? 'Required' : 'Not needed'),
                        'approved' => $d->decided_by !== null ? Tasks::name($d->decided_by) : null])->values()->all()],
            'security_events' => ['group' => 'Governance', 'title' => 'Exports and permission-sensitive events',
                'columns' => ['when' => 'When', 'action' => 'Action', 'subject' => 'Subject', 'by' => 'By'],
                'rows' => fn (array $f) => self::range(AuditEvent::query()->where(fn ($q) => $q->where('action', 'report.exported')->orWhere('action', 'like', 'allocation_rule.%')
                    ->orWhere('action', 'like', 'approval_rule.%')->orWhere('action', 'like', 'policy_exception.%')), 'created_at', $f)->latest()->limit(self::LIMIT)->get()
                    ->map(fn (AuditEvent $e) => ['when' => $e->created_at->toIso8601String(), 'action' => $e->action, 'subject' => $e->subject_label, 'by' => $e->user_name])->values()->all()],
        ];
    }

    /**
     * @param  list<string>  $statuses
     * @param  array<string, string|null>  $f
     * @return array<int, array<string, mixed>>
     */
    private static function transfers(array $statuses, mixed $ids, array $f, Closure $date): array
    {
        return AssetTransfer::query()->whereIn('resource_id', $ids)->whereIn('status', $statuses)->with(['resource:id,code,name', 'consignment'])
            ->orderBy('dispatched_at')->limit(self::LIMIT)->get()->map(fn (AssetTransfer $t) => [
                'reference' => $t->reference, 'asset' => $t->resource->label(), 'to' => Transfers::destination($t), 'carrier' => $t->consignment?->carrier,
                'dispatched' => $t->dispatched_at?->toDateString(), 'expected' => $date($t->consignment?->expected_arrival_on),
            ])->values()->all();
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<T>  $query
     * @param  array<string, string|null>  $f
     * @return Builder<T>
     */
    private static function range(Builder $query, string $column, array $f): Builder
    {
        return $query
            ->when($f['from'] ?? null, fn ($w, $from) => $w->where($column, '>=', $from.' 00:00:00'))
            ->when($f['to'] ?? null, fn ($w, $to) => $w->where($column, '<=', $to.' 23:59:59'));
    }

    /** @return Builder<ResourceAssignment> */
    private static function custody(mixed $ids): Builder
    {
        return ResourceAssignment::query()->where('role', 'custodian')->whereIn('log_resource_id', $ids)->with('resource:id,code,name,department_id');
    }

    /**
     * @param  Builder<ResourceAssignment>  $query
     * @return Builder<ResourceAssignment>
     */
    private static function open(Builder $query): Builder
    {
        return $query->whereNull('ended_at')->where(fn ($w) => $w->whereNull('ends_on')->orWhereDate('ends_on', '>=', Assignments::today()));
    }
}
