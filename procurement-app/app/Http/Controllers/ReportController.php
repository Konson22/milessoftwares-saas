<?php

namespace App\Http\Controllers;

use App\Procurement\Figures;
use App\Procurement\Models\Committee;
use App\Procurement\Models\PurchaseOrder;
use App\Procurement\Models\SourcingEvent;
use App\Procurement\Models\SupplierInvoice;
use App\Procurement\Money;
use App\Procurement\Sourcing;
use App\Procurement\SourcingReports;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Tracked purchasing, in the workspace currency: committed (approved
 * orders), invoiced by suppliers and paid as recorded by hand. Orders are
 * commitments, not expenditure; Finance reports actual spending.
 */
class ReportController extends Controller
{
    public const DIMENSIONS = ['supplier', 'department', 'method', 'month'];

    public function index(Request $request): Response
    {
        $data = $request->validate([
            'by' => ['nullable', Rule::in(self::DIMENSIONS)],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $by = $data['by'] ?? 'supplier';
        $base = Money::base();

        return Inertia::render('reports/index', [
            'by' => $by,
            'from' => $data['from'] ?? null,
            'to' => $data['to'] ?? null,
            'currency' => $base,
            'rows' => array_map(fn (array $row) => [
                'label' => $row['label'],
                'orders' => $row['orders'],
                'committed' => self::major($row['committedMinor'], $base),
                'invoiced' => self::major($row['invoicedMinor'], $base),
                'paidExternally' => self::major($row['paidExternallyMinor'], $base),
            ], Figures::by($by, $data['from'] ?? null, $data['to'] ?? null)),
            'totals' => array_map(fn (int $minor) => self::major($minor, $base), Figures::amounts()),
            // ADR-0041: competition, deviations, late offers, conflicts, cycle times, supplier compliance.
            'sourcing' => SourcingReports::summary($data['from'] ?? null, $data['to'] ?? null),
            'unpaidInvoices' => SupplierInvoice::query()->with(['supplier:id,name', 'order:id,number'])
                ->where('status', 'recorded')->where('payment_status', 'unpaid')->where('finance_status', 'none')
                ->orderByRaw('due_date is null')->orderBy('due_date')->limit(100)->get()
                ->map(fn (SupplierInvoice $i) => [
                    'id' => $i->id, 'number' => $i->number, 'supplier' => $i->supplier->name, 'orderId' => $i->purchase_order_id,
                    'order' => $i->order->number, 'amount' => self::major($i->amount_minor, $i->currency), 'currency' => $i->currency,
                    'dueDate' => self::date($i->getAttribute('due_date')), 'matchStatus' => $i->match_status,
                ]),
        ]);
    }

    /**
     * Every sourcing event as CSV (ADR-0041): method, policy, offers,
     * award and its deviation, committee and conflicts. No bid prices.
     */
    public function exportEvents(): StreamedResponse
    {
        return response()->streamDownload(function () {
            $out = fopen('php://output', 'w');
            assert($out !== false);
            fputcsv($out, ['Event', 'Title', 'Method', 'Status', 'Policy profile', 'Sealed', 'Bids opened', 'Requisition', 'Offers received', 'Eligible offers', 'Late offers', 'Expected', 'Evaluation method', 'Committee', 'Conflicts declared', 'Awarded to', 'Award status', 'Deviation', 'Issued', 'Closed'], escape: '');
            $committees = Committee::query()->pluck('name', 'id');
            SourcingEvent::query()->with(['requisition:id,number', 'awards.supplier:id,name'])->withCount([
                'quotations as received_count' => fn ($q) => $q->where('status', 'received'),
                'quotations as eligible_count' => fn ($q) => $q->where('status', 'received')->where('eligible', true),
                'quotations as late_count' => fn ($q) => $q->where('status', 'received')->where('late', true),
                'declarations as conflicts_count' => fn ($q) => $q->where('has_conflict', true),
            ])->orderBy('number')->chunk(500, function ($events) use ($out, $committees) {
                foreach ($events as $e) {
                    /** @var SourcingEvent $e */
                    $policy = $e->policy();
                    $award = $e->awards->first();
                    self::row($out, [
                        $e->number, $e->title, Sourcing::LABELS[$e->method] ?? $e->method, $e->status, $policy['profile'] ?? '', $e->sealed ? 'yes' : 'no',
                        self::date($e->bids_opened_at), $e->requisition->number,
                        $e->getAttribute('received_count'), $e->getAttribute('eligible_count'), $e->getAttribute('late_count'), $policy['min_quotations'],
                        Sourcing::EVALUATION_METHODS[$e->evaluation_method ?? 'lowest_compliant'], $e->committee_id !== null ? ($committees[$e->committee_id] ?? '') : '',
                        $e->getAttribute('conflicts_count'), $award?->supplier->name, $award?->status, trim((string) $award?->deviation_reason) !== '' ? 'yes' : 'no',
                        self::date($e->getAttribute('issued_at')), self::date($e->getAttribute('closed_at')),
                    ]);
                }
            });
            fclose($out);
        }, 'sourcing-events-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * Every order as CSV, for audit and spreadsheets.
     */
    public function export(): StreamedResponse
    {
        $base = Money::base();

        return response()->streamDownload(function () use ($base) {
            $out = fopen('php://output', 'w');
            assert($out !== false);
            fputcsv($out, ['Order', 'Revision', 'Status', 'Supplier', 'Method', 'Department', 'Currency', 'Total', "Total ({$base})", 'Approved', 'Issued', 'Delivery date', 'Requisition', 'Project reference', 'Funding reference'], escape: '');
            PurchaseOrder::query()->with(['supplier:id,name', 'requisition:id,number'])->orderBy('number')->chunk(500, function ($orders) use ($out, $base) {
                foreach ($orders as $o) {
                    /** @var PurchaseOrder $o */
                    self::row($out, [
                        $o->number, $o->revision, $o->status, $o->supplier->name, Sourcing::LABELS[$o->method] ?? $o->method,
                        $o->getAttribute('department_name'), $o->currency, Money::major($o->total_minor, $o->currency), Money::major($o->total_base_minor, $base),
                        self::date($o->getAttribute('approved_at')), self::date($o->getAttribute('issued_at')), self::date($o->getAttribute('delivery_date')),
                        $o->requisition?->number, $o->getAttribute('project_reference'), $o->getAttribute('funding_reference'),
                    ]);
                }
            });
            fclose($out);
        }, 'purchase-orders-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * One CSV row. Text typed by users (supplier names, titles, references)
     * that starts like a formula is prefixed with ' so a spreadsheet shows it
     * instead of running it.
     *
     * @param  resource  $out
     * @param  list<mixed>  $cells
     */
    private static function row($out, array $cells): void
    {
        fputcsv($out, array_map(fn (mixed $cell) => is_string($cell) && ! is_numeric($cell) && preg_match('/^[=+\-@\t\r]/', $cell) === 1 ? "'".$cell : $cell, $cells), escape: '');
    }
}
