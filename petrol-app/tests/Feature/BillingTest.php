<?php

use App\Models\BillingDocument;
use App\Models\BillingItem;
use App\Models\CreditEntry;
use App\Models\Customer;
use App\Models\FuelSale;
use App\Models\Workspace;
use App\Petrol\Credit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Quotations, invoices and receipts. A quotation touches no balance; an
| issued invoice is on the customer's account; each payment is a receipt.
*/

beforeEach(fn () => petrolWorkspace());

function billingCustomer(string $name = 'Nile Transport'): string
{
    test()->post(at('customers'), ['name' => $name, 'kind' => 'corporate', 'phone' => '+211 920 000 111', 'credit_limit' => '100.00'])->assertSessionHasNoErrors();

    return test()->asTenant('acme', fn () => Customer::query()->where('name', $name)->sole()->id);
}

/**
 * @return array<string, mixed>
 */
function documentInput(string $customerId, array $overrides = []): array
{
    return $overrides + [
        'customer_id' => $customerId,
        'currency' => 'SSP',
        'issue_date' => '2026-11-08',
        'tax_percent' => '10',
        'reference' => 'LPO 4471',
        'notes' => 'Delivered to the Gudele yard.',
        'lines' => [
            ['description' => 'Petrol (PMS)', 'unit' => 'L', 'quantity' => '1000', 'unit_price' => '10.00'],
            ['description' => 'Delivery', 'unit' => 'trip', 'quantity' => '1', 'unit_price' => '250.50'],
            ['description' => '', 'unit' => '', 'quantity' => '', 'unit_price' => ''],
        ],
    ];
}

function documentNamed(string $number): BillingDocument
{
    return test()->asTenant('acme', fn () => BillingDocument::query()->where('number', $number)->sole());
}

function owes(string $customerId): int
{
    return test()->asTenant('acme', fn () => app(Credit::class)->balance($customerId));
}

it('prices a quotation, turns it into an invoice and puts the invoice on the account only when issued', function () {
    $yard = forecourt();
    $customer = billingCustomer();

    $this->post(at('quotations'), documentInput($customer, ['valid_until' => '2026-11-22']))->assertSessionHasNoErrors();
    $quotation = documentNamed('QT-00001');
    // 1000 L x 10.00 + 1 x 250.50 = 10,250.50; tax 10% = 1,025.05.
    expect($quotation->status)->toBe('draft')
        ->and($quotation->subtotal_minor)->toBe(1025050)
        ->and($quotation->tax_minor)->toBe(102505)
        ->and($quotation->total_minor)->toBe(1127555)
        ->and($quotation->lines()->count())->toBe(2);
    expect(owes($customer))->toBe(0);

    $this->post(at("documents/{$quotation->id}/send"))->assertSessionHasNoErrors();
    $this->post(at("documents/{$quotation->id}/convert"))->assertRedirect();
    expect(documentNamed('QT-00001')->status)->toBe('accepted');

    $invoice = documentNamed('INV-00001');
    expect($invoice->status)->toBe('draft')
        ->and($invoice->quotation_id)->toBe($quotation->id)
        ->and($invoice->total_minor)->toBe(1127555);
    expect(owes($customer))->toBe(0);

    $this->post(at("documents/{$invoice->id}/issue"))->assertSessionHasNoErrors();
    expect(documentNamed('INV-00001')->status)->toBe('issued')
        ->and(owes($customer))->toBe(1127555);

    // Issued: no more edits, no second charge.
    $this->put(at("documents/{$invoice->id}"), documentInput($customer))->assertSessionHasErrors('document');
    $this->post(at("documents/{$invoice->id}/issue"))->assertSessionHasErrors('document');
    expect(owes($customer))->toBe(1127555);
});

