<?php

namespace App\Http\Controllers;

use App\Logbook\Access;
use App\Logbook\Departments;
use App\Logbook\Exceptions;
use App\Logbook\Member;
use App\Logbook\Models\AccessGrant;
use App\Logbook\Models\AuditEvent;
use App\Logbook\Models\Entry;
use App\Logbook\Models\EntryReview;
use App\Logbook\Models\LogException;
use App\Logbook\Models\Person;
use App\Logbook\Models\ResourceAssignment;
use App\Logbook\Models\Task;
use App\Logbook\Personnel;
use App\Logbook\Tasks;
use App\Models\Workspace;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Miles\PlatformClient\Api\NotVisible;
use Miles\PlatformClient\Api\PlatformApi;
use Miles\PlatformClient\Api\PlatformUnavailable;
use Miles\PlatformClient\Tenancy\CurrentTenant;

/**
 * Personnel profiles (ADR-0033 D1), for people managers. The People page
 * keeps accounts, roles and invitations (Central's); a profile keeps the
 * person at work and shows what they do in Logbook, within the logbooks
 * the manager reaches.
 */
class PersonController extends Controller
{
    public function __construct(private readonly PlatformApi $platform) {}

    /** A person without an account. */
    public function store(Request $request): RedirectResponse
    {
        $person = Personnel::add($request->validate(Personnel::rules()), $this->user());

        return to_route('people.profiles.show', $person->id)->with('success', "{$person->name} was added. They can be named in records; they need an account to submit or review.");
    }

    /** Opens a member's profile, making it the first time. */
    public function forMember(Request $request): RedirectResponse
    {
        $data = $request->validate(['user_id' => ['required', 'uuid']]);
        $member = collect($this->members())->firstWhere('sub', $data['user_id']);
        abort_if($member === null, 404, 'This person is not a member of the workspace.');
        // Their department: the first department one of their Logbook roles is given in.
        // A people manager for some departments opens only the people working in them.
        $departments = [];
        foreach ($this->applicationMembers() as $candidate) {
            if (($candidate['sub'] ?? null) !== $data['user_id']) {
                continue;
            }
            foreach ((array) ($candidate['roles'] ?? []) as $role) {
                if (is_array($role) && is_string($role['department_id'] ?? null) && $role['department_id'] !== '') {
                    $departments[] = $role['department_id'];
                }
            }
        }
        $reach = Member::current()->reach(Personnel::PERMISSION);
        if ($reach !== null) {
            $departments = array_values(array_intersect($departments, $reach));
            abort_if($departments === [], 403, 'This person works outside the departments you look after.');
        }
        $person = Personnel::forMember($data['user_id'], (string) $member['name'], str_contains((string) $member['sign_in_name'], '@') ? (string) $member['sign_in_name'] : null, $departments[0] ?? null, $this->user());
        abort_unless(Personnel::visible()->whereKey($person->id)->exists(), 403, 'This profile is kept in a department you do not look after.');

        return to_route('people.profiles.show', $person->id);
    }

