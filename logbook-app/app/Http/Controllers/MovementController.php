<?php

namespace App\Http\Controllers;

use App\Logbook\Assets;
use App\Logbook\AuditTrail;
use App\Logbook\Handovers;
use App\Logbook\Member;
use App\Logbook\Models\AssetMovement;
use App\Logbook\Models\Branch;
use App\Logbook\Models\LogResource;
use App\Logbook\Movements;
use App\Logbook\Tasks;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The asset movement history (ADR-0039 phase B1, brief §17): searchable,
 * exportable, never edited; corrections are rows of their own.
 */
class MovementController extends Controller
{
    public static function views(?Member $member = null): bool
    {
        $member ??= Member::current();

        return Handovers::officer($member) || $member->can('logbook.reports.view') || $member->can('logbook.audit.view');
    }

    public function index(Request $request): Response
    {
        abort_unless(self::views(), 403);
        $filters = $this->filters($request);
        $page = $this->query($filters)->with('resource:id,code,name')->latest('occurred_at')->latest('id')->paginate(50)->withQueryString();
        $names = [];
        $branches = Branch::query()->pluck('name', 'id');
        foreach ($page->items() as $m) {
            foreach ([$m->initiated_by, $m->approved_by, $m->executed_by, $m->received_by] as $id) {
                if ($id !== null && ! isset($names[$id])) {
                    $names[$id] = Tasks::name($id);
                }
            }
        }

        return Inertia::render('movements/index', [
            'filters' => $filters,
            'kinds' => AssetMovement::KINDS,
            // ADR-0040 O4: store, office, staff… on each side, and branches.
            'sides' => Movements::SIDES,
            'branches' => $branches->map(fn ($name, $id) => ['value' => $id, 'label' => $name])->values(),
            'movements' => $page->through(fn (AssetMovement $m) => [
                'id' => $m->id, 'kind' => $m->kind, 'kindLabel' => AssetMovement::KINDS[$m->kind] ?? $m->kind,
                'asset' => ['id' => $m->log_resource_id, 'label' => $m->resource->label()],
                'fromHolder' => $m->from_holder, 'toHolder' => $m->to_holder, 'fromLocation' => $m->from_location, 'toLocation' => $m->to_location,
                'occurredAt' => $m->occurred_at->toIso8601String(), 'reason' => $m->reason,
                'initiatedBy' => $m->initiated_by !== null ? $names[$m->initiated_by] : null,
                'approvedBy' => $m->approved_by !== null ? $names[$m->approved_by] : null,
                'executedBy' => $m->executed_by !== null ? $names[$m->executed_by] : null,
                'source' => $m->source_reference, 'corrects' => $m->corrects_id,
                'fromSide' => $m->from_assignment, 'toSide' => $m->to_assignment,
                'fromCustodian' => $m->from_custodian, 'toCustodian' => $m->to_custodian,
                'fromBranch' => $m->from_branch_id !== null ? ($branches[$m->from_branch_id] ?? null) : null,
                'toBranch' => $m->to_branch_id !== null ? ($branches[$m->to_branch_id] ?? null) : null,
                'condition' => $m->condition !== null ? (LogResource::CONDITIONS[$m->condition] ?? $m->condition) : null,
                'receivedBy' => $m->received_by !== null ? $names[$m->received_by] : null,
            ]),
            'can' => ['correct' => Handovers::officer(), 'export' => Member::current()->can('logbook.reports.export')],
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        abort_unless(self::views() && Member::current()->can('logbook.reports.export'), 403);
        $filters = $this->filters($request);
        AuditTrail::export('movements', $this->user(), ['filters' => array_filter($filters)]);

        return response()->streamDownload(function () use ($filters) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            $branches = Branch::query()->pluck('name', 'id');
            fputcsv($out, ['When (UTC)', 'Asset ID', 'Asset', 'Movement', 'From custodian', 'To custodian', 'From location', 'To location', 'Reason', 'Initiated by', 'Approved by', 'Executed by', 'Related record', 'Corrects',
                'From branch', 'To branch', 'From assignment', 'To assignment', 'From accountable', 'To accountable', 'Condition', 'Received by'], escape: '');
            $this->query($filters)->with('resource:id,code,name')->orderBy('occurred_at')->orderBy('id')
                ->chunk(500, function ($rows) use ($out, $branches) {
                    foreach ($rows as $m) {
                        /** @var AssetMovement $m */
                        fputcsv($out, [
                            $m->occurred_at->toIso8601String(), $m->resource->code, $m->resource->name, AssetMovement::KINDS[$m->kind] ?? $m->kind,
                            $m->from_holder, $m->to_holder, $m->from_location, $m->to_location, $m->reason,
                            $m->initiated_by !== null ? Tasks::name($m->initiated_by) : '', $m->approved_by !== null ? Tasks::name($m->approved_by) : '',
                            $m->executed_by !== null ? Tasks::name($m->executed_by) : '', $m->source_reference, $m->corrects_id,
                            $branches[$m->from_branch_id] ?? '', $branches[$m->to_branch_id] ?? '',
                            Movements::SIDES[$m->from_assignment] ?? '', Movements::SIDES[$m->to_assignment] ?? '',
                            $m->from_custodian, $m->to_custodian, $m->condition, $m->received_by !== null ? Tasks::name($m->received_by) : '',
                        ], escape: '');
                    }
                });
            fclose($out);
        }, 'asset-movements.csv', ['Content-Type' => 'text/csv']);
    }

    public function correct(Request $request, string $movement): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $movement = $this->query([])->findOrFail($movement);
        Movements::correct($movement, $data['reason'], $this->user());

        return back()->with('success', 'Correction recorded. The original movement stays as it was.');
    }