it('takes part and full payments on an invoice, each with its own receipt', function () {
    $yard = forecourt();
    $customer = billingCustomer();
    $this->post(at('invoices'), documentInput($customer, ['due_date' => '2026-12-08', 'tax_percent' => '']))->assertSessionHasNoErrors();
    $invoice = documentNamed('INV-00001');
    $this->post(at("documents/{$invoice->id}/issue"))->assertSessionHasNoErrors();
    expect($invoice->fresh()->total_minor)->toBe(1025050);

    $this->post(at("documents/{$invoice->id}/payments"), ['amount' => '20000.00', 'method_id' => $yard['cash']])->assertSessionHasErrors('amount');

    $this->post(at("documents/{$invoice->id}/payments"), ['amount' => '5000.00', 'method_id' => $yard['cash'], 'reference' => 'Cash at counter'])->assertSessionHasNoErrors();
    expect(documentNamed('INV-00001')->status)->toBe('partly_paid');

    $this->post(at("documents/{$invoice->id}/payments"), ['amount' => '5250.50', 'method_id' => $yard['cash']])->assertSessionHasNoErrors();
    expect(documentNamed('INV-00001')->status)->toBe('paid')
        ->and(owes($customer))->toBe(0);

    $receipts = $this->asTenant('acme', fn () => CreditEntry::query()->where('billing_document_id', $invoice->id)->where('kind', 'payment')->orderBy('number')->get());
    expect($receipts->pluck('number')->all())->toBe(['CP-00001', 'CP-00002'])
        ->and($receipts->pluck('method')->unique()->all())->toBe(['cash']);

    $this->get(at('payment-receipts'))->assertInertia(fn (Assert $page) => $page
        ->component('billing/receipts')
        ->has('receipts.data', 2)
        ->where('receipts.data.0.invoice.number', 'INV-00001'));

    $this->get(at("payment-receipts/{$receipts[0]->id}/print"))->assertOk()->assertSee('Receipt')->assertSee('CP-00001')->assertSee('Payment of invoice INV-00001');
    $pdf = $this->get(at("payment-receipts/{$receipts[0]->id}/pdf"));
    $pdf->assertOk();
    expect($pdf->headers->get('content-type'))->toBe('application/pdf')
        ->and(substr($pdf->getContent(), 0, 4))->toBe('%PDF');

    // Paid in full: cannot be voided.
    $this->post(at("documents/{$invoice->id}/void"), ['reason' => 'Mistake'])->assertSessionHasErrors('document');
});

it('voids an unpaid issued invoice by reversing its charge', function () {
    forecourt();
    $customer = billingCustomer();
    $this->post(at('invoices'), documentInput($customer))->assertSessionHasNoErrors();
    $invoice = documentNamed('INV-00001');
    $this->post(at("documents/{$invoice->id}/issue"))->assertSessionHasNoErrors();
    expect(owes($customer))->toBeGreaterThan(0);

    $this->post(at("documents/{$invoice->id}/void"), ['reason' => ''])->assertSessionHasErrors('reason');
    $this->post(at("documents/{$invoice->id}/void"), ['reason' => 'Wrong customer'])->assertSessionHasNoErrors();
    expect(documentNamed('INV-00001')->status)->toBe('void')
        ->and(owes($customer))->toBe(0);
    $this->post(at("documents/{$invoice->id}/payments"), ['amount' => '1.00', 'method_id' => 'x'])->assertSessionHasErrors('method_id');
});

it('prints and downloads quotations and invoices, with the workspace logo', function () {
    Storage::fake('local');
    forecourt();
    $customer = billingCustomer();
    $this->actingAsMember('acme', petrolPermissions(), owner: true);
    $this->put(at('branch'), ['branch_id' => $this->juba]);

    $this->post(at('settings/branding'), [
        'logo' => UploadedFile::fake()->image('logo.png', 300, 120),
        'address' => "Plot 12, Hai Cinema\nJuba",
        'phone' => '+211 920 111 222',
        'email' => 'accounts@acme.test',
        'tax_id' => 'TIN-55821',
        'document_footer' => 'Thank you for your business.',
    ])->assertSessionHasNoErrors();
    $workspace = $this->asTenant('acme', fn () => Workspace::query()->sole());
    expect($workspace->logo_path)->not->toBeNull()
        ->and(Storage::disk('local')->exists($workspace->logo_path))->toBeTrue();
    $this->get(at('branding/logo'))->assertOk();

    $this->get(at('settings?section=documents'))->assertInertia(fn (Assert $page) => $page
        ->where('branding.taxId', 'TIN-55821')
        ->where('canBrand', true)
        ->has('branding.logoUrl'));

    $this->post(at('quotations'), documentInput($customer))->assertSessionHasNoErrors();
    $quotation = documentNamed('QT-00001');
    // The web page draws the same letterhead as the printed copy.
    $this->get(at("documents/{$quotation->id}"))->assertInertia(fn (Assert $page) => $page
        ->component('billing/show')
        ->where('letterhead.name', 'Acme')
        ->where('letterhead.taxId', 'TIN-55821')
        ->where('letterhead.footer', 'Thank you for your business.')
        ->where('letterhead.logo', fn ($url) => str_contains((string) $url, '/branding/logo')));
    $this->get(at("documents/{$quotation->id}/print"))->assertOk()
        ->assertSee('Quotation')->assertSee('QT-00001')->assertSee('TIN-55821')->assertSee('Nile Transport')
        ->assertSee('data:image/png;base64', false)->assertSee('Draft');
    $pdf = $this->get(at("documents/{$quotation->id}/pdf"));
    $pdf->assertOk();
    expect(substr($pdf->getContent(), 0, 4))->toBe('%PDF')
        ->and($pdf->headers->get('content-disposition'))->toContain('quotation-QT-00001.pdf');

    // Removing the logo deletes the file.
    $old = $workspace->logo_path;
    $this->post(at('settings/branding'), ['remove_logo' => '1'])->assertSessionHasNoErrors();
    expect(Storage::disk('local')->exists($old))->toBeFalse();
});