    public function show(string $person): Response
    {
        $person = $this->find($person);
        $departments = Departments::names();
        $positions = Personnel::positionNames();
        $tz = Workspace::current()->timezone ?? 'UTC';
        $at = fn (?CarbonInterface $t) => $t?->setTimezone($tz)->format('Y-m-d H:i');
        $userId = $person->user_id;
        $member = $userId === null ? null : collect($this->applicationMembers())->firstWhere('sub', $userId);

        // What they do, within the logbooks this manager reaches.
        $entries = $userId === null ? null : Access::entries()->where('created_by', $userId);
        $reviews = $userId === null ? null : EntryReview::query()->where('reviewer_id', $userId)->whereIn('log_entry_id', Access::entries()->select('id'));
        $issues = $userId === null ? null : Exceptions::visible()->where('raised_by', $userId);
        $tasks = $userId === null ? null : Tasks::visible()->where('assignee_id', $userId);

        return Inertia::render('people/show', [
            'person' => [
                'id' => $person->id, 'name' => $person->name, 'employeeId' => $person->employee_id, 'email' => $person->email, 'phone' => $person->phone,
                'departmentId' => $person->department_id, 'department' => $departments[$person->department_id ?? ''] ?? null,
                'positionId' => $person->position_id, 'position' => $positions[$person->position_id ?? ''] ?? null,
                'supervisorId' => $person->supervisor_id, 'supervisor' => $person->supervisor?->name,
                'employmentStatus' => $person->employment_status, 'notes' => $person->notes,
                'licenceClasses' => implode(', ', $person->licence_classes ?? []), 'licenceExpiresOn' => $person->licence_expires_on?->toDateString(),
                'hasAccount' => $person->hasAccount(), 'signInName' => $member['sign_in_name'] ?? null,
                'access' => $member === null ? null : ($member['application_access'] ?? null),
                'roles' => $member === null ? [] : array_values(array_unique(array_map(fn (array $r) => (string) $r['role'], $member['roles'] ?? []))),
            ],
            'roleNames' => array_column(PeopleController::roles(), 'name', 'key'),
            'options' => [
                'departments' => collect($departments)->map(fn ($name, $id) => ['value' => $id, 'label' => $name])->values(),
                'positions' => collect($positions)->map(fn ($title, $id) => ['value' => $id, 'label' => $title])->values(),
                'supervisors' => Personnel::visible()->whereKeyNot($person->id)->whereNotIn('employment_status', Person::INACTIVE)->orderBy('name')->get(['id', 'name'])
                    ->map(fn (Person $p) => ['value' => $p->id, 'label' => $p->name])->values(),
                'statuses' => collect(Person::LABELS)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
                // Accounts without a profile yet, for linking a person added without one.
                'accounts' => $person->hasAccount() ? [] : collect($this->members())
                    ->reject(fn (array $m) => Person::query()->where('user_id', $m['sub'])->exists())
                    ->map(fn (array $m) => ['value' => $m['sub'], 'label' => $m['name'].' · '.$m['sign_in_name']])->values(),
            ],
            'logbooks' => $userId === null ? [] : AccessGrant::query()->where('user_id', $userId)->with('logbook:id,name', 'sheet:id,code')->get()
                ->map(fn (AccessGrant $g) => ['id' => $g->id, 'logbook' => $g->logbook->name, 'role' => $g->role, 'sheet' => $g->sheet?->code])->sortBy('logbook')->values(),
            'assets' => $userId === null ? [] : ResourceAssignment::query()->where('user_id', $userId)->with('resource:id,code,name')
                ->orderByRaw('ended_at is not null')->orderByDesc('starts_on')->limit(30)->get()
                ->map(fn (ResourceAssignment $a) => [
                    'id' => $a->id, 'resourceId' => $a->log_resource_id, 'asset' => $a->resource->code.' · '.$a->resource->name,
                    'from' => $a->starts_on->toDateString(), 'to' => $a->ends_on?->toDateString(), 'ended' => $a->ended_at !== null,
                ])->values(),
            'counts' => [
                'entries' => $entries?->clone()->whereNotNull('submitted_at')->count() ?? 0,
                'drafts' => $entries?->clone()->where('status', 'draft')->count() ?? 0,
                'reviews' => $reviews?->clone()->count() ?? 0,
                'issues' => $issues?->clone()->count() ?? 0,
                'openTasks' => $tasks?->clone()->whereIn('status', Task::OPEN)->count() ?? 0,
            ],
            'entries' => $entries === null ? [] : $entries->clone()->whereNotNull('submitted_at')->with('sheet:id,code,name')->latest('submitted_at')->limit(10)->get()
                ->map(fn (Entry $e) => ['id' => $e->id, 'reference' => $e->reference, 'sheet' => $e->sheet->code.' · '.$e->sheet->name, 'status' => $e->status, 'at' => $at($e->submitted_at)])->values(),
            'reviews' => $reviews === null ? [] : $reviews->clone()->with('entry:id,reference')->latest('decided_at')->limit(10)->get()
                ->map(fn (EntryReview $r) => ['id' => $r->id, 'entryId' => $r->log_entry_id, 'reference' => $r->entry?->reference, 'decision' => $r->decision, 'at' => $at($r->decided_at)])->values(),
            'issues' => $issues === null ? [] : $issues->clone()->latest()->limit(10)->get()
                ->map(fn (LogException $x) => ['id' => $x->id, 'reference' => $x->reference, 'title' => $x->title, 'severity' => $x->severity, 'status' => $x->status, 'at' => $at($x->created_at)])->values(),
            'tasks' => $tasks === null ? [] : $tasks->clone()->whereIn('status', Task::OPEN)->orderBy('due_at')->limit(10)->get()
                ->map(fn (Task $t) => ['id' => $t->id, 'reference' => $t->reference, 'title' => $t->title, 'status' => $t->status, 'due' => $at($t->due_at)])->values(),
            'history' => AuditEvent::query()->where('subject_type', 'person')->where('subject_id', $person->id)->latest()->limit(30)->get()
                ->map(fn (AuditEvent $e) => ['id' => $e->id, 'action' => $e->action, 'user' => $e->user_name, 'at' => $at($e->created_at), 'details' => $e->details])->values(),
        ]);
    }

    public function update(Request $request, string $person): RedirectResponse
    {
        $person = $this->find($person);
        Personnel::update($person, $request->validate(Personnel::rules($person)), $this->user());

        return back()->with('success', 'Profile saved.');
    }

    public function link(Request $request, string $person): RedirectResponse
    {
        $person = $this->find($person);
        $data = $request->validate(['user_id' => ['required', 'uuid']]);
        abort_unless(collect($this->members())->contains('sub', $data['user_id']), 422, 'This account is not a member of the workspace.');
        Personnel::linkAccount($person, $data['user_id'], $this->user());

        return back()->with('success', 'Account linked. Their records from now on are attributed to this profile.');
    }

    private function find(string $id): Person
    {
        return Personnel::visible()->with('supervisor:id,name')->findOrFail($id);
    }

    /** @return list<array<string, mixed>> */
    private function members(): array
    {
        try {
            return $this->platform->workspaceMembers(app(CurrentTenant::class)->require()->id);
        } catch (NotVisible|PlatformUnavailable) {
            return [];
        }
    }

    /** @return list<array<string, mixed>> */
    private function applicationMembers(): array
    {
        try {
            return $this->platform->applicationMembers(app(CurrentTenant::class)->require()->id);
        } catch (NotVisible|PlatformUnavailable) {
            return [];
        }
    }
}
