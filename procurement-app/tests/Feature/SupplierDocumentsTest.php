<?php

use App\Procurement\Models\ProcurementCategory;
use App\Procurement\Models\SupplierDocument;
use App\Procurement\Models\SupplierDocumentType;
use App\Procurement\SupplierDocuments;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * ADR-0041 D8: supplier compliance documents. The organization chooses what
 * it asks for; an expiring kind needs its expiry date; a new upload
 * supersedes the old version (kept); someone other than the uploader
 * verifies; the supplier page says what is missing, pending, rejected,
 * expiring or expired; a kind tied to a category is asked only of its
 * suppliers.
 */

beforeEach(function () {
    Storage::fake('local');
    $this->team = team();
    as_($this->team['officer'], 'procurement_officer');
    $this->post(p('supplier-documents/standard'))->assertSessionHasNoErrors();
    $this->supplier = supplier('Nile Solar Ltd');
    $this->tax = inTenant(fn () => SupplierDocumentType::query()->where('name', 'Tax clearance certificate')->sole());
    $this->registration = inTenant(fn () => SupplierDocumentType::query()->where('name', 'Business registration certificate')->sole());
});

function upload($supplier, $type, array $extra = [])
{
    return test()->post(p("suppliers/{$supplier->id}/compliance"), [
        'type_id' => $type->id, 'file' => UploadedFile::fake()->create('certificate.pdf', 50, 'application/pdf'), ...$extra,
    ]);
}

function compliance($supplier): array
{
    return collect(test()->get(p("suppliers/{$supplier->id}"))->viewData('page')['props']['compliance'])->keyBy('type')->all();
}

it('adopts the standard set once and keeps names unique; only supplier managers change it', function () {
    expect(inTenant(fn () => SupplierDocumentType::query()->count()))->toBe(count(SupplierDocuments::STANDARD));
    $this->post(p('supplier-documents/standard'))->assertSessionHasNoErrors();
    expect(inTenant(fn () => SupplierDocumentType::query()->count()))->toBe(count(SupplierDocuments::STANDARD));
    $this->post(p('supplier-documents/types'), ['name' => 'tax  clearance CERTIFICATE'])->assertSessionHasErrors('name');

    as_($this->team['requester'], 'procurement_requester');
    $this->post(p('supplier-documents/types'), ['name' => 'Fuel permit'])->assertForbidden();
});

it('needs the expiry date of an expiring document, versions uploads and verifies by someone else', function () {
    upload($this->supplier, $this->tax)->assertSessionHasErrors('expires_on');
    upload($this->supplier, $this->tax, ['reference' => 'TC-2026-114', 'issued_on' => '2026-01-10', 'expires_on' => now()->addYear()->toDateString()])->assertSessionHasNoErrors();
    expect(compliance($this->supplier)['Tax clearance certificate']['state'])->toBe('pending')
        ->and(compliance($this->supplier)['Business registration certificate']['state'])->toBe('missing');

    $first = inTenant(fn () => SupplierDocument::query()->sole());
    $this->post(p("supplier-documents/{$first->id}/verify"), ['decision' => 'verified'])
        ->assertSessionHasErrors(['decision' => 'Someone other than whoever uploaded it verifies the document.']);
    as_($this->team['manager'], 'procurement_manager');
    $this->post(p("supplier-documents/{$first->id}/verify"), ['decision' => 'rejected'])->assertSessionHasErrors('note');
    $this->post(p("supplier-documents/{$first->id}/verify"), ['decision' => 'rejected', 'note' => 'Stamp illegible.'])->assertSessionHasNoErrors();
    expect(compliance($this->supplier)['Tax clearance certificate']['state'])->toBe('rejected');

    // A new version supersedes the rejected one, which is kept.
    as_($this->team['officer'], 'procurement_officer');
    upload($this->supplier, $this->tax, ['reference' => 'TC-2026-114', 'expires_on' => now()->addYear()->toDateString()])->assertSessionHasNoErrors();
    $versions = inTenant(fn () => SupplierDocument::query()->orderBy('version')->get());
    expect($versions->pluck('status')->all())->toBe(['superseded', 'pending'])->and($versions[1]->version)->toBe(2);
    as_($this->team['manager'], 'procurement_manager');
    $this->post(p("supplier-documents/{$versions[1]->id}/verify"), ['decision' => 'verified'])->assertSessionHasNoErrors();
    $row = compliance($this->supplier)['Tax clearance certificate'];
    expect($row['state'])->toBe('verified')->and($row['document']['verifiedBy'])->toBe($this->team['manager']->name);
    $this->get(p("documents/{$row['document']['fileId']}"))->assertOk();

    // Required documents: registration still missing.
    expect(inTenant(fn () => SupplierDocuments::complete($this->supplier->fresh())))->toBeFalse();
});

it('shows documents as expiring, then expired, in the supplier page and the expiry list', function () {
    upload($this->supplier, $this->tax, ['expires_on' => now()->addDays(20)->toDateString()])->assertSessionHasNoErrors();
    as_($this->team['manager'], 'procurement_manager');
    $doc = inTenant(fn () => SupplierDocument::query()->sole());
    $this->post(p("supplier-documents/{$doc->id}/verify"), ['decision' => 'verified'])->assertSessionHasNoErrors();
    expect(compliance($this->supplier)['Tax clearance certificate']['state'])->toBe('expiring');
    $this->get(p('supplier-documents'))->assertInertia(fn (Assert $page) => $page->has('expiring', 1)->where('expiring.0.state', 'expiring'));

    $this->travel(21)->days();
    expect(compliance($this->supplier)['Tax clearance certificate']['state'])->toBe('expired');
});

it('asks for a category\'s document only of suppliers serving that category', function () {
    $this->post(p('categories'), ['name' => 'Medical equipment'])->assertSessionHasNoErrors();
    $medical = inTenant(fn () => ProcurementCategory::query()->sole());
    $this->post(p('supplier-documents/types'), ['name' => 'Drug and Food Control Authority licence', 'required' => true, 'expires' => true, 'category_id' => $medical->id])
        ->assertSessionHasNoErrors();
    $clinicSupplier = supplier('Juba Medical Supplies', extra: ['categories' => [$medical->id]]);

    expect(compliance($clinicSupplier))->toHaveKey('Drug and Food Control Authority licence')
        ->and(compliance($this->supplier))->not->toHaveKey('Drug and Food Control Authority licence');
});

it('keeps supplier documents inside the organization', function () {
    upload($this->supplier, $this->tax, ['expires_on' => now()->addYear()->toDateString()])->assertSessionHasNoErrors();
    $doc = inTenant(fn () => SupplierDocument::query()->sole());

    $globex = team('globex');
    as_($globex['manager'], 'procurement_manager', 'globex');
    $this->post(p("supplier-documents/{$doc->id}/verify", 'globex'), ['decision' => 'verified'])->assertNotFound();
    $this->post(p("suppliers/{$this->supplier->id}/compliance", 'globex'), ['type_id' => $this->tax->id, 'file' => UploadedFile::fake()->create('x.pdf', 5, 'application/pdf')])->assertNotFound();
    expect(inTenant(fn () => $doc->fresh()->status))->toBe('pending');
});
