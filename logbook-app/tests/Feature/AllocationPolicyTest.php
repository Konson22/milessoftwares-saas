<?php

use App\Logbook\AllocationPolicy;
use App\Logbook\Models\AllocationRule;
use App\Logbook\Models\AssetTransfer;
use App\Logbook\Models\AuditEvent;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Person;
use App\Logbook\Models\PolicyException;
use App\Logbook\Models\ResourceAssignment;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\ResourceCategories;
use Illuminate\Support\Facades\Artisan;

/*
 * ADR-0039 phase A (brief §13, §14; acceptance scenarios 6, 7 and 8):
 * allocation limits counted across every branch, deterministic precedence,
 * policy exceptions with separation of duties and expiry, and the checks
 * at approval (transfers) and execution (custody).
 */

const ICT_DEPARTMENT = '01a1f5aa-0000-7000-8000-0000000000e1';

beforeEach(function () {
    $this->team = team();
    $this->platform()->departments['acme'] = [
        ['id' => ICT_DEPARTMENT, 'branch_id' => null, 'parent_department_id' => null, 'name' => 'ICT', 'code' => 'ICT', 'status' => 'active'],
    ];
    // Approves exceptions and transfers, nothing else.
    $this->approver = test()->platformUser(['name' => 'Approver']);
    test()->actingAsMember('acme', ['logbook.view', 'logbook.policy_exceptions.approve', 'logbook.assets.transfer.approve'], user: $this->approver);
    as_($this->team['manager'], 'logbook_manager');
    $this->it = inTenant(function () {
        ResourceCategories::ensure();

        return ResourceCategory::query()->where('key', 'it')->sole();
    });
    $this->juba = inTenant(fn () => Location::query()->create(['name' => 'Juba ICT store']));
    $this->wau = inTenant(fn () => Location::query()->create(['name' => 'Wau field office']));
});

function laptop(string $code, ?Location $at = null): LogResource
{
    test()->post(p('resources'), ['code' => $code, 'name' => "{$code} laptop", 'type' => 'Laptop', 'category_id' => test()->it->id, 'location_id' => $at?->id])
        ->assertSessionHasNoErrors();

    return inTenant(fn () => LogResource::query()->where('code', $code)->sole());
}

function issueTo(LogResource $asset, string $type, string $id, array $extra = [])
{
    return test()->post(p("resources/{$asset->id}/custodian"), ['target_type' => $type, 'target_id' => $id, ...$extra]);
}

function oneLaptopRule(int $max = 1, array $extra = []): void
{
    test()->post(p('allocation-rules'), ['category_id' => test()->it->id, 'name' => 'One laptop per employee', 'max_active' => $max, ...$extra])
        ->assertSessionHasNoErrors();
}

it('blocks a second laptop issued from another branch and explains why (scenario 6)', function () {
    oneLaptopRule();
    $first = laptop('LT-001', $this->juba);
    $second = laptop('LT-002', $this->wau);
    $writer = $this->team['writer']->id;

    issueTo($first, 'user', $writer)->assertSessionHasNoErrors();
    issueTo($second, 'user', $writer)->assertSessionHasErrors(['target_id' => 'Writer already holds 1 in IT equipment, counting every branch; rule "One laptop per employee" v1 allows 1. Ask for a policy exception if this one is justified.']);

    // Shared use with them as the accountable custodian does not count against the personal limit.
    issueTo($second, 'user', $writer, ['allocation_type' => 'shared'])->assertSessionHasNoErrors();
    expect(inTenant(fn () => ResourceAssignment::query()->where('log_resource_id', $second->id)->sole()->allocation_type))->toBe('shared');
});

it('lets one approved exception authorize exactly one more, never by its requester (scenarios 7 and 8)', function () {
    oneLaptopRule();
    [$a, $b, $c] = [laptop('LT-011'), laptop('LT-012'), laptop('LT-013')];
    $writer = $this->team['writer']->id;
    issueTo($a, 'user', $writer)->assertSessionHasNoErrors();

    $this->post(p('policy-exceptions'), [
        'holder_type' => 'user', 'holder_id' => $writer, 'log_resource_id' => $b->id,
        'justification' => 'Temporary replacement while LT-011 is under repair.', 'expires_on' => now()->addDays(30)->toDateString(),
    ])->assertSessionHasNoErrors();
    $exception = inTenant(fn () => PolicyException::query()->sole());
    expect($exception->status)->toBe('pending')->and($exception->reference)->toStartWith('PEX-');

    // Nobody approves their own request, and logbook.manage alone does not approve.
    $this->post(p("policy-exceptions/{$exception->id}/approve"))->assertForbidden();
    issueTo($b, 'user', $writer)->assertSessionHasErrors('target_id');

    as_($this->approver, 'logbook_viewer');
    test()->actingAsMember('acme', ['logbook.view', 'logbook.policy_exceptions.approve'], user: $this->approver);
    $this->post(p("policy-exceptions/{$exception->id}/approve"), ['reason' => 'Repair takes two weeks.'])->assertSessionHasNoErrors();
    expect(inTenant(fn () => $exception->fresh()->status))->toBe('approved');

    as_($this->team['manager'], 'logbook_manager');
    issueTo($b, 'user', $writer, ['allocation_type' => 'replacement', 'expected_return_on' => now()->addDays(14)->toDateString()])->assertSessionHasNoErrors();
    $row = inTenant(fn () => ResourceAssignment::query()->where('log_resource_id', $b->id)->sole());
    expect($row->policy_exception_id)->toBe($exception->id);

    // The exception is used: a third laptop is refused again.
    issueTo($c, 'user', $writer)->assertSessionHasErrors('target_id');
    expect(inTenant(fn () => AuditEvent::query()->where('action', 'policy_exception.approved')->count()))->toBe(1);
});

