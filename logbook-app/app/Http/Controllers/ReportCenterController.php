<?php

namespace App\Http\Controllers;

use App\Logbook\AuditTrail;
use App\Logbook\Member;
use App\Logbook\MemberScopes;
use App\Logbook\Models\Branch;
use App\Logbook\Models\Location;
use App\Logbook\Models\Person;
use App\Logbook\OrgReports;
use App\Logbook\ReportCenter;
use App\Models\Workspace;
use App\Support\TableExport;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * The reporting centre (ADR-0039 D3, brief §25). Reading needs
 * reports.view; exporting reports.export, and every export is audited.
 */
class ReportCenterController extends Controller
{
    public function index(): Response
    {
        $groups = [];
        foreach (ReportCenter::reports() as $key => $r) {
            $groups[$r['group']][] = ['key' => $key, 'title' => $r['title']];
        }

        return Inertia::render('reports/center', [
            'groups' => $groups,
            'links' => array_map(fn ($l) => ['group' => $l[0], 'title' => $l[1], 'url' => route($l[2])], array_values(ReportCenter::LINKS)),
            'canExport' => Member::current()->can('logbook.reports.export'),
        ]);
    }

    public function show(Request $request, string $report): Response
    {
        [$definition, $filters] = $this->definition($request, $report);
        $rows = ($definition['rows'])($filters);
        $page = max(1, (int) $request->query('page', '1'));

        return Inertia::render('reports/center-show', [
            'reportKey' => $report, 'title' => $definition['title'], 'group' => $definition['group'], 'columns' => $definition['columns'],
            'rows' => array_slice($rows, ($page - 1) * 50, 50), 'total' => count($rows), 'page' => $page, 'pages' => max(1, (int) ceil(count($rows) / 50)),
            'filters' => $filters, 'canExport' => Member::current()->can('logbook.reports.export'), 'limit' => ReportCenter::LIMIT,
            // ADR-0040 O5: branch and subject (office, store or staff member) filters.
            'branches' => Branch::query()->orderByDesc('is_main')->orderBy('name')->get()->filter(fn (Branch $b) => MemberScopes::reachesBranch($b->id))
                ->map(fn (Branch $b) => ['value' => $b->id, 'label' => $b->name])->values(),
            'subject' => isset($definition['subject']) ? ['kind' => $definition['subject'], 'options' => OrgReports::subjects($definition['subject'])] : null,
        ]);
    }

    public function export(Request $request, string $report, string $format): HttpResponse
    {
        [$definition, $filters] = $this->definition($request, $report);
        $rows = ($definition['rows'])($filters);
        AuditTrail::export("center.{$report}.{$format}", $this->user(), ['filters' => array_filter($filters), 'rows' => count($rows)]);
        $applied = array_values(array_filter([
            ($filters['from'] ?? null) !== null ? "From {$filters['from']}" : null, ($filters['to'] ?? null) !== null ? "To {$filters['to']}" : null,
            ($filters['status'] ?? null) !== null ? "Status {$filters['status']}" : null, ($filters['search'] ?? null) !== null ? "Search \"{$filters['search']}\"" : null,
            ($filters['branch'] ?? null) !== null ? 'Branch '.Branch::query()->whereKey($filters['branch'])->value('name') : null,
            ($filters['subject'] ?? null) !== null ? 'For '.(Person::query()->whereKey($filters['subject'])->value('name') ?? Location::query()->whereKey($filters['subject'])->value('name')) : null,
        ]));

        return TableExport::download($format, str_replace('_', '-', $report), $definition['title'], $definition['columns'], $rows, $applied, Workspace::current()?->display_name);
    }

    /** @return array{0: array{group: string, title: string, columns: array<string, string>, rows: \Closure, subject?: string}, 1: array<string, string|null>} */
    private function definition(Request $request, string $report): array
    {
        $definition = ReportCenter::reports()[$report] ?? abort(404);
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable', 'string', 'max:40'], 'search' => ['nullable', 'string', 'max:100'],
            'branch' => ['nullable', 'uuid'], 'subject' => ['nullable', 'uuid'],
        ]);
        // A branch outside the member's reach shows nothing rather than everything.
        if (($data['branch'] ?? null) !== null && (! Branch::query()->whereKey($data['branch'])->exists() || ! MemberScopes::reachesBranch($data['branch']))) {
            abort(404);
        }

        return [$definition, ['from' => $data['from'] ?? null, 'to' => $data['to'] ?? null, 'status' => $data['status'] ?? null, 'search' => $data['search'] ?? null,
            'branch' => $data['branch'] ?? null, 'subject' => $data['subject'] ?? null]];
    }
}
