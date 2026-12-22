<?php

use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\Bill;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderCommitment;
use App\Models\Supplier;
use Illuminate\Http\UploadedFile;

/*
| Purchase orders raised in Finance (App\Finance\PurchaseOrders, RFQ 5.13.05, 5.5.15): prepared by
| one person, approved by another, held as a commitment, received, and matched to bills.
*/

beforeEach(function () {
    $this->platform()->organization('acme');
    $this->setUpFinance('acme');
    $this->roSupplier = $this->asTenant('acme', fn () => Supplier::query()->create(['name' => 'Juba Stationers']));
    $this->roOther = $this->asTenant('acme', fn () => Supplier::query()->create(['name' => 'Other Ltd']));
    $this->roPreparer = $this->platformUser(['name' => 'Preparer']);
    $this->roApprover = $this->platformUser(['name' => 'Approver']);
    $this->actingAsMember('acme', ['finance.payables.view', 'finance.bills.manage', 'finance.purchase_orders.manage'], user: $this->roPreparer);
});

function roUrl(string $path = ''): string
{
    return test()->workspaceUrl('acme', 'purchase-orders/raised'.$path);
}

function roAccount(): string
{
    return test()->asTenant('acme', fn () => Account::query()->where('code', '6900')->sole()->id);
}

function roBill(Supplier $supplier, string $amount): Bill
{
    $number = 'INV-'.random_int(1000, 9999);
    test()->post(test()->workspaceUrl('acme', 'bills'), ['supplier_id' => $supplier->id, 'bill_date' => '2026-10-10', 'supplier_reference' => $number, 'lines' => [
        ['account_id' => roAccount(), 'description' => 'Goods', 'amount' => $amount],
    ]])->assertSessionHasNoErrors();

    return test()->asTenant('acme', fn () => Bill::query()->where('supplier_reference', $number)->sole());
}

function roOrder(array $fields = []): PurchaseOrder
{
    test()->post(roUrl(), array_merge(['supplier_id' => test()->roSupplier->id, 'account_id' => roAccount(), 'order_date' => '2026-10-05', 'description' => 'Office supplies', 'total' => '500'], $fields))
        ->assertSessionHasNoErrors();

    return test()->asTenant('acme', fn () => PurchaseOrder::query()->orderByDesc('number')->firstOrFail());
}

function roApprove(PurchaseOrder $order)
{
    test()->actingAsMember('acme', ['finance.payables.view', 'finance.purchase_orders.approve'], user: test()->roApprover);

    return test()->post(roUrl("/{$order->id}/approve"));
}

it('is approved by someone else and then held as a commitment against the budget', function () {
    $order = roOrder();
    expect($order->status)->toBe('pending')->and($order->number)->toStartWith('PO');

    // Someone who can both prepare and approve still cannot approve their own order.
    $dual = $this->platformUser(['name' => 'Dual']);
    $this->actingAsMember('acme', ['finance.payables.view', 'finance.purchase_orders.manage', 'finance.purchase_orders.approve'], user: $dual);
    $own = roOrder(['description' => 'Mine']);
    $this->post(roUrl("/{$own->id}/approve"))->assertSessionHasErrors('order');
    expect($this->asTenant('acme', fn () => $own->fresh()->status))->toBe('pending');

    roApprove($order)->assertSessionHasNoErrors();
    $order->refresh();
    $commitment = $this->asTenant('acme', fn () => PurchaseOrderCommitment::query()->findOrFail($order->commitment_id));
    expect($order->status)->toBe('approved')->and($order->approved_by)->not->toBe($order->prepared_by)
        ->and($commitment->source_app)->toBe('finance')->and($commitment->total_minor)->toBe(500_00)->and($commitment->remainingMinor())->toBe(500_00);
    $this->asTenant('acme', fn () => expect(AuditEvent::query()->whereIn('action', ['purchase_order.created', 'purchase_order.approved'])->count())->toBe(3));
    // It shows with the orders from Procurement.
    $this->get($this->workspaceUrl('acme', 'purchase-orders'))->assertOk();
});

