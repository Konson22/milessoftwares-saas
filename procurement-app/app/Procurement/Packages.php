<?php

namespace App\Procurement;

use App\Models\User;
use App\Procurement\Models\AuditEvent;
use App\Procurement\Models\Award;
use App\Procurement\Models\Committee;
use App\Procurement\Models\ConflictDeclaration;
use App\Procurement\Models\Document;
use App\Procurement\Models\EvaluationCriterion;
use App\Procurement\Models\EvaluationScore;
use App\Procurement\Models\PurchaseOrder;
use App\Procurement\Models\Quotation;
use App\Procurement\Models\Receipt;
use App\Procurement\Models\RequisitionLine;
use App\Procurement\Models\SourcingEvent;
use App\Procurement\Models\Supplier;
use App\Procurement\Models\SupplierInvoice;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * The procurement file of one sourcing event (ADR-0041 Phase 2): everything
 * an auditor or donor asks for, in one ZIP. A printable summary
 * (summary.html) of:
 *
 * - the requisition;
 * - the policy the event followed;
 * - every approval;
 * - invitations, offers, evaluation scores, committee and declarations;
 * - the award, orders, receipts and invoices;
 * - the audit trail.
 *
 * It also carries every file attached to those records, under attachments/.
 *
 * Sealed prices are left out until the bids were opened (D4), and nothing
 * here is stored: each download is built from the records and recorded.
 */
final class Packages
{
    /**
     * Builds the ZIP in a temporary file and returns its path; the caller
     * sends it and deletes it.
     */
    public static function build(SourcingEvent $event, User $by): string
    {
        $data = self::data($event);
        $path = tempnam(sys_get_temp_dir(), 'procurement-package-');
        if ($path === false) {
            throw new RuntimeException('No temporary file for the package.');
        }
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The package could not be written.');
        }

        $used = [];
        $files = [];
        $disk = Storage::disk('local');
        foreach ($data['documents'] as $document) {
            $name = self::entryName($document['folder'], $document['name'], $used);
            if ($disk->exists($document['path'])) {
                $zip->addFromString($name, (string) $disk->get($document['path']));
                $files[] = ['name' => $name, 'record' => $document['record'], 'missing' => false];
            } else {
                $files[] = ['name' => $name, 'record' => $document['record'], 'missing' => true];
            }
        }
        $zip->addFromString('summary.html', view('packages.summary', [...$data, 'files' => $files, 'preparedBy' => $by->name, 'preparedAt' => now()])->render());
        $zip->close();

        AuditTrail::record('sourcing.package_downloaded', $event, $by, ['files' => count($files), 'prices' => $data['pricesOpen']]);

