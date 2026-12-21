<?php

use App\Finance\ExportJobs;
use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\ExportJob;
use Illuminate\Support\Facades\Storage;

/*
| Exports too big for a request (App\Finance\ExportJobs, RFQ 5.12.22, 6.4.06-08): a long PDF report
| is split into parts, the complete export is built in the background, both kept for the requester.
*/

beforeEach(function () {
    Storage::fake('local');
    config(['finance.exports.inline' => true, 'finance.exports.pdf_row_limit' => 4, 'finance.exports.pdf_part_rows' => 3]);
    $this->platform()->organization('acme');
    $this->setUpFinance('acme');
    $this->paymentLimit('acme');
    $this->user = $this->actingAsMember('acme', ['finance.reports.view', 'finance.journals.view', 'finance.journals.post', 'finance.accounts.view', 'finance.data.export']);
});

/** Opens a downloaded zip. */
function exZip($response): ZipArchive
{
    $path = tempnam(sys_get_temp_dir(), 'exz');
    file_put_contents($path, $response->streamedContent());
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();

    return $zip;
}

function exLedgerEntries(int $count): void
{
    foreach (range(1, $count) as $i) {
        test()->post(test()->workspaceUrl('acme', 'journals'), ['entry_date' => '2026-10-05', 'memo' => "Entry {$i}", 'lines' => [
            ['account_id' => test()->asTenant('acme', fn () => Account::query()->where('code', '6000')->sole()->id), 'debit' => '10'],
            ['account_id' => test()->asTenant('acme', fn () => Account::query()->where('code', '1010')->sole()->id), 'credit' => '10'],
        ]])->assertSessionHasNoErrors();
    }
}

it('sends a short PDF report straight back and splits a long one into parts, without dropping rows', function () {
    exLedgerEntries(3);
    $short = $this->get($this->workspaceUrl('acme', 'reports/trial-balance?as_of=2026-10-31&export=accounts&format=pdf'));
    $short->assertOk();
    expect($this->asTenant('acme', fn () => ExportJob::query()->count()))->toBe(0);

    // The general ledger has more lines than the limit of 4 here.
    $this->get($this->workspaceUrl('acme', 'reports/general-ledger?from=2026-10-01&to=2026-10-31&export=lines&format=pdf'))->assertRedirect();
    $job = $this->asTenant('acme', fn () => ExportJob::query()->sole());
    expect($job->status)->toBe(ExportJob::READY)
        ->and($job->rows_total)->toBeGreaterThan(4)
        ->and($job->sha256)->not->toBeNull();

    $download = $this->get($this->workspaceUrl('acme', "exports/{$job->id}/download"))->assertOk();
    $zip = exZip($download);
    expect($zip->numFiles)->toBe((int) ceil($job->rows_total / 3))
        ->and(str_starts_with($zip->getFromIndex(0), '%PDF'))->toBeTrue();
    // The rows set aside are removed once built.
    expect(Storage::disk('local')->allFiles('exports/'.$job->organization_id))->toHaveCount(1);
    $this->asTenant('acme', fn () => expect(AuditEvent::query()->whereIn('action', ['export.requested', 'export.ready', 'export.downloaded'])->count())->toBe(3));
});

it('lets only the person who asked download an export', function () {
    exLedgerEntries(3);
    $this->get($this->workspaceUrl('acme', 'reports/general-ledger?from=2026-10-01&to=2026-10-31&export=lines&format=pdf'));
    $job = $this->asTenant('acme', fn () => ExportJob::query()->sole());

    $this->actingAsMember('acme', ['finance.reports.view', 'finance.data.export'], user: $this->platformUser(['name' => 'Someone else']));
    $this->get($this->workspaceUrl('acme', "exports/{$job->id}/download"))->assertForbidden();
    $this->get($this->workspaceUrl('acme', 'exports'))->assertInertia(fn ($page) => $page->component('exports/index')->has('exports', 0));

    $this->actingAsMember('acme', ['finance.journals.view'], user: $this->platformUser(['name' => 'No reports']));
    $this->get($this->workspaceUrl('acme', 'exports'))->assertForbidden();
});

it('builds the complete export in the background, for those allowed, and removes it after a week', function () {
    $this->post($this->workspaceUrl('acme', 'exports/full'))->assertRedirect();
    $job = $this->asTenant('acme', fn () => ExportJob::query()->sole());
    expect($job->kind)->toBe('full')->and($job->status)->toBe(ExportJob::READY);

    $download = $this->get($this->workspaceUrl('acme', "exports/{$job->id}/download"))->assertOk();
    $zip = exZip($download);
    expect($zip->getFromName('manifest.json'))->toContain('tables');

    $this->travel(8)->days();
    $this->asTenant('acme', fn () => app(ExportJobs::class)->purgeExpired());
    expect($this->asTenant('acme', fn () => $job->refresh()->status))->toBe(ExportJob::EXPIRED)
        ->and(Storage::disk('local')->exists($job->result_path ?? 'none'))->toBeFalse();
    $this->get($this->workspaceUrl('acme', "exports/{$job->id}/download"))->assertNotFound();

    $this->actingAsMember('acme', ['finance.reports.view'], user: $this->platformUser(['name' => 'Reader']));
    $this->post($this->workspaceUrl('acme', 'exports/full'))->assertForbidden();
});