    /**
     * @param  array<string, string|null>  $filters
     * @return Builder<AssetMovement>
     */
    private function query(array $filters): Builder
    {
        $query = AssetMovement::query()->whereIn('log_resource_id', Assets::visible()->select('id'));
        if (($filters['asset'] ?? null) !== null) {
            $query->where('log_resource_id', $filters['asset']);
        }
        if (($filters['search'] ?? null) !== null) {
            $term = '%'.mb_strtolower((string) $filters['search']).'%';
            $query->where(fn (Builder $q) => $q->whereRaw('lower(from_holder) like ?', [$term])->orWhereRaw('lower(to_holder) like ?', [$term])
                ->orWhereRaw('lower(coalesce(source_reference, \'\')) like ?', [$term])
                ->orWhereIn('log_resource_id', LogResource::query()->select('id')->where(fn ($r) => $r->whereRaw('lower(code) like ?', [$term])
                    ->orWhereRaw('lower(name) like ?', [$term])->orWhereRaw('lower(coalesce(serial_number, \'\')) like ?', [$term]))));
        }
        if (($filters['kind'] ?? null) !== null) {
            $query->where('kind', $filters['kind']);
        }
        // ADR-0040 O4: by path (store to office…) and branch, either side.
        foreach (['from_side' => 'from_assignment', 'to_side' => 'to_assignment'] as $key => $column) {
            if (($filters[$key] ?? null) !== null) {
                $query->where($column, $filters[$key]);
            }
        }
        if (($filters['branch'] ?? null) !== null) {
            $query->where(fn (Builder $q) => $q->where('from_branch_id', $filters['branch'])->orWhere('to_branch_id', $filters['branch']));
        }
        if (($filters['from'] ?? null) !== null) {
            $query->where('occurred_at', '>=', $filters['from'].' 00:00:00');
        }
        if (($filters['to'] ?? null) !== null) {
            $query->where('occurred_at', '<=', $filters['to'].' 23:59:59');
        }

        return $query;
    }

    /** @return array<string, string|null> */
    private function filters(Request $request): array
    {
        $data = $request->validate([
            'asset' => ['nullable', 'uuid'], 'search' => ['nullable', 'string', 'max:100'],
            'kind' => ['nullable', Rule::in(array_keys(AssetMovement::KINDS))],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'from_side' => ['nullable', Rule::in(array_keys(Movements::SIDES))], 'to_side' => ['nullable', Rule::in(array_keys(Movements::SIDES))],
            'branch' => ['nullable', 'uuid'],
        ]);

        return [
            'asset' => $data['asset'] ?? null, 'search' => $data['search'] ?? null, 'kind' => $data['kind'] ?? null,
            'from' => $data['from'] ?? null, 'to' => $data['to'] ?? null,
            'from_side' => $data['from_side'] ?? null, 'to_side' => $data['to_side'] ?? null, 'branch' => $data['branch'] ?? null,
        ];
    }
}
