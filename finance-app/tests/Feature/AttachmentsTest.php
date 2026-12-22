<?php

use App\Finance\Attachments;
use App\Models\Account;
use App\Models\Attachment;
use App\Models\AuditEvent;
use App\Models\Bill;
use App\Models\CustomerPayment;
use App\Models\DimensionValue;
use App\Models\Donor;
use App\Models\Grant;
use App\Models\Invoice;
use App\Models\PaymentRequest;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Supporting documents on journals, bills, invoices and payment requests
| (App\Finance\Attachments): added by those who prepare the record, seen by
| those who see it, audited, and never removed.
*/

beforeEach(function () {
    Storage::fake('local');
    $this->platform()->organization('acme');
    $this->setUpFinance('acme');
    $this->paymentLimit('acme');
});

function attBill(): Bill
{
    test()->actingAsMember('acme', ['finance.payables.view', 'finance.bills.manage']);
    [$supplier, $account] = test()->asTenant('acme', fn () => [
        Supplier::query()->create(['name' => 'Office supplies']),
        Account::query()->where('code', '6900')->sole(),
    ]);
    test()->post(test()->workspaceUrl('acme', 'bills'), [
        'supplier_id' => $supplier->id, 'bill_date' => '2026-10-01',
        'lines' => [['account_id' => $account->id, 'description' => 'Paper', 'amount' => '40']],
    ])->assertSessionHasNoErrors();

    return test()->asTenant('acme', fn () => Bill::query()->sole());
}

it('attaches a document to a bill, shows it on the bill, and records it in the audit trail', function () {
    $bill = attBill();

    $this->post($this->workspaceUrl('acme', "bills/{$bill->id}/attachments"), [
        'file' => UploadedFile::fake()->create('invoice-881.pdf', 120, 'application/pdf'),
    ])->assertSessionHasNoErrors();

    $attachment = $this->asTenant('acme', fn () => Attachment::query()->sole());
    expect($attachment->subject_type)->toBe('bill')
        ->and($attachment->subject_id)->toBe($bill->id)
        ->and($attachment->name)->toBe('invoice-881.pdf');
    Storage::disk('local')->assertExists($attachment->path);

    $this->get($this->workspaceUrl('acme', "bills/{$bill->id}"))->assertInertia(fn (Assert $page) => $page
        ->where('canAttach', true)
        ->where('attachments.0.name', 'invoice-881.pdf'));
    $this->get($this->workspaceUrl('acme', "attachments/{$attachment->id}"))->assertOk()->assertDownload('invoice-881.pdf');

    expect($this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'attachment.added')->sole()->subject_id))->toBe($bill->id);
});

it('lets readers download but not attach, and keeps others out', function () {
    $bill = attBill();
    $this->post($this->workspaceUrl('acme', "bills/{$bill->id}/attachments"), [
        'file' => UploadedFile::fake()->image('receipt.jpg'),
    ])->assertSessionHasNoErrors();
    $attachment = $this->asTenant('acme', fn () => Attachment::query()->sole());

    // An auditor-style reader: sees bills, prepares nothing.
    $this->actingAsMember('acme', ['finance.payables.view'], user: $this->platformUser(['email' => 'reader@acme.test']));
    $this->get($this->workspaceUrl('acme', "attachments/{$attachment->id}"))->assertOk();
    $this->get($this->workspaceUrl('acme', "bills/{$bill->id}"))->assertInertia(fn (Assert $page) => $page->where('canAttach', false));
    $this->post($this->workspaceUrl('acme', "bills/{$bill->id}/attachments"), [
        'file' => UploadedFile::fake()->image('more.jpg'),
    ])->assertForbidden();

    // Someone who does not see bills cannot fetch a bill's document.
    $this->actingAsMember('acme', ['finance.receivables.view'], user: $this->platformUser(['email' => 'sales@acme.test']));
    $this->get($this->workspaceUrl('acme', "attachments/{$attachment->id}"))->assertForbidden();

    // Another organization finds neither the bill nor the document.
    $this->platform()->organization('other');
    $this->setUpFinance('other');
    $this->actingAsMember('other', ['finance.payables.view', 'finance.bills.manage']);
    $this->get($this->workspaceUrl('other', "attachments/{$attachment->id}"))->assertNotFound();
    $this->post($this->workspaceUrl('other', "bills/{$bill->id}/attachments"), [
        'file' => UploadedFile::fake()->image('x.jpg'),
    ])->assertNotFound();

    expect($this->asTenant('acme', fn () => Attachment::query()->count()))->toBe(1);
});

