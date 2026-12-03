<?php

namespace App\Http\Controllers;

use App\Logbook\AllocationPolicy;
use App\Logbook\AssetPolicies;
use App\Logbook\Departments;
use App\Logbook\Models\AssetPolicy;
use App\Logbook\Models\AssetPolicyVersion;
use App\Logbook\Models\Person;
use App\Logbook\Models\PolicyAcknowledgement;
use App\Models\User;
use App\Models\WorkspaceMember;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Acceptable-use and asset policies (ADR-0039 phase A3). Who may do what is
 * decided in AssetPolicies; every member reads the policies addressed to
 * them and acknowledges the version in force.
 */
class AssetPolicyController extends Controller
{
    public function index(): Response
    {
        $user = $this->user();
        $manages = AssetPolicies::manages();
        $policies = AssetPolicy::query()->when(! $manages, fn ($q) => $q->whereNull('archived_at'))->orderBy('title')->get();
        $published = AssetPolicyVersion::query()->where('status', 'published')->get()->keyBy('policy_id');
        $mine = PolicyAcknowledgement::query()->where('holder_type', 'user')->where('holder_id', $user->id)->pluck('policy_version_id')->flip();

        return Inertia::render('asset-policies/index', [
            'policies' => $policies
                ->filter(fn (AssetPolicy $p) => $manages || ($published->has($p->id) && AssetPolicies::applies($p, 'user', $user->id)))
                ->map(function (AssetPolicy $p) use ($published, $mine, $user, $manages) {
                    $current = $published->get($p->id);
                    $status = $manages && AssetPolicies::oversees() ? AssetPolicies::status($p) : null;

                    return [
                        'id' => $p->id, 'title' => $p->title, 'topic' => AssetPolicy::TOPICS[$p->topic] ?? $p->topic,
                        'archived' => $p->archived_at !== null,
                        'version' => $current?->version, 'effectiveFrom' => $current?->effective_from->toDateString(),
                        'forMe' => $current !== null && AssetPolicies::applies($p, 'user', $user->id),
                        'acknowledgedByMe' => $current !== null && $mine->has($current->id),
                        'outstanding' => $status !== null ? count(array_filter($status, fn ($r) => ! $r['acknowledged'])) : null,
                        'audience' => $status !== null ? count($status) : null,
                    ];
                })->values()->all(),
            'topics' => AssetPolicy::TOPICS,
            'departments' => array_map(fn ($d) => ['value' => $d->id, 'label' => $d->name], Departments::all()),
            'can' => ['manage' => $manages],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $policy = AssetPolicies::create($request->all(), $this->user());

        return to_route('asset-policies.show', ['policy' => $policy->id])->with('success', 'Policy saved as a draft. Publish it when it is ready.');
    }

    public function show(string $policy): Response
    {
        $policy = AssetPolicy::query()->findOrFail($policy);
        $user = $this->user();
        $manages = AssetPolicies::manages();
        $current = AssetPolicies::current($policy);
        abort_unless($manages || AssetPolicies::oversees() || ($current !== null && AssetPolicies::applies($policy, 'user', $user->id)), 403);
        $versions = AssetPolicyVersion::query()->where('policy_id', $policy->id)
            ->when(! $manages, fn ($q) => $q->where('status', '!=', 'draft'))->orderByDesc('version')->get();
        $counts = PolicyAcknowledgement::query()->where('policy_id', $policy->id)->toBase()
            ->select('policy_version_id')->selectRaw('count(*) as n')->groupBy('policy_version_id')->pluck('n', 'policy_version_id');
        $names = User::query()->whereIn('id', $versions->pluck('published_by')->filter())->pluck('name', 'id');
        $oversees = AssetPolicies::oversees();

        return Inertia::render('asset-policies/show', [
            'policy' => [
                'id' => $policy->id, 'title' => $policy->title, 'topic' => $policy->topic, 'topicLabel' => AssetPolicy::TOPICS[$policy->topic] ?? $policy->topic,
                'audience' => $policy->audience, 'departmentIds' => $policy->department_ids ?? [],
                'departments' => array_values(array_intersect_key(Departments::names(), array_flip($policy->department_ids ?? []))),
                'archived' => $policy->archived_at !== null,
            ],
            'versions' => $versions->map(fn (AssetPolicyVersion $v) => [
                'id' => $v->id, 'version' => $v->version, 'status' => $v->status, 'content' => $v->content, 'changeNote' => $v->change_note,
                'effectiveFrom' => $v->effective_from->toDateString(), 'publishedAt' => $v->published_at?->toIso8601String(),
                'publishedBy' => $v->published_by !== null ? ($names[$v->published_by] ?? null) : null,
                'acknowledgements' => (int) ($counts[$v->id] ?? 0),
            ])->values()->all(),
            'mine' => $current !== null ? PolicyAcknowledgement::query()->where('policy_version_id', $current->id)
                ->where('holder_type', 'user')->where('holder_id', $user->id)->first()?->acknowledged_at->toIso8601String() : null,
            'forMe' => $current !== null && AssetPolicies::applies($policy, 'user', $user->id),
            'status' => $oversees ? AssetPolicies::status($policy) : null,
            'history' => $oversees ? PolicyAcknowledgement::query()->where('policy_id', $policy->id)->with('version:id,version')
                ->latest('acknowledged_at')->limit(200)->get()->map(fn (PolicyAcknowledgement $a) => [
                    'id' => $a->id, 'holder' => AllocationPolicy::holderName($a->holder_type, $a->holder_id), 'version' => $a->version->version,
                    'at' => $a->acknowledged_at->toIso8601String(), 'method' => PolicyAcknowledgement::METHODS[$a->method] ?? $a->method, 'note' => $a->note,
                ])->values()->all() : null,
            'options' => $manages ? [
                'topics' => AssetPolicy::TOPICS,
                'departments' => array_map(fn ($d) => ['value' => $d->id, 'label' => $d->name], Departments::all()),
                'members' => WorkspaceMember::options(),
                'people' => Person::query()->whereNull('user_id')->whereNotIn('employment_status', Person::INACTIVE)->orderBy('name')
                    ->get(['id', 'name'])->map(fn (Person $p) => ['value' => $p->id, 'label' => $p->name])->values()->all(),
            ] : null,
            'can' => ['manage' => $manages],
        ]);
    }

    public function update(Request $request, string $policy): RedirectResponse
    {
        AssetPolicies::update(AssetPolicy::query()->findOrFail($policy), $request->all(), $this->user());

        return back()->with('success', 'Policy details saved.');
    }

    public function draft(Request $request, string $policy): RedirectResponse
    {
        $version = AssetPolicies::saveDraft(AssetPolicy::query()->findOrFail($policy), $request->all(), $this->user());

        return back()->with('success', "Draft of version {$version->version} saved.");
    }

    public function publish(string $policy): RedirectResponse
    {
        $version = AssetPolicies::publish(AssetPolicy::query()->findOrFail($policy), $this->user());

        return back()->with('success', "Version {$version->version} published. Everyone it addresses is asked to acknowledge it.");
    }

    public function archive(string $policy): RedirectResponse
    {
        AssetPolicies::archive(AssetPolicy::query()->findOrFail($policy), $this->user());

        return back()->with('success', 'Policy archived. Its versions and acknowledgements are kept.');
    }

    public function acknowledge(string $policy): RedirectResponse
    {
        AssetPolicies::acknowledge(AssetPolicy::query()->findOrFail($policy), $this->user());

        return back()->with('success', 'Thank you: your acknowledgement is recorded.');
    }

    public function recordPaper(Request $request, string $policy): RedirectResponse
    {
        $ack = AssetPolicies::recordPaper(AssetPolicy::query()->findOrFail($policy), $request->all(), $this->user());

        return back()->with('success', AllocationPolicy::holderName($ack->holder_type, $ack->holder_id).'\'s signed form is recorded.');
    }
}