it('matches a bill from the same supplier up to what is left, and no more', function () {
    $order = roOrder();
    roApprove($order);
    $this->actingAsMember('acme', ['finance.payables.view', 'finance.bills.manage', 'finance.purchase_orders.manage'], user: $this->roPreparer);

    $wrongSupplier = roBill($this->roOther, '100');
    $this->post(roUrl("/{$order->id}/match"), ['bill_id' => $wrongSupplier->id])->assertSessionHasErrors('bill_id');

    $big = roBill($this->roSupplier, '600');
    $this->post(roUrl("/{$order->id}/match"), ['bill_id' => $big->id])->assertSessionHasErrors('bill_id');

    $first = roBill($this->roSupplier, '300');
    $this->post(roUrl("/{$order->id}/match"), ['bill_id' => $first->id])->assertSessionHasNoErrors();
    $this->post(roUrl("/{$order->id}/match"), ['bill_id' => $first->id])->assertSessionHasErrors('bill_id');
    $commitment = $this->asTenant('acme', fn () => PurchaseOrderCommitment::query()->findOrFail($order->fresh()->commitment_id));
    expect($commitment->billed_minor)->toBe($first->total_minor)->and($commitment->remainingMinor())->toBe(200_00)
        ->and($this->asTenant('acme', fn () => $first->fresh()->purchase_order_commitment_id))->toBe($commitment->id);

    $second = roBill($this->roSupplier, '250');
    $this->post(roUrl("/{$order->id}/match"), ['bill_id' => $second->id])->assertSessionHasErrors('bill_id');
    $this->asTenant('acme', fn () => expect(AuditEvent::query()->where('action', 'purchase_order.bill_matched')->count())->toBe(1));
});

it('bills a three-way order only up to what was received', function () {
    $order = roOrder(['three_way' => '1']);
    roApprove($order);
    $this->actingAsMember('acme', ['finance.payables.view', 'finance.bills.manage', 'finance.purchase_orders.manage'], user: $this->roPreparer);
    $bill = roBill($this->roSupplier, '300');

    $this->post(roUrl("/{$order->id}/match"), ['bill_id' => $bill->id])->assertSessionHasErrors('bill_id');
    $this->post(roUrl("/{$order->id}/receive"), ['amount' => '600'])->assertSessionHasErrors('amount');
    $this->post(roUrl("/{$order->id}/receive"), ['amount' => '300'])->assertSessionHasNoErrors();
    $this->post(roUrl("/{$order->id}/match"), ['bill_id' => $bill->id])->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => $order->fresh()->received_minor))->toBe(300_00);
});

it('cancels an order, releasing its commitment, unless bills are already matched', function () {
    $pending = roOrder();
    $this->post(roUrl("/{$pending->id}/cancel"), ['reason' => 'Not needed'])->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => $pending->fresh()->status))->toBe('cancelled');

    $order = roOrder();
    roApprove($order);
    $this->actingAsMember('acme', ['finance.payables.view', 'finance.bills.manage', 'finance.purchase_orders.manage'], user: $this->roPreparer);
    $this->post(roUrl("/{$order->id}/match"), ['bill_id' => roBill($this->roSupplier, '100')->id])->assertSessionHasNoErrors();
    $this->post(roUrl("/{$order->id}/cancel"), ['reason' => 'Changed mind'])->assertSessionHasErrors('reason');

    $open = roOrder(['description' => 'Second']);
    roApprove($open);
    $this->actingAsMember('acme', ['finance.payables.view', 'finance.purchase_orders.manage'], user: $this->roPreparer);
    $this->post(roUrl("/{$open->id}/cancel"), ['reason' => 'Changed mind'])->assertSessionHasNoErrors();
    $commitment = $this->asTenant('acme', fn () => PurchaseOrderCommitment::query()->findOrFail($open->fresh()->commitment_id));
    expect($commitment->status)->toBe('released')->and($commitment->remainingMinor())->toBe(0);
});

it('needs the right permission for every step', function () {
    $this->actingAsMember('acme', ['finance.payables.view'], user: $this->platformUser(['name' => 'Reader']));
    $this->get(roUrl())->assertOk();
    $this->post(roUrl(), ['supplier_id' => $this->roSupplier->id, 'account_id' => roAccount(), 'order_date' => '2026-10-05', 'description' => 'X', 'total' => '5'])->assertForbidden();

    $this->actingAsMember('acme', ['finance.purchase_orders.manage'], user: $this->roPreparer);
    $order = roOrder();
    $this->actingAsMember('acme', ['finance.purchase_orders.manage'], user: $this->platformUser(['name' => 'Manager only']));
    $this->post(roUrl("/{$order->id}/approve"))->assertForbidden();
    $this->actingAsMember('acme', ['finance.journals.view'], user: $this->platformUser(['name' => 'Nobody']));
    $this->get(roUrl())->assertForbidden();
});