it('prints a receipt for a pump sale', function () {
    $yard = forecourt();
    sell($yard, '20', '200.00');
    $sale = $this->asTenant('acme', fn () => FuelSale::query()->sole());

    $this->get(at("sales/{$sale->id}/receipt"))->assertOk()->assertSee($sale->number)->assertSee('20 L', false)->assertSee('Petrol');
    expect(substr($this->get(at("sales/{$sale->id}/receipt/pdf"))->getContent(), 0, 4))->toBe('%PDF');
});

it('keeps documents to people who may see them and to their station', function () {
    forecourt();
    $customer = billingCustomer();
    $this->post(at('invoices'), documentInput($customer))->assertSessionHasNoErrors();
    $invoice = documentNamed('INV-00001');

    // A cashier sees invoices but cannot prepare, issue or void them.
    $this->actingAsMember('acme', ['petrol.customers.view', 'petrol.sales.view'], branch: $this->juba);
    $this->put(at('branch'), ['branch_id' => $this->juba]);
    $this->get(at('invoices'))->assertOk();
    $this->get(at("documents/{$invoice->id}"))->assertInertia(fn (Assert $page) => $page->where('canBrand', false));
    $this->get(at("documents/{$invoice->id}/print"))->assertOk();
    $this->post(at('invoices'), documentInput($customer))->assertForbidden();
    $this->post(at("documents/{$invoice->id}/issue"))->assertForbidden();
    $this->post(at('settings/branding'), ['phone' => '1'])->assertForbidden();

    // Another station does not see it.
    $this->actingAsMember('acme', petrolPermissions(), branch: $this->wau);
    $this->put(at('branch'), ['branch_id' => $this->wau]);
    $this->get(at("documents/{$invoice->id}"))->assertNotFound();
    $this->get(at("documents/{$invoice->id}/pdf"))->assertNotFound();
});

it('refuses an invoice without lines or for an unknown customer', function () {
    forecourt();
    $customer = billingCustomer();
    $this->post(at('invoices'), documentInput($customer, ['lines' => [['description' => '', 'quantity' => '', 'unit_price' => '']]]))->assertSessionHasErrors('lines');
    $this->post(at('invoices'), documentInput('01a20000-0000-7000-8000-000000000000'))->assertSessionHasErrors('customer_id');
    $this->post(at('quotations'), documentInput($customer, ['due_date' => '2026-12-01']))->assertSessionHasErrors('due_date');
    expect($this->asTenant('acme', fn () => BillingDocument::query()->count()))->toBe(0);
});

