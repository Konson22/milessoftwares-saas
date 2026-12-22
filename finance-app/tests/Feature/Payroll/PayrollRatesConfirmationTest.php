<?php

use App\Models\PayrollAuditEvent;
use App\Models\StatutoryRule;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Confirming the payroll tax and social security rates against the law
| (RFQ 5.5.11, 5.9.06, 5.9.07): who, when and against what, audited, and shown on every run.
*/

beforeEach(function () {
    $this->actingAsMember('acme', PAYROLL_ALL, features: ['finance.payroll']);
    payrollSetUpRules();
});

it('starts unconfirmed, is confirmed with a source by someone with settings access, and is audited', function () {
    $rule = $this->asTenant('acme', fn () => StatutoryRule::query()->firstOrFail());
    expect($rule->confirmed())->toBeFalse();
    $this->get($this->workspaceUrl('acme', 'payroll/settings'))->assertInertia(fn (Assert $page) => $page->where('rules.0.confirmedOn', null));

    $url = $this->workspaceUrl('acme', "payroll/settings/rules/{$rule->id}/confirm");
    $this->post($url, [])->assertSessionHasErrors('source_note');
    $this->post($url, ['source_note' => 'Financial Act 2025/26, Schedule 2'])->assertSessionHasNoErrors();

    $rule = $this->asTenant('acme', fn () => $rule->fresh());
    expect($rule->confirmed())->toBeTrue()->and($rule->source_note)->toBe('Financial Act 2025/26, Schedule 2');
    $this->asTenant('acme', fn () => expect(PayrollAuditEvent::query()->where('action', 'settings.rule_confirmed')->count())->toBe(1));
    $this->get($this->workspaceUrl('acme', 'payroll/settings'))->assertInertia(fn (Assert $page) => $page->where('rules.0.source', 'Financial Act 2025/26, Schedule 2')->whereNot('rules.0.confirmedOn', null));
});

it('refuses members without payroll settings access', function () {
    $rule = $this->asTenant('acme', fn () => StatutoryRule::query()->firstOrFail());
    $this->actingAsMember('acme', ['finance.payroll.employees.view'], features: ['finance.payroll'], user: $this->platformUser(['name' => 'Viewer']));
    $this->post($this->workspaceUrl('acme', "payroll/settings/rules/{$rule->id}/confirm"), ['source_note' => 'x'])->assertForbidden();
});
