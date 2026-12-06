<?php

use App\Procurement\Models\AuditEvent;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
 * ADR-0041 Phase 2: the procurement file of a sourcing event. A ZIP with a
 * printable summary and every attached file, for sourcing managers and
 * auditors only; sealed prices stay out until the bids are opened; each
 * download is recorded.
 */

beforeEach(function () {
    Storage::fake('local');
    $this->team = team();
    $this->auditor = actingAsRole('procurement_auditor', name: 'Auditor');
    ['requester' => $requester, 'approver' => $approver, 'officer' => $officer] = $this->team;
    as_($requester, 'procurement_requester');
    $this->requisition = requisition();
    as_($approver, 'procurement_department_approver');
    decide("requisitions/{$this->requisition->id}/decide");
    as_($officer, 'procurement_officer');
    $this->alpha = supplier('Alpha Traders');
    $this->event = issuedRfq($this->requisition, [$this->alpha], 'rfp');
    $this->quotation = quote($this->event, $this->alpha, [1 => '900', 2 => '300']); // 3,900; the requisition estimated 4,400
    $this->post(p("documents/quotation/{$this->quotation->id}"), ['file' => UploadedFile::fake()->create('Alpha offer.pdf', 30, 'application/pdf')])->assertSessionHasNoErrors();
    $this->post(p("documents/sourcing/{$this->event->id}"), ['file' => UploadedFile::fake()->create('Terms of reference.docx', 10)])->assertSessionHasNoErrors();
    $this->post(p("sourcing/{$this->event->id}/close"))->assertSessionHasNoErrors();
});

/** @return array{summary: string, files: list<string>} */
function package($event): array
{
    $response = test()->get(p("sourcing/{$event->id}/package"))->assertOk()->assertDownload("{$event->number}-procurement-file.zip");
    $zip = new ZipArchive;
    $zip->open($response->baseResponse->getFile()->getPathname());
    $files = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $files[] = (string) $zip->getNameIndex($i);
    }
    $summary = (string) $zip->getFromName('summary.html');
    $zip->close();
    sort($files);

    return ['summary' => $summary, 'files' => $files];
}

it('packs the summary and every attached file, leaving sealed prices out until the bids are opened', function () {
    $event = inTenant(fn () => $this->event->fresh());
    $sealed = package($event);
    expect($sealed['files'])->toBe(['attachments/quotation/alpha-offer.pdf', 'attachments/sourcing/terms-of-reference.docx', 'summary.html'])
        ->and($sealed['summary'])->toContain($this->requisition->number)->toContain('Alpha Traders')->toContain('prices are left out')
        ->not->toContain('3,900.00');

    as_($this->team['manager'], 'procurement_manager');
    $this->post(p("sourcing/{$event->id}/open-bids"))->assertSessionHasNoErrors();
    $open = package($event);
    expect($open['summary'])->toContain('3,900.00')->toContain('Manager')->not->toContain('prices are left out');

    $downloads = inTenant(fn () => AuditEvent::query()->where('action', 'sourcing.package_downloaded')->orderBy('created_at')->get());
    expect($downloads)->toHaveCount(2)->and($downloads[0]->details)->toBe(['files' => 2, 'prices' => false])
        ->and($downloads[1]->user_name)->toBe('Manager');
});

it('gives the procurement file to sourcing managers and auditors only', function () {
    as_($this->auditor, 'procurement_auditor');
    $this->get(p("sourcing/{$this->event->id}/package"))->assertOk();

    as_($this->team['evaluator'], 'procurement_evaluator');
    $this->get(p("sourcing/{$this->event->id}/package"))->assertForbidden();

    $globex = team('globex');
    as_($globex['manager'], 'procurement_manager', 'globex');
    $this->get(p("sourcing/{$this->event->id}/package", 'globex'))->assertNotFound();
});