it('refuses files that are not documents or are too large', function () {
    $bill = attBill();
    $url = $this->workspaceUrl('acme', "bills/{$bill->id}/attachments");

    $this->post($url, ['file' => UploadedFile::fake()->create('run.exe', 10, 'application/x-msdownload')])->assertSessionHasErrors('file');
    $this->post($url, ['file' => UploadedFile::fake()->create('huge.pdf', 11 * 1024, 'application/pdf')])->assertSessionHasErrors('file');
    $this->post($url, [])->assertSessionHasErrors('file');

    expect($this->asTenant('acme', fn () => Attachment::query()->count()))->toBe(0);
});

it('attaches the evidence to a payment request for its preparer only, and shows it to approvers', function () {
    $this->actingAsMember('acme', ['finance.payments.prepare'], user: $this->platformUser(['email' => 'officer@acme.test']));
    $this->post($this->workspaceUrl('acme', 'payment-requests'), [
        'kind' => 'expense', 'account_id' => $this->asTenant('acme', fn () => Account::system(Account::BANK)->id),
        'other_account_id' => $this->asTenant('acme', fn () => Account::query()->where('code', '6900')->sole()->id),
        'amount' => '5000', 'pay_on' => '2026-10-15', 'description' => 'Workshop venue', 'payee' => 'Hotel',
    ])->assertSessionHasNoErrors();
    $request = $this->asTenant('acme', fn () => PaymentRequest::query()->sole());

    $this->post($this->workspaceUrl('acme', "payment-requests/{$request->id}/attachments"), [
        'file' => UploadedFile::fake()->create('quotation.pdf', 50, 'application/pdf'),
    ])->assertSessionHasNoErrors();
    $this->get($this->workspaceUrl('acme', 'payment-requests'))->assertInertia(fn (Assert $page) => $page
        ->where('open.0.canAttach', true)
        ->where('open.0.attachments.0.name', 'quotation.pdf'));

    $this->actingAsMember('acme', ['finance.payments.view', 'finance.payments.approve'], user: $this->platformUser(['email' => 'manager@acme.test']));
    $this->get($this->workspaceUrl('acme', 'payment-requests'))->assertInertia(fn (Assert $page) => $page
        ->where('open.0.canAttach', false)
        ->where('open.0.attachments.0.name', 'quotation.pdf'));
});

it('keeps the checksum of a document and refuses to serve it once the stored file changed', function () {
    $bill = attBill();
    $file = UploadedFile::fake()->createWithContent('invoice.pdf', '%PDF-1.4 original');
    $this->post($this->workspaceUrl('acme', "bills/{$bill->id}/attachments"), ['file' => $file])->assertSessionHasNoErrors();
    $attachment = $this->asTenant('acme', fn () => Attachment::query()->sole());

    expect($attachment->sha256)->toBe(hash('sha256', '%PDF-1.4 original'));
    $this->get($this->workspaceUrl('acme', "attachments/{$attachment->id}"))->assertOk();

    Storage::disk('local')->put($attachment->path, '%PDF-1.4 altered');
    $this->get($this->workspaceUrl('acme', "attachments/{$attachment->id}"))->assertStatus(409);
});

it('attaches documents to supplier payments and grants, by those who may, and audits it', function () {
    $this->travelTo('2026-10-25 09:00');
    $chief = collect(json_decode((string) file_get_contents(base_path('platform/catalog.json')), true)['roles'])->firstWhere('key', 'chief_accountant')['permissions'];
    $this->actingAsMember('acme', [...$chief, 'finance.payments.prepare', 'finance.payments.disburse', 'finance.payments.view'], user: $this->platformUser(['name' => 'Chief']));
    $supplier = $this->asTenant('acme', fn () => Supplier::query()->create(['name' => 'Fuel depot']));
    $this->payThroughRequest([
        'kind' => 'supplier', 'supplier_id' => $supplier->id, 'account_id' => $this->asTenant('acme', fn () => Account::system(Account::BANK)->id),
        'amount' => '50', 'pay_on' => '2026-10-15', 'reference' => 'TRF-1',
    ])->assertSessionHasNoErrors();
    $payment = $this->asTenant('acme', fn () => SupplierPayment::query()->sole());
    $this->put($this->workspaceUrl('acme', 'dimensions-settings'), ['dimensions' => [DimensionValue::GRANT]])->assertSessionHasNoErrors();
    $this->post($this->workspaceUrl('acme', 'donors'), ['name' => 'Health Fund'])->assertSessionHasNoErrors();
    $donor = $this->asTenant('acme', fn () => Donor::query()->sole());
    $this->post($this->workspaceUrl('acme', 'grants'), ['donor_id' => $donor->id, 'code' => 'HF-1', 'title' => 'Health', 'agreement' => '1000', 'recognition' => 'on_spending'])->assertSessionHasNoErrors();
    $grant = $this->asTenant('acme', fn () => Grant::query()->sole());

    foreach ([['supplier-payments', $payment->id, 'payment-instruction.pdf'], ['grants', $grant->id, 'grant-agreement.pdf']] as [$subjects, $id, $name]) {
        $this->post($this->workspaceUrl('acme', "{$subjects}/{$id}/attachments"), ['file' => UploadedFile::fake()->create($name, 50, 'application/pdf')])->assertSessionHasNoErrors();
    }
    $this->get($this->workspaceUrl('acme', "grants/{$grant->id}"))->assertInertia(fn (Assert $page) => $page->where('attachments.0.name', 'grant-agreement.pdf')->where('canAttach', true));
    expect(AuditEvent::query()->where('action', 'attachment.added')->count())->toBe(2);

    // Without the right to manage grants: refused.
    $this->actingAsMember('acme', ['finance.payments.view', 'finance.reports.view'], user: $this->platformUser(['name' => 'Reader']));
    $this->post($this->workspaceUrl('acme', "grants/{$grant->id}/attachments"), ['file' => UploadedFile::fake()->create('x.pdf', 5, 'application/pdf')])->assertForbidden();
    $this->post($this->workspaceUrl('acme', "supplier-payments/{$payment->id}/attachments"), ['file' => UploadedFile::fake()->create('x.pdf', 5, 'application/pdf')])->assertForbidden();
});