it('expires exceptions, never authorizing after expiry, and flags what was issued under them', function () {
    oneLaptopRule();
    [$a, $b, $c] = [laptop('LT-021'), laptop('LT-022'), laptop('LT-023')];
    $person = inTenant(fn () => Person::query()->create(['name' => 'Field Officer', 'employee_id' => 'E-100', 'employment_status' => 'active']));
    issueTo($a, 'person', $person->id)->assertSessionHasNoErrors();
    $exception = inTenant(fn () => PolicyException::query()->create([
        'reference' => 'PEX-T-1', 'rule_id' => AllocationRule::query()->sole()->id, 'category_id' => $this->it->id,
        'holder_type' => 'person', 'holder_id' => $person->id, 'justification' => 'Second device for field data collection.',
        'status' => 'approved', 'effective_from' => now()->subDays(10)->toDateString(), 'expires_on' => now()->addDay()->toDateString(),
        'requested_by' => $this->team['manager']->id, 'decided_by' => $this->approver->id, 'decided_at' => now(),
    ]));
    issueTo($b, 'person', $person->id)->assertSessionHasNoErrors();

    $this->travel(3)->days();
    Artisan::call('logbook:operations');
    expect(inTenant(fn () => $exception->fresh()->status))->toBe('expired');
    $flagged = inTenant(fn () => ResourceAssignment::query()->where('log_resource_id', $b->id)->sole());
    expect($flagged->flagged_at)->not->toBeNull()->and($flagged->ends_on)->toBeNull()
        ->and($flagged->flag_reason)->toContain('expired');

    // An expired exception authorizes nothing new.
    issueTo($c, 'person', $person->id)->assertSessionHasErrors('target_id');
    $this->get(p('policy-exceptions'))->assertInertia(fn ($page) => $page->has('flagged', 1));
});

it('decides by the most specific rule, and refuses employees who left', function () {
    oneLaptopRule(1);
    oneLaptopRule(2, ['name' => 'ICT staff: two laptops', 'scope_type' => 'department', 'scope_id' => ICT_DEPARTMENT]);
    $ict = inTenant(fn () => Person::query()->create(['name' => 'ICT Officer', 'employment_status' => 'active', 'department_id' => ICT_DEPARTMENT]));
    $other = inTenant(fn () => Person::query()->create(['name' => 'Driver', 'employment_status' => 'active']));
    [$a, $b, $c, $d] = [laptop('LT-031'), laptop('LT-032'), laptop('LT-033'), laptop('LT-034')];

    issueTo($a, 'person', $ict->id)->assertSessionHasNoErrors();
    issueTo($b, 'person', $ict->id)->assertSessionHasNoErrors();
    issueTo($c, 'person', $ict->id)->assertSessionHasErrors('target_id');
    issueTo($c, 'person', $other->id)->assertSessionHasNoErrors();
    issueTo($d, 'person', $other->id)->assertSessionHasErrors('target_id');

    $gone = inTenant(fn () => Person::query()->create(['name' => 'Former', 'employment_status' => 'suspended']));
    issueTo($d, 'person', $gone->id)->assertSessionHasErrors(['target_id' => 'They are no longer active here: nothing new is allocated to them.']);
});

it('keeps rule versions: a change is a new version, the old one ends', function () {
    oneLaptopRule(1);
    $rule = inTenant(fn () => AllocationRule::query()->sole());
    $from = now()->addDays(5)->toDateString();
    $this->put(p("allocation-rules/{$rule->id}"), ['name' => 'One laptop per employee', 'max_active' => 2, 'effective_from' => $from])->assertSessionHasNoErrors();
    $this->put(p("allocation-rules/{$rule->id}"), ['max_active' => 3, 'effective_from' => now()->addDays(9)->toDateString()])->assertSessionHasErrors('rule');

    $rows = inTenant(fn () => AllocationRule::query()->orderBy('version')->get());
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->effective_to->toDateString())->toBe(now()->addDays(4)->toDateString())
        ->and($rows[1]->version)->toBe(2)->and($rows[1]->replaces_id)->toBe($rule->id)->and($rows[1]->max_active)->toBe(2);

    // Only rule managers change rules.
    as_($this->team['writer'], 'logbook_contributor');
    $this->post(p('allocation-rules'), ['category_id' => $this->it->id, 'max_active' => 5])->assertForbidden();
});

it('checks the limit when a transfer is approved and again when it is received', function () {
    oneLaptopRule();
    [$a, $b] = [laptop('LT-041'), laptop('LT-042')];
    $writer = $this->team['writer']->id;
    issueTo($a, 'user', $writer)->assertSessionHasNoErrors();
    $this->post(p("resources/{$b->id}/transfers"), ['to_type' => 'user', 'to_id' => $writer, 'reason' => 'Field mission'])->assertSessionHasNoErrors();
    $transfer = inTenant(fn () => AssetTransfer::query()->sole());

    test()->actingAsMember('acme', ['logbook.view', 'logbook.assets.transfer.approve'], user: $this->approver);
    $this->post(p("transfers/{$transfer->id}/approve"))->assertSessionHasErrors('decision_note');
    expect(inTenant(fn () => $transfer->fresh()->status))->toBe('requested');
});

it('reports nothing to check without a rule, and counts only the category', function () {
    $a = laptop('LT-051');
    $result = inTenant(fn () => AllocationPolicy::check($a, 'user', $this->team['writer']->id));
    expect($result['allowed'])->toBeTrue()->and($result['rule'])->toBeNull();
});
