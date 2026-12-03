<?php

use App\Logbook\Models\AssetPolicy;
use App\Logbook\Models\AssetPolicyVersion;
use App\Logbook\Models\Person;
use App\Logbook\Models\PolicyAcknowledgement;

/*
 * ADR-0039 phase A3 (brief §19; acceptance scenario 13): versioned
 * acceptable-use policies, acknowledgements per version kept when a new
 * version is published, paper forms recorded by an officer, and the list
 * of those who have not acknowledged.
 */

const FIELD_DEPARTMENT = '01a1f5aa-0000-7000-8000-0000000000f1';

beforeEach(function () {
    $this->team = team();
    $this->platform()->departments['acme'] = [
        ['id' => FIELD_DEPARTMENT, 'branch_id' => null, 'parent_department_id' => null, 'name' => 'Field', 'code' => 'FLD', 'status' => 'active'],
    ];
    as_($this->team['manager'], 'logbook_manager');
});

function aupText(string $extra = ''): string
{
    return "ICT assets are for official work only. Report loss within 24 hours. {$extra}";
}

it('publishes versions and keeps earlier acknowledgements (scenario 13)', function () {
    $this->post(p('asset-policies'), ['title' => 'Acceptable use of ICT assets', 'topic' => 'permitted_use', 'content' => aupText()])->assertRedirect();
    $policy = inTenant(fn () => AssetPolicy::query()->sole());

    // A draft asks nobody anything.
    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p("asset-policies/{$policy->id}/acknowledge"))->assertSessionHasErrors('policy');

    as_($this->team['manager'], 'logbook_manager');
    $this->post(p("asset-policies/{$policy->id}/publish"))->assertSessionHasNoErrors();

    as_($this->team['writer'], 'logbook_contributor');
    $this->get(p('asset-policies'))->assertInertia(fn ($page) => $page->where('policies.0.acknowledgedByMe', false)->where('policies.0.forMe', true));
    $this->post(p("asset-policies/{$policy->id}/acknowledge"))->assertSessionHasNoErrors();
    $this->post(p("asset-policies/{$policy->id}/acknowledge"))->assertSessionHasErrors('policy');
    // Contributors do not write policies.
    $this->put(p("asset-policies/{$policy->id}/draft"), ['content' => aupText('v2')])->assertForbidden();

    as_($this->team['manager'], 'logbook_manager');
    $this->put(p("asset-policies/{$policy->id}/draft"), ['content' => aupText('Personal software needs ICT approval.'), 'change_note' => 'Software rule'])->assertSessionHasNoErrors();
    $this->post(p("asset-policies/{$policy->id}/publish"))->assertSessionHasNoErrors();

    $versions = inTenant(fn () => AssetPolicyVersion::query()->orderBy('version')->get());
    expect($versions->pluck('status')->all())->toBe(['superseded', 'published']);
    // The old acknowledgement stays, on version 1; version 2 needs a new one.
    $acks = inTenant(fn () => PolicyAcknowledgement::query()->with('version')->get());
    expect($acks)->toHaveCount(1)->and($acks[0]->version->version)->toBe(1);

    $this->get(p("asset-policies/{$policy->id}"))->assertInertia(fn ($page) => $page
        ->where('history.0.version', 1)
        ->where('status', fn ($rows) => collect($rows)->firstWhere('name', 'Writer')['acknowledged'] === false));

    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p("asset-policies/{$policy->id}/acknowledge"))->assertSessionHasNoErrors();
    expect(inTenant(fn () => PolicyAcknowledgement::query()->count()))->toBe(2);
});

it('records signed paper forms for people without a login, and lists who is outstanding', function () {
    $staff = inTenant(fn () => Person::query()->create(['name' => 'Gate Guard', 'employment_status' => 'active', 'department_id' => FIELD_DEPARTMENT]));
    $office = inTenant(fn () => Person::query()->create(['name' => 'Office Cleaner', 'employment_status' => 'active']));
    $this->post(p('asset-policies'), [
        'title' => 'Field equipment care', 'topic' => 'equipment_care', 'audience' => 'departments',
        'department_ids' => [FIELD_DEPARTMENT], 'content' => aupText(),
    ])->assertRedirect();
    $policy = inTenant(fn () => AssetPolicy::query()->sole());
    $this->post(p("asset-policies/{$policy->id}/publish"))->assertSessionHasNoErrors();

    // Only the field department is addressed.
    $this->post(p("asset-policies/{$policy->id}/paper"), ['holder_type' => 'person', 'holder_id' => $office->id, 'note' => 'HR file 12'])->assertSessionHasErrors('holder_id');
    $this->post(p("asset-policies/{$policy->id}/paper"), ['holder_type' => 'person', 'holder_id' => $staff->id])->assertSessionHasErrors('note');
    $this->get(p("asset-policies/{$policy->id}"))->assertInertia(fn ($page) => $page->has('status', 1)->where('status.0.acknowledged', false));

    $this->post(p("asset-policies/{$policy->id}/paper"), [
        'holder_type' => 'person', 'holder_id' => $staff->id, 'acknowledged_on' => now()->subDay()->toDateString(), 'note' => 'HR file 12',
    ])->assertSessionHasNoErrors();
    $ack = inTenant(fn () => PolicyAcknowledgement::query()->sole());
    expect($ack->method)->toBe('paper')->and($ack->recorded_by)->toBe($this->team['manager']->id);
    $this->get(p("asset-policies/{$policy->id}"))->assertInertia(fn ($page) => $page->where('status.0.acknowledged', true));

    // A member outside the audience neither sees nor acknowledges it.
    as_($this->team['writer'], 'logbook_contributor');
    $this->get(p("asset-policies/{$policy->id}"))->assertForbidden();
    $this->get(p('asset-policies'))->assertInertia(fn ($page) => $page->has('policies', 0));
});