it('records what kind of document it is, and lists contracts across records the member may see', function () {
    Storage::fake(Attachments::DISK);
    $bill = attBill();
    $this->actingAsMember('acme', ['finance.payables.view', 'finance.bills.manage', 'finance.reports.view']);
    $url = fn (string $path) => $this->workspaceUrl('acme', $path);
    $this->post($url("bills/{$bill->id}/attachments"), ['file' => UploadedFile::fake()->create('supply.pdf', 20, 'application/pdf'), 'document_type' => 'contract'])->assertSessionHasNoErrors();
    $this->post($url("bills/{$bill->id}/attachments"), ['file' => UploadedFile::fake()->create('note.pdf', 20, 'application/pdf'), 'document_type' => 'delivery_note'])->assertSessionHasNoErrors();
    $this->post($url("bills/{$bill->id}/attachments"), ['file' => UploadedFile::fake()->create('x.pdf', 20, 'application/pdf'), 'document_type' => 'bogus'])->assertSessionHasErrors('document_type');

    $this->get($url('documents'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('documents/index')->where('type', 'contract')->has('documents', 1)->where('documents.0.name', 'supply.pdf'));
    $this->get($url('documents?type=delivery_note'))->assertInertia(fn (Assert $page) => $page->has('documents', 1)->where('documents.0.name', 'note.pdf'));
});

it('carries documents on a customer receipt, for those who record receipts', function () {
    $this->publishEventKeys();
    $this->actingAsMember('acme', ['finance.receivables.view', 'finance.receivables.manage', 'finance.receipts.record']);
    $this->sendEvent('finance.invoice.issued', 'sale:INV-9:invoice', [
        'invoice_number' => 'INV-9', 'branch_id' => null, 'customer_reference' => 'Akol Stores', 'currency' => 'SSP',
        'total_minor' => 50000, 'tax_minor' => 0, 'due_on' => null,
        'lines' => [['description' => 'Goods', 'quantity' => 1, 'amount_minor' => 50000, 'revenue_account' => null]],
    ], occurredAt: '2026-10-01T09:00:00+00:00')->assertCreated();
    $invoice = $this->asTenant('acme', fn () => Invoice::query()->sole());
    $this->post($this->workspaceUrl('acme', "invoices/{$invoice->id}/payments"), ['account_id' => $this->asTenant('acme', fn () => Account::query()->where('code', '1010')->sole()->id), 'method' => 'bank_transfer', 'amount' => '100', 'received_on' => '2026-10-02'])->assertSessionHasNoErrors();
    $payment = $this->asTenant('acme', fn () => CustomerPayment::query()->sole());

    $this->post($this->workspaceUrl('acme', "customer-payments/{$payment->id}/attachments"), ['file' => UploadedFile::fake()->create('deposit-slip.pdf', 20, 'application/pdf'), 'document_type' => 'receipt'])->assertSessionHasNoErrors();
    $this->get($this->workspaceUrl('acme', "invoices/{$invoice->id}"))->assertInertia(fn (Assert $page) => $page
        ->where('canAttachReceipt', true)->where('payments.0.attachments.0.name', 'deposit-slip.pdf'));

    $this->actingAsMember('acme', ['finance.receivables.view'], user: $this->platformUser(['name' => 'Viewer']));
    $this->post($this->workspaceUrl('acme', "customer-payments/{$payment->id}/attachments"), ['file' => UploadedFile::fake()->create('y.pdf', 20, 'application/pdf')])->assertForbidden();
});