it('prices an order by its lines, takes receipts line by line and prints it', function () {
    $lines = [
        ['description' => 'Printer paper', 'quantity' => '10', 'unit_price' => '12.50'],
        ['description' => 'Toner', 'quantity' => '2.5', 'unit_price' => '40'],
    ];
    $this->post(roUrl(), ['supplier_id' => $this->roSupplier->id, 'account_id' => roAccount(), 'order_date' => '2026-10-05', 'description' => 'Office', 'three_way' => '1', 'lines' => $lines])->assertSessionHasNoErrors();
    $order = $this->asTenant('acme', fn () => PurchaseOrder::query()->sole());
    $paper = $this->asTenant('acme', fn () => $order->lines()->where('description', 'Printer paper')->sole());
    $toner = $this->asTenant('acme', fn () => $order->lines()->where('description', 'Toner')->sole());
    expect($order->total_minor)->toBe(225_00)->and($paper->amount_minor)->toBe(125_00)->and($toner->quantity_milli)->toBe(2500)->and($toner->amount_minor)->toBe(100_00);

    // Bad quantities and lines are refused; a total alone still works.
    $this->post(roUrl(), ['supplier_id' => $this->roSupplier->id, 'account_id' => roAccount(), 'order_date' => '2026-10-05', 'description' => 'x', 'lines' => [['description' => 'A', 'quantity' => '1.2345', 'unit_price' => '5']]])->assertSessionHasErrors('lines.0.quantity');
    $this->post(roUrl(), ['supplier_id' => $this->roSupplier->id, 'account_id' => roAccount(), 'order_date' => '2026-10-05', 'description' => 'x'])->assertSessionHasErrors('total');

    $this->actingAsMember('acme', ['finance.payables.view', 'finance.purchase_orders.approve'], user: $this->roApprover);
    $this->post(roUrl("/{$order->id}/approve"))->assertSessionHasNoErrors();
    $this->actingAsMember('acme', ['finance.payables.view', 'finance.bills.manage', 'finance.purchase_orders.manage'], user: $this->roPreparer);

    // Partial delivery by line: half the paper and one of the toner's 2.5 units.
    $this->post(roUrl("/{$order->id}/receive"), ['amount' => '10'])->assertSessionHasErrors('quantities');
    $this->post(roUrl("/{$order->id}/receive"), ['quantities' => [$paper->id => '5', $toner->id => '1']])->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => $order->fresh()->received_minor))->toBe(62_50 + 40_00);
    $this->post(roUrl("/{$order->id}/receive"), ['quantities' => [$paper->id => '6']])->assertSessionHasErrors('quantities');
    $this->post(roUrl("/{$order->id}/receive"), ['quantities' => [$paper->id => '5', $toner->id => '1.5']])->assertSessionHasNoErrors();
    expect($this->asTenant('acme', fn () => $order->fresh()->received_minor))->toBe(225_00);

    // Three-way: a bill above what was received is refused until it was.
    $this->post(roUrl("/{$order->id}/match"), ['bill_id' => roBill($this->roSupplier, '225')->id])->assertSessionHasNoErrors();

    $this->get(roUrl("/{$order->id}/print"))->assertOk()->assertDownload("{$order->number}.pdf");
    expect($this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'purchase_order.received')->count()))->toBe(2);
});

it('keeps a delivery-note record for each receipt, with the note attached', function () {
    $order = roOrder(['total' => '300']);
    roApprove($order);
    $this->actingAsMember('acme', ['finance.payables.view', 'finance.purchase_orders.manage'], user: $this->roPreparer);

    $this->post(roUrl("/{$order->id}/receive"), ['amount' => '100', 'reference' => 'DN-77', 'received_on' => '2026-10-06'])->assertSessionHasNoErrors();
    $this->post(roUrl("/{$order->id}/receive"), ['amount' => '50', 'received_on' => '2999-01-01'])->assertSessionHasErrors('received_on');

    $receipt = $this->asTenant('acme', fn () => $order->receipts()->get());
    expect($receipt)->toHaveCount(1)
        ->and($receipt[0]->reference)->toBe('DN-77')
        ->and($receipt[0]->amount_minor)->toBe(100_00)
        ->and($receipt[0]->received_on->toDateString())->toBe('2026-10-06');

    $this->post($this->workspaceUrl('acme', "delivery-notes/{$receipt[0]->id}/attachments"), ['file' => UploadedFile::fake()->create('dn-77.pdf', 20, 'application/pdf'), 'document_type' => 'delivery_note'])->assertSessionHasNoErrors();
    $this->get(roUrl())->assertInertia(fn ($page) => $page->where('orders.0.receipts.0.attachments.0.name', 'dn-77.pdf')->where('orders.0.receipts.0.reference', 'DN-77'));
});
