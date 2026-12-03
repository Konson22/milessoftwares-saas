<?php

use App\Logbook\AssetStatus;
use App\Logbook\Models\AssetDisposal;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\ResourceAssignment;
use App\Logbook\ResourceCategories;

/*
 * ADR-0039 C4 (brief §22): a storage-bearing asset is disposed of only
 * with evidence that its data was removed; a person's custody ends by a
 * received return, not by disposal; disposed assets stay in the register
 * and never come back through ordinary editing.
 */

beforeEach(function () {
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
    inTenant(fn () => ResourceCategories::ensure());
    $this->post(p('resources'), ['code' => 'DSP-L1', 'name' => 'Old laptop', 'type' => 'Laptop'])->assertSessionHasNoErrors();
    $this->post(p('resources'), ['code' => 'DSP-G1', 'name' => 'Old generator', 'type' => 'Diesel generator'])->assertSessionHasNoErrors();
    $this->laptop = inTenant(fn () => LogResource::query()->where('code', 'DSP-L1')->sole());
    $this->generator = inTenant(fn () => LogResource::query()->where('code', 'DSP-G1')->sole());
    $this->approver = test()->platformUser(['name' => 'Approver']);
});

function approveDisposal(LogResource $asset, string $method = 'scrapped'): AssetDisposal
{
    test()->post(p("resources/{$asset->id}/disposals"), ['method' => $method, 'reason' => 'End of life'])->assertSessionHasNoErrors();
    $disposal = inTenant(fn () => AssetDisposal::query()->where('resource_id', $asset->id)->sole());
    test()->actingAsMember('acme', rolePermissions('logbook_approver'), user: test()->approver);
    test()->post(p("disposals/{$disposal->id}/approve"), ['reason' => 'Agreed'])->assertSessionHasNoErrors();

    return $disposal;
}

it('requires sanitization evidence for IT equipment and keeps it with the disposal', function () {
    $disposal = approveDisposal($this->laptop);
    expect($disposal->fresh()->stores_data)->toBeTrue();
    $url = p("disposals/{$disposal->id}/complete");

    $this->post($url)->assertSessionHasErrors('sanitization_method');
    $this->post($url, ['sanitization_method' => 'wiped'])->assertSessionHasErrors(['sanitization_reference', 'sanitized_by', 'sanitized_on']);
    $this->post($url, ['sanitization_method' => 'not_possible'])->assertSessionHasErrors('sanitization_method');
    $this->post($url, [
        'sanitization_method' => 'wiped', 'sanitization_reference' => 'NIST-800-88 cert 0042', 'sanitized_by' => 'ICT unit (J. Deng)',
        'sanitized_on' => now()->subDay()->toDateString(),
    ])->assertSessionHasNoErrors();

    $done = inTenant(fn () => $disposal->fresh());
    expect([$done->status, $done->sanitization_method, $done->sanitization_reference])->toBe(['completed', 'wiped', 'NIST-800-88 cert 0042'])
        ->and(inTenant(fn () => AssetStatus::of($this->laptop->fresh())))->toBe('disposed');

    // Disposed stays in the register and its history, and never returns through ordinary editing.
    $this->get(p('resources'))->assertInertia(fn ($page) => $page->where('resources', fn ($rows) => collect($rows)->contains('code', 'DSP-L1')));
    $this->put(p("resources/{$this->laptop->id}"), ['code' => 'DSP-L1', 'name' => 'Old laptop', 'type' => 'Laptop', 'status' => 'active']);
    expect(inTenant(fn () => $this->laptop->fresh()->lifecycle_stage))->toBe('disposed');
});

it('needs no sanitization for equipment without data, and refuses while a person holds the asset', function () {
    as_($this->team['manager'], 'logbook_manager');
    $this->post(p("resources/{$this->generator->id}/custodian"), ['target_type' => 'user', 'target_id' => $this->team['writer']->id])->assertSessionHasNoErrors();
    $disposal = approveDisposal($this->generator);
    expect($disposal->fresh()->stores_data)->toBeFalse();

    $this->post(p("disposals/{$disposal->id}/complete"))->assertSessionHasErrors(['disposal' => 'Writer still holds it: record its return first.']);
    expect(inTenant(fn () => ResourceAssignment::query()->where('log_resource_id', $this->generator->id)->sole()->ended_at))->toBeNull();
});