it('opens the new quotation and invoice forms with or without a customer', function () {
    forecourt();
    $customer = billingCustomer();

    $this->get(at('invoices/create'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('billing/form')
        ->where('defaults.customer_id', '')
        ->has('customers', 1));
    $this->get(at('quotations/create?customer='))->assertOk();
    $this->get(at('quotations/create?customer=not-a-uuid'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('defaults.customer_id', ''));
    $this->get(at("invoices/create?customer={$customer}"))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('defaults.customer_id', $customer));

    $this->post(at('invoices'), documentInput($customer))->assertSessionHasNoErrors();
    $invoice = documentNamed('INV-00001');
    $this->get(at("documents/{$invoice->id}/edit"))->assertOk()->assertInertia(fn (Assert $page) => $page->component('billing/form'));
    $this->get(at('invoices?status=draft&q=nile'))->assertOk()->assertInertia(fn (Assert $page) => $page->has('documents.data', 1));
});

it('adds a typed customer and remembers typed items for next time', function () {
    forecourt();
    $existing = billingCustomer('Nile Transport');

    // A name that matches (any case) uses the existing customer.
    $this->post(at('quotations'), documentInput('', ['customer_id' => '', 'customer_name' => '  nile   transport ']))->assertSessionHasNoErrors();
    expect(documentNamed('QT-00001')->customer_id)->toBe($existing);

    // A new name becomes a customer; new line names become billing items.
    $this->post(at('invoices'), documentInput('', [
        'customer_id' => '',
        'customer_name' => 'Juba Water Works',
        'lines' => [
            ['description' => 'Petrol', 'unit' => 'L', 'quantity' => '10', 'unit_price' => '10.00'],
            ['description' => 'Engine oil 5L', 'unit' => 'can', 'quantity' => '2', 'unit_price' => '45.00'],
        ],
    ]))->assertSessionHasNoErrors();
    $customer = $this->asTenant('acme', fn () => Customer::query()->where('name', 'Juba Water Works')->sole());
    expect($customer->active)->toBeTrue()
        ->and($customer->credit_limit_minor)->toBe(0)
        ->and(documentNamed('INV-00001')->customer_id)->toBe($customer->id);

    $items = $this->asTenant('acme', fn () => BillingItem::query()->get());
    // "Petrol" is the fuel grade, so it is not remembered as an item.
    expect($items->pluck('name')->sort()->values()->all())->toBe(['Delivery', 'Engine oil 5L', 'Petrol (PMS)']);
});

it('offers remembered items with their last price', function () {
    forecourt();
    $customer = billingCustomer();
    $this->post(at('invoices'), documentInput($customer, ['lines' => [['description' => 'Engine oil 5L', 'unit' => 'can', 'quantity' => '1', 'unit_price' => '45.00']]]))->assertSessionHasNoErrors();
    $this->post(at('invoices'), documentInput($customer, ['lines' => [['description' => 'engine OIL 5l', 'unit' => 'can', 'quantity' => '1', 'unit_price' => '50.00']]]))->assertSessionHasNoErrors();

    expect($this->asTenant('acme', fn () => BillingItem::query()->count()))->toBe(1);
    $this->get(at('invoices/create'))->assertInertia(fn (Assert $page) => $page
        ->where('items', fn ($items) => collect($items)->contains(fn ($item) => $item['label'] === 'Engine oil 5L' && $item['priceMinor'] === 5000 && $item['kind'] === 'item')
            && collect($items)->contains(fn ($item) => $item['label'] === 'Petrol' && $item['kind'] === 'fuel')));

    $this->post(at('invoices'), documentInput('', ['customer_id' => '', 'customer_name' => '']))->assertSessionHasErrors('customer_id');
});

it('prints the business logo from the platform when petrol has no logo of its own', function () {
    $logo = 'https://auth.example.test/organization-logos/0f8c2d0e-6a51-4a39-9a43-2b2d1a5f7e10.png';
    $this->platform()->organization('acme', ['logo_url' => $logo]);

    forecourt();
    $customer = billingCustomer();
    $this->post(at('quotations'), documentInput($customer))->assertSessionHasNoErrors();
    $quotation = documentNamed('QT-00001');
    Http::fake([$logo => Http::response(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='), 200, ['Content-Type' => 'image/png'])]);

    $this->get(at("documents/{$quotation->id}"))->assertInertia(fn (Assert $page) => $page
        ->where('letterhead.logo', $logo));
    $this->get(at("documents/{$quotation->id}/print"))->assertOk()->assertSee('data:image/png;base64,', false);
    $this->get(at('settings?section=documents'))->assertInertia(fn (Assert $page) => $page
        ->where('branding.logoUrl', null)
        ->where('branding.businessLogoUrl', $logo));

    // Downloaded once, then kept.
    $this->get(at("documents/{$quotation->id}/print"))->assertOk();
    expect(collect(Http::recorded())->filter(fn ($pair) => $pair[0]->url() === $logo))->toHaveCount(1);
});
