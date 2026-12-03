<?php

namespace App\Http\Controllers;

use App\Logbook\AllocationPolicy;
use App\Logbook\Assets;
use App\Logbook\Assignments;
use App\Logbook\Handovers;
use App\Logbook\Member;
use App\Logbook\Models\AssetHandover;
use App\Logbook\Models\AssetReplacement;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\Person;
use App\Logbook\Models\ResourceAssignment;
use App\Logbook\Replacements;
use App\Models\User;
use App\Models\Workspace;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Issue and return (ADR-0039 phase A2): handover records, returns waiting
 * for receipt, outstanding returns and temporary replacements. Who may do
 * what is decided in Handovers and Replacements.
 */
class HandoverController extends Controller
{
    public function index(): Response
    {
        $user = $this->user();
        $member = Member::current();
        $officer = Handovers::officer($member);
        $oversees = $officer || $member->can('logbook.reports.view') || $member->can('logbook.audit.view');
        $today = Assignments::today();
        $reach = Assets::visible($member)->select('id');
        $openCustody = fn ($q) => $q->where('role', 'custodian')->whereIn('log_resource_id', $reach)->whereNull('ended_at')
            ->where(fn ($w) => $w->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today));
        $returning = AssetHandover::query()->where('status', 'awaiting_receipt')->pluck('assignment_id')->flip();

