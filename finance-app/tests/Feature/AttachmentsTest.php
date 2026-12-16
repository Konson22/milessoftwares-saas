<?php

use App\Models\Account;
use App\Models\Attachment;
use App\Models\AuditEvent;
use App\Models\Bill;
use App\Models\PaymentRequest;
use App\Models\Supplier;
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