        return $path;
    }

    public static function downloadName(SourcingEvent $event): string
    {
        return (preg_replace('/[^A-Za-z0-9-]+/', '-', $event->number) ?? 'event').'-procurement-file.zip';
    }

    /**
     * @return array<string, mixed>
     */
    public static function data(SourcingEvent $event): array
    {
        $event->load(['requisition.lines', 'invited', 'criteria']);
        $requisition = $event->requisition;
        $pricesOpen = $event->pricesOpen();
        $comparison = collect(Sourcing::comparison($event));
        $quotations = Quotation::query()->with(['supplier', 'scores'])->where('sourcing_event_id', $event->id)->orderBy('created_at')->get();
        $awards = Award::query()->with(['supplier', 'recommender', 'quotation'])->where('sourcing_event_id', $event->id)->orderBy('created_at')->get();
        $orders = PurchaseOrder::query()->with(['supplier', 'receipts', 'invoices'])->where('sourcing_event_id', $event->id)->orderBy('created_at')->get();
        $receipts = $orders->flatMap(fn (PurchaseOrder $o) => $o->receipts);
        $invoices = $orders->flatMap(fn (PurchaseOrder $o) => $o->invoices);
        $conflicted = Committees::conflicted($event);
        $base = Money::base();

        // The records of this file, for approvals, the audit trail and attachments.
        $records = [
            'requisition' => [$requisition->id],
            'sourcing' => [$event->id],
            'quotation' => $quotations->pluck('id')->all(),
            'award' => $awards->pluck('id')->all(),
            'order' => $orders->pluck('id')->all(),
            'receipt' => $receipts->pluck('id')->all(),
            'invoice' => $invoices->pluck('id')->all(),
        ];

        $approvals = [];
        foreach (['requisition' => [$requisition], 'sourcing' => [$event], 'award' => $awards->all(), 'order' => $orders->all()] as $type => $documents) {
            foreach ($documents as $document) {
                foreach (Approvals::history($type, $document) as $row) {
                    $approvals[] = ['type' => Approvals::LABELS[$type], 'number' => Approvals::summary($document)['number'], ...$row];
                }
            }
        }

        $labels = [
            'requisition' => $requisition->number,
            'sourcing' => $event->number,
            ...$quotations->mapWithKeys(fn (Quotation $q) => [$q->id => 'Offer from '.$q->supplier->name])->all(),
        ];
        $documents = Document::query()->where(function ($query) use ($records) {
            foreach ($records as $type => $ids) {
                if ($ids !== []) {
                    $query->orWhere(fn ($q) => $q->where('subject_type', $type)->whereIn('subject_id', $ids));
                }
            }
        })->orderBy('created_at')->get()->map(fn (Document $d) => [
            'folder' => (string) $d->getAttribute('subject_type'),
            'name' => $d->name,
            'path' => (string) $d->getAttribute('path'),
            'record' => $labels[$d->getAttribute('subject_id')] ?? $labels[$d->getAttribute('subject_type')] ?? (string) $d->getAttribute('subject_type'),
        ])->all();

        $ids = collect($records)->flatten()->all();
        $audit = AuditEvent::query()->whereIn('subject_id', $ids)->orderBy('created_at')->get()->map(fn (AuditEvent $a) => [
            'at' => $a->created_at, 'action' => (string) $a->getAttribute('action'), 'subject' => (string) $a->getAttribute('subject_label'),
            'by' => $a->getAttribute('user_name'),
            // Sealed amounts never reach the audit details; the details are kept as recorded.
            'details' => $a->getAttribute('details'),
        ])->all();

        return [
            'event' => $event,
            'methodLabel' => Sourcing::LABELS[$event->method],
            'evaluationLabel' => Sourcing::EVALUATION_METHODS[$event->evaluation_method ?? 'lowest_compliant'],
            'policy' => $event->policy(),
            'pricesOpen' => $pricesOpen,
            'base' => $base,
            'requisition' => $requisition,
            'requester' => User::query()->whereKey($requisition->requester_id)->value('name'),
            'lines' => $requisition->lines->map(fn (RequisitionLine $l) => [
                'description' => $l->getAttribute('description'), 'quantity' => $l->getAttribute('quantity'), 'unit' => $l->getAttribute('unit'),
                'funding' => $l->getAttribute('funding_reference'),
            ])->all(),
            'approvals' => $approvals,
            'invited' => $event->invited->map(fn (Supplier $s) => $s->name)->all(),
            'criteria' => $event->criteria->map(fn (EvaluationCriterion $c) => [
                'id' => $c->id, 'name' => $c->name, 'kind' => $c->kind, 'mandatory' => $c->mandatory, 'max' => $c->max_score, 'weight' => $c->weight,
            ])->all(),
            'quotations' => $quotations->map(function (Quotation $q) use ($comparison, $pricesOpen, $base, $conflicted) {
                $row = $comparison->first(fn (array $r) => $r['quotation']->id === $q->id);

                return [
                    'supplier' => $q->supplier->name, 'status' => $q->status, 'received' => $q->created_at,
                    'late' => $q->late, 'eligible' => $q->eligible, 'lateReason' => $q->late_reason,
                    'total' => $pricesOpen ? Money::format($q->total_minor, $q->currency) : null,
                    'totalBase' => $pricesOpen ? Money::format($q->total_base_minor, $base) : null,
                    'compliance' => $row['compliance'] ?? null, 'technical' => $row['technical_percent'] ?? null,
                    'points' => $pricesOpen ? ($row['total_points'] ?? null) : null, 'rank' => $pricesOpen ? ($row['rank'] ?? null) : null,
                    'scores' => $q->scores->sortBy('evaluator_name')->map(fn (EvaluationScore $s) => [
                        'criterion' => $s->getAttribute('criterion_id'), 'evaluator' => $s->getAttribute('evaluator_name'),
                        'passed' => $s->getAttribute('passed'), 'score' => $s->getAttribute('score'), 'note' => $s->getAttribute('note'),
                        'counted' => ! in_array($s->getAttribute('evaluator_id'), $conflicted, true),
                    ])->values()->all(),
                ];
            })->all(),
            'committee' => [
                'name' => $event->committee_id !== null ? Committee::query()->whereKey($event->committee_id)->value('name') : null,
                'members' => array_map(fn (array $m) => [...$m, 'roleLabel' => Committee::ROLES[$m['role']] ?? $m['role']], $event->committeeMembers()),
                'declarations' => $event->declarations()->get()->map(fn (ConflictDeclaration $d) => [
                    'name' => $d->user_name, 'conflict' => $d->has_conflict, 'details' => $d->details, 'at' => $d->declared_at,
                ])->all(),
            ],
            'bidsOpenedBy' => $event->bids_opened_by !== null ? User::query()->whereKey($event->bids_opened_by)->value('name') : null,
            'awards' => $awards->map(fn (Award $a) => [
                'supplier' => $a->supplier->name, 'status' => $a->status, 'justification' => $a->justification, 'deviation' => $a->deviation_reason,
                'by' => $a->recommender->name, 'total' => Money::format($a->quotation->total_minor, $a->quotation->currency),
            ])->all(),
            'orders' => $orders->map(fn (PurchaseOrder $o) => [
                'number' => $o->number, 'supplier' => $o->supplier->name, 'status' => $o->status, 'revision' => $o->revision,
                'total' => Money::format($o->total_minor, $o->currency),
                'receipts' => $o->receipts->map(fn (Receipt $r) => ['number' => $r->number, 'inspection' => $r->inspection, 'by' => $r->received_by_name, 'at' => $r->created_at])->all(),
                'invoices' => $o->invoices->map(fn (SupplierInvoice $i) => [
                    'number' => $i->number, 'amount' => Money::format($i->amount_minor, $i->currency), 'match' => $i->match_status, 'status' => $i->status, 'payment' => $i->payment_status,
                ])->all(),
            ])->all(),
            'audit' => $audit,
            'documents' => $documents,
        ];
    }

    /**
     * A unique, safe path inside the ZIP.
     *
     * @param  array<string, true>  $used
     */
    private static function entryName(string $folder, string $name, array &$used): string
    {
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $stem = Str::slug(pathinfo($name, PATHINFO_FILENAME)) ?: 'document';
        $file = 'attachments/'.Str::slug($folder).'/'.$stem.($extension !== '' ? '.'.Str::lower(preg_replace('/[^A-Za-z0-9]/', '', $extension) ?? '') : '');
        $candidate = $file;
        for ($i = 2; isset($used[$candidate]); $i++) {
            $candidate = preg_replace('/(\.[a-z0-9]+)?$/', "-{$i}$1", $file, 1) ?? $file.$i;
        }
        $used[$candidate] = true;

        return $candidate;
    }
}