        return Inertia::render('handovers/index', [
            // ADR-0040 O3: their own, and offices' handovers they answer for.
            'toAcknowledge' => AssetHandover::query()->where(fn ($q) => $q->where(fn ($h) => $h->where('holder_type', 'user')->where('holder_id', $user->id))
                ->orWhereIn('accountable_person_id', Person::query()->where('user_id', $user->id)->select('id')))
                ->whereNull('holder_acknowledged_at')->where('status', '!=', 'cancelled')->with('resource:id,code,name')->latest()->get()
                ->map(fn (AssetHandover $h) => self::row($h))->values()->all(),
            'myAssets' => ResourceAssignment::query()->tap($openCustody)->where('user_id', $user->id)->with('resource:id,code,name')->get()
                ->map(fn (ResourceAssignment $a) => self::custody($a, $returning->has($a->id)))->values()->all(),
            'toReceive' => $oversees ? AssetHandover::query()->where('status', 'awaiting_receipt')->whereIn('log_resource_id', $reach)->with(['resource:id,code,name', 'returnLocation'])
                ->oldest()->get()->map(fn (AssetHandover $h) => self::row($h))->values()->all() : [],
            'outstanding' => $oversees ? ResourceAssignment::query()->tap($openCustody)->whereNotNull('expected_return_on')
                ->with('resource:id,code,name')->orderBy('expected_return_on')->limit(200)->get()
                ->map(fn (ResourceAssignment $a) => self::custody($a, $returning->has($a->id)))->values()->all() : [],
            'replacements' => $oversees ? AssetReplacement::query()->whereIn('original_resource_id', $reach)->with(['original:id,code,name', 'replacement:id,code,name', 'maintenance:id,reference', 'replacementAssignment'])
                ->where(fn ($q) => $q->where('status', 'open')->orWhere('resolved_at', '>=', now()->subDays(30)))
                ->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")->orderBy('expected_return_on')->get()
                ->map(fn (AssetReplacement $r) => Replacements::present($r))->values()->all() : [],
            'register' => Handovers::visible($member)->with('resource:id,code,name')->latest()->limit(50)->get()
                ->map(fn (AssetHandover $h) => self::row($h))->values()->all(),
            'options' => [
                'locations' => Location::query()->where('active', true)->get()->map(fn (Location $l) => ['value' => $l->id, 'label' => $l->path()])
                    ->sortBy('label')->values()->all(),
                'conditions' => LogResource::CONDITIONS,
                'held' => $officer ? ResourceAssignment::query()->tap($openCustody)->where(fn ($q) => $q->whereNotNull('user_id')->orWhereNotNull('person_id'))
                    ->with('resource:id,code,name')->get()
                    ->map(fn (ResourceAssignment $a) => ['value' => $a->log_resource_id, 'label' => $a->resource->label().' — '.$a->holder()])
                    ->sortBy('label')->values()->all() : [],
                'available' => $officer ? Assets::visible($member)->where('kind', 'asset')->where('operational_status', 'available')
                    ->whereNotIn('lifecycle_stage', ['disposed', 'retired', 'decommissioned'])->orderBy('code')->limit(500)->get(['id', 'code', 'name'])
                    ->map(fn (LogResource $r) => ['value' => $r->id, 'label' => $r->label()])->values()->all() : [],
                'maintenance' => $officer ? Maintenance::query()->whereIn('status', Maintenance::OPEN)->get(['id', 'reference', 'resource_id', 'title'])
                    ->map(fn (Maintenance $m) => ['value' => $m->id, 'label' => "{$m->reference} · {$m->title}", 'resourceId' => $m->resource_id])->values()->all() : [],
            ],
            'can' => ['officer' => $officer],
        ]);
    }

    public function startReturn(Request $request, string $assignment): RedirectResponse
    {
        $custody = ResourceAssignment::query()->findOrFail($assignment);
        $handover = Handovers::startReturn($custody, $request->all(), $this->user());

        return back()->with('success', "Return {$handover->reference} recorded. An asset officer confirms receipt; custody ends then.");
    }

    public function receive(Request $request, string $handover): RedirectResponse
    {
        $handover = Handovers::receive(AssetHandover::query()->findOrFail($handover), $this->user(), $request->string('reason')->toString() ?: null);

        return back()->with('success', "{$handover->reference}: receipt confirmed, custody ended.");
    }

    public function cancel(string $handover): RedirectResponse
    {
        $handover = Handovers::cancelReturn(AssetHandover::query()->findOrFail($handover), $this->user());

        return back()->with('success', "{$handover->reference} cancelled.");
    }

    public function acknowledge(string $handover): RedirectResponse
    {
        Handovers::acknowledge(AssetHandover::query()->findOrFail($handover), $this->user());

        return back()->with('success', 'Your acknowledgement is recorded.');
    }

    public function paper(Request $request, string $handover): RedirectResponse
    {
        $note = $request->string('note')->toString() ?: $request->string('reason')->toString();
        Handovers::recordPaper(AssetHandover::query()->findOrFail($handover), $this->user(), $note ?: null);

        return back()->with('success', 'Signed form recorded.');
    }

    /** The printable handover form, for whoever may see the record. */
    public function pdf(string $handover): \Symfony\Component\HttpFoundation\Response
    {
        $handover = Handovers::visible()->with(['resource', 'returnLocation', 'officer:id,name', 'creator:id,name', 'assignment'])->findOrFail($handover);

        return Pdf::loadView('logbook.handover-pdf', [
            'handover' => $handover,
            'holder' => $handover->assignment->holder(),
            'accountable' => $handover->accountable_person_id !== null ? Person::query()->whereKey($handover->accountable_person_id)->value('name') : null,
            'organization' => Workspace::current()?->display_name,
            'timezone' => Assignments::timezone(),
            'conditions' => LogResource::CONDITIONS,
            'ackRecorder' => $handover->holder_ack_recorded_by !== null ? User::query()->find($handover->holder_ack_recorded_by)?->name : null,
        ])->setPaper('a4')->download("{$handover->reference}.pdf");
    }

    public function storeReplacement(Request $request): RedirectResponse
    {
        $replacement = Replacements::create($request->all(), $this->user());

        return back()->with('success', "Replacement {$replacement->reference} issued until {$replacement->expected_return_on->toDateString()}.");
    }

    public function permanent(Request $request, string $replacement): RedirectResponse
    {
        $replacement = Replacements::makePermanent(AssetReplacement::query()->findOrFail($replacement), $this->user(), $request->string('reason')->toString() ?: null);

        return back()->with('success', "{$replacement->reference}: the replacement is now a permanent assignment.");
    }

    public function resolve(Request $request, string $replacement): RedirectResponse
    {
        $replacement = Replacements::resolve(AssetReplacement::query()->findOrFail($replacement), $this->user(), $request->string('reason')->toString() ?: null);

        return back()->with('success', "{$replacement->reference} resolved.");
    }

    /** @return array<string, mixed> */
    private static function row(AssetHandover $h): array
    {
        return [
            'id' => $h->id, 'reference' => $h->reference, 'kind' => $h->kind, 'status' => $h->status,
            'statusLabel' => AssetHandover::STATUSES[$h->status] ?? $h->status,
            'asset' => ['id' => $h->log_resource_id, 'label' => $h->resource->label()],
            'holder' => $h->holder_type === 'user' || $h->holder_type === 'person' ? AllocationPolicy::holderName($h->holder_type, $h->holder_id) : $h->assignment()->first()?->holder(),
            'holderType' => $h->holder_type,
            'source' => $h->source, 'sourceReference' => $h->source_reference,
            'accessories' => $h->accessories ?? [], 'missing' => $h->missing_accessories ?? [],
            'condition' => $h->condition !== null ? (LogResource::CONDITIONS[$h->condition] ?? $h->condition) : null,
            'faults' => $h->faults, 'damaged' => $h->damaged, 'returnLocation' => $h->returnLocation?->path(), 'remarks' => $h->remarks,
            'at' => $h->created_at?->toIso8601String(), 'confirmedAt' => $h->officer_confirmed_at?->toIso8601String(),
            'acknowledgedAt' => $h->holder_acknowledged_at?->toIso8601String(), 'ackMethod' => $h->holder_ack_method,
            'awaitsHolder' => $h->awaitsHolder(),
            'accountable' => $h->accountable_person_id !== null ? Person::query()->whereKey($h->accountable_person_id)->value('name') : null,
        ];
    }

    /** @return array<string, mixed> */
    private static function custody(ResourceAssignment $a, bool $returning): array
    {
        return [
            'id' => $a->id, 'asset' => ['id' => $a->log_resource_id, 'label' => $a->resource->label()], 'holder' => $a->holder(),
            'type' => $a->allocation_type, 'since' => $a->starts_on->toDateString(), 'due' => $a->expected_return_on?->toDateString(),
            'overdue' => $a->expected_return_on !== null && $a->expected_return_on->toDateString() < Assignments::today(),
            'returning' => $returning,
        ];
    }
}
