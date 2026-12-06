<?php

namespace App\Http\Controllers;

use App\Models\WorkspaceMember;
use App\Procurement\Committees;
use App\Procurement\Models\Committee;
use App\Procurement\Models\CommitteeMember;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Evaluation committees (ADR-0041 D6): named sets of people with a role
 * each, chosen on sourcing events.
 */
class CommitteeController extends Controller
{
    public function index(): Response
    {
        $uses = DB::table('sourcing_events')->whereNotNull('committee_id')->select('committee_id')->selectRaw('count(*) as n')
            ->groupBy('committee_id')->pluck('n', 'committee_id');

        return Inertia::render('committees/index', [
            'committees' => Committees::all()->map(fn (Committee $c) => [
                'id' => $c->id, 'name' => $c->name, 'description' => $c->description, 'active' => $c->active,
                'events' => (int) ($uses[$c->id] ?? 0),
                'members' => $c->members->map(fn (CommitteeMember $m) => [
                    'id' => $m->id, 'userId' => $m->user_id, 'name' => $m->user_name, 'role' => $m->role, 'roleLabel' => Committee::ROLES[$m->role] ?? $m->role,
                ])->all(),
            ])->all(),
            'roles' => collect(Committee::ROLES)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values()->all(),
            'members' => WorkspaceMember::options(),
            'canManage' => Gate::allows('procurement.sourcing.manage'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $committee = Committees::save(null, $this->validated($request), $this->user());

        return back()->with('success', "{$committee->name} added. Add its members.");
    }

    public function update(Request $request, Committee $committee): RedirectResponse
    {
        Committees::save($committee, $this->validated($request), $this->user());

        return back()->with('success', 'Saved.');
    }

    public function setMember(Request $request, Committee $committee): RedirectResponse
    {
        $data = $request->validate(['user_id' => ['required', 'uuid'], 'role' => ['required', Rule::in(array_keys(Committee::ROLES))]]);
        $member = Committees::setMember($committee, $data['user_id'], $data['role'], $this->user());

        return back()->with('success', "{$member->user_name} is on {$committee->name}. Events already issued keep the members they had.");
    }

    public function removeMember(Committee $committee, CommitteeMember $member): RedirectResponse
    {
        Committees::removeMember($committee, $member, $this->user());

        return back()->with('success', "{$member->user_name} left {$committee->name}. Events already issued keep the members they had.");
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'active' => ['boolean'],
        ]);
    }
}
