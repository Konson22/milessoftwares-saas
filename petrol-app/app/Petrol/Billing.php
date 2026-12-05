<?php

namespace App\Petrol;

use App\Models\BillingDocument;
use App\Models\BillingItem;
use App\Models\CreditEntry;
use App\Models\Customer;
use App\Models\FuelProduct;
use App\Models\ServiceOffering;
use App\Models\Shift;
use App\Models\User;
use App\Support\DocumentNumbers;
use App\Support\Money;
use App\Support\Volume;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Quotations, invoices and receipts for customers.
 *
 * A quotation is an offer: it never touches a balance. Accepting it makes
 * a draft invoice with the same lines. Issuing an invoice adds its total to
 * what the customer owes (credit_entries, kind "invoice"); a payment against
 * it is an ordinary customer payment (Credit::receive) linked to the
 * invoice, and that payment is the receipt. Voiding an issued invoice with
 * nothing paid posts the reverse entry. Numbers are gap-free per type
 * (QT-, INV-; receipts keep the payment's CP- number).
 */
class Billing
{
    public const MAX_LINES = 50;

    public function __construct(
        private readonly DocumentNumbers $numbers,
        private readonly Credit $credit,
        private readonly Rates $rates,
        private readonly Audit $audit,
    ) {}

    /**
     * A new draft quotation or invoice.
     *
     * @param  array{customer_id: string, currency: string, issue_date: string, due_date?: string|null, valid_until?: string|null, tax_percent?: string|null, reference?: string|null, notes?: string|null, lines: list<array{description: string, unit?: string|null, quantity: string, unit_price: string}>}  $input
     */
    public function create(string $type, string $branchId, array $input, User $by): BillingDocument
    {
        return DB::transaction(function () use ($type, $branchId, $input, $by) {
            $document = new BillingDocument([
                'branch_id' => $branchId,
                'type' => $type,
                'number' => $this->numbers->next($type === BillingDocument::QUOTATION ? 'quotation' : 'invoice', $type === BillingDocument::QUOTATION ? 'QT' : 'INV'),
                'status' => BillingDocument::DRAFT,
                'created_by' => $by->id,
            ]);
            $this->fill($document, $input, $by);
            $this->audit->record($by, $type.'.created', $document, null, ['number' => $document->number, 'total_minor' => $document->total_minor], $branchId);

            return $document;
        });
    }

    /**
     * @param  array<string, mixed>  $input  as create()
     */
    public function update(BillingDocument $document, array $input, User $by): BillingDocument
    {
        return DB::transaction(function () use ($document, $input, $by) {
            $locked = $this->lock($document);
            if (! $locked->editable()) {
                throw ValidationException::withMessages(['document' => 'Only a draft can be changed.']);
            }
            $before = ['total_minor' => $locked->total_minor, 'customer_id' => $locked->customer_id];
            $this->fill($locked, $input, $by);
            $this->audit->record($by, $locked->type.'.updated', $locked, $before, ['total_minor' => $locked->total_minor, 'customer_id' => $locked->customer_id], $locked->branch_id);

            return $locked;
        });
    }

    /** Quotation sent to the customer: still editable, waiting for an answer. */
    public function send(BillingDocument $quotation, User $by): BillingDocument
    {
        return $this->move($quotation, BillingDocument::QUOTATION, [BillingDocument::DRAFT], BillingDocument::SENT, $by, 'quotation.sent');
    }

    public function decline(BillingDocument $quotation, User $by, ?string $reason): BillingDocument
    {
        return $this->move($quotation, BillingDocument::QUOTATION, [BillingDocument::DRAFT, BillingDocument::SENT], BillingDocument::DECLINED, $by, 'quotation.declined', $reason);
    }

    /**
     * The customer accepts: a draft invoice with the quotation's lines, to
     * check and issue.
     */
    public function convert(BillingDocument $quotation, User $by): BillingDocument
    {
        return DB::transaction(function () use ($quotation, $by) {
            $locked = $this->lock($quotation);
            if (! $locked->isQuotation() || ! in_array($locked->status, [BillingDocument::DRAFT, BillingDocument::SENT], true)) {
                throw ValidationException::withMessages(['document' => 'Only an open quotation can become an invoice.']);
            }
            $existing = BillingDocument::query()->where('quotation_id', $locked->id)->where('status', '!=', BillingDocument::VOID)->first();
            if ($existing !== null) {
                return $existing;
            }

            $invoice = $this->create(BillingDocument::INVOICE, $locked->branch_id, [
                'customer_id' => $locked->customer_id,
                'currency' => $locked->currency,
                'issue_date' => CarbonImmutable::today()->toDateString(),
                'due_date' => null,
                'tax_percent' => number_format($locked->tax_bps / 100, 2, '.', ''),
                'reference' => $locked->reference ?? $locked->number,
                'notes' => $locked->notes,
                'lines' => $locked->lines->map(fn ($line) => [
                    'description' => $line->description,
                    'unit' => $line->unit,
                    'quantity' => Volume::toLitres($line->quantity_milli),
                    'unit_price' => Money::toMajor($line->unit_price_minor, $locked->currency),
                ])->all(),
            ], $by);
            $invoice->forceFill(['quotation_id' => $locked->id])->save();

            $locked->forceFill(['status' => BillingDocument::ACCEPTED])->save();
            $this->audit->record($by, 'quotation.accepted', $locked, null, ['invoice' => $invoice->number], $locked->branch_id);

            return $invoice;
        });
    }

    /** The invoice goes on the customer's account. */
    public function issue(BillingDocument $invoice, User $by): BillingDocument
    {
        return DB::transaction(function () use ($invoice, $by) {
            $locked = $this->lock($invoice);
            if (! $locked->isInvoice() || $locked->status !== BillingDocument::DRAFT) {
                throw ValidationException::withMessages(['document' => 'Only a draft invoice can be issued.']);
            }
            if ($locked->total_minor < 1) {
                throw ValidationException::withMessages(['document' => 'An invoice needs at least one priced line.']);
            }
            $customer = Customer::query()->whereKey($locked->customer_id)->lockForUpdate()->firstOrFail();
            $snapshot = $this->rates->snapshot($locked->branch_id, $locked->currency, $locked->total_minor);

            CreditEntry::query()->create([
                'customer_id' => $customer->id,
                'branch_id' => $locked->branch_id,
                'billing_document_id' => $locked->id,
                'kind' => CreditEntry::INVOICE,
                'amount_minor' => $locked->total_minor,
                'currency' => $snapshot['currency'],
                'fx_base' => $snapshot['fx_base'],
                'fx_quote' => $snapshot['fx_quote'],
                'fx_rate_minor' => $snapshot['fx_rate_minor'],
                'reporting_amount_minor' => $snapshot['reporting_minor'],
                'idempotency_key' => 'invoice:'.$locked->id,
                'number' => $locked->number,
                'note' => 'Invoice '.$locked->number,
                'recorded_by' => $by->id,
                'occurred_at' => now(),
            ]);

            $locked->forceFill(['status' => BillingDocument::ISSUED, 'issued_by' => $by->id, 'issued_at' => now()])->save();
            $this->audit->record($by, 'invoice.issued', $locked, ['status' => BillingDocument::DRAFT], ['status' => BillingDocument::ISSUED, 'total_minor' => $locked->total_minor], $locked->branch_id);

            return $locked;
        });
    }

    /**
     * Cancel a draft, or an issued invoice nothing has been paid on (its
     * charge is reversed). A paid invoice stays: refund outside, then void.
     */
    public function void(BillingDocument $document, User $by, string $reason): BillingDocument
    {
        return DB::transaction(function () use ($document, $by, $reason) {
            $locked = $this->lock($document);
            if (! $locked->isInvoice() || ! in_array($locked->status, [BillingDocument::DRAFT, BillingDocument::ISSUED], true)) {
                throw ValidationException::withMessages(['document' => 'Only a draft or an unpaid invoice can be voided.']);
            }
            if ($locked->paidMinor() > 0) {
                throw ValidationException::withMessages(['document' => 'This invoice has payments. It cannot be voided.']);
            }

            if ($locked->status === BillingDocument::ISSUED) {
                $charge = CreditEntry::query()->where('billing_document_id', $locked->id)->where('kind', CreditEntry::INVOICE)->sole();
                CreditEntry::query()->create([
                    'customer_id' => $charge->customer_id,
                    'branch_id' => $charge->branch_id,
                    'billing_document_id' => $locked->id,
                    'kind' => CreditEntry::VOID,
                    'amount_minor' => -$charge->amount_minor,
                    'currency' => $charge->currency,
                    'fx_base' => $charge->fx_base,
                    'fx_quote' => $charge->fx_quote,
                    'fx_rate_minor' => $charge->fx_rate_minor,
                    'reporting_amount_minor' => $charge->reporting_amount_minor === null ? null : -$charge->reporting_amount_minor,
                    'idempotency_key' => 'void:'.$charge->id,
                    'note' => 'Void '.$locked->number,
                    'recorded_by' => $by->id,
                    'occurred_at' => now(),
                ]);
            }

            $before = $locked->status;
            $locked->forceFill(['status' => BillingDocument::VOID, 'voided_by' => $by->id, 'voided_at' => now(), 'void_reason' => $reason])->save();
            $this->audit->record($by, 'invoice.voided', $locked, ['status' => $before], ['status' => BillingDocument::VOID, 'reason' => $reason], $locked->branch_id);

            return $locked;
        });
    }

    /**
     * A payment against an invoice, in the invoice's currency. Returns the
     * payment entry, which is the receipt.
     */
    public function pay(BillingDocument $invoice, int $amount, string $method, ?Shift $shift, User $by, ?string $reference, ?string $key = null): CreditEntry
    {
        return DB::transaction(function () use ($invoice, $amount, $method, $shift, $by, $reference, $key) {
            $locked = $this->lock($invoice);
            if (! $locked->posted() || $locked->status === BillingDocument::PAID) {
                throw ValidationException::withMessages(['amount' => 'Only an issued invoice with a balance can be paid.']);
            }
            if ($amount > $locked->balanceMinor()) {
                throw ValidationException::withMessages(['amount' => 'That is more than the '.Money::format($locked->balanceMinor(), $locked->currency).' still due.']);
            }

            $customer = Customer::query()->findOrFail($locked->customer_id);
            $entry = $this->credit->receive($customer, $locked->branch_id, $shift, $amount, $method, $by, $key, $reference, $locked->currency, $locked);

            $status = $locked->fresh()->balanceMinor() === 0 ? BillingDocument::PAID : BillingDocument::PARTLY_PAID;
            if ($status !== $locked->status) {
                $locked->forceFill(['status' => $status])->save();
            }

            return $entry;
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function fill(BillingDocument $document, array $input, User $by): void
    {
        $customer = $this->customer($input, $by);
        $currency = strtoupper((string) $input['currency']);
        $lines = array_values(array_filter($input['lines'] ?? [], fn ($line) => trim((string) ($line['description'] ?? '')) !== ''));
        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => 'Add at least one line.']);
        }
        if (count($lines) > self::MAX_LINES) {
            throw ValidationException::withMessages(['lines' => 'At most '.self::MAX_LINES.' lines.']);
        }

        $rows = [];
        $subtotal = 0;
        foreach ($lines as $i => $line) {
            try {
                $quantity = Volume::toMilli((string) $line['quantity']);
            } catch (\InvalidArgumentException) {
                throw ValidationException::withMessages(["lines.{$i}.quantity" => 'Enter a quantity with at most 3 decimals.']);
            }
            if ($quantity < 1) {
                throw ValidationException::withMessages(["lines.{$i}.quantity" => 'Enter a quantity.']);
            }
            $price = Money::input($line['unit_price'] ?? null, $currency, "lines.{$i}.unit_price");
            $amount = Volume::amount($quantity, $price);
            $subtotal += $amount;
            $rows[] = [
                'position' => $i + 1,
                'description' => mb_substr(trim((string) $line['description']), 0, 255),
                'unit' => ($unit = trim((string) ($line['unit'] ?? ''))) === '' ? null : mb_substr($unit, 0, 16),
                'quantity_milli' => $quantity,
                'unit_price_minor' => $price,
                'amount_minor' => $amount,
            ];
        }

        $taxBps = (int) round(((float) ($input['tax_percent'] ?? 0)) * 100);
        if ($taxBps < 0 || $taxBps > 10000) {
            throw ValidationException::withMessages(['tax_percent' => 'Tax is between 0 and 100 percent.']);
        }
        $tax = intdiv($subtotal * $taxBps + 5000, 10000);

        $document->fill([
            'customer_id' => $customer->id,
            'currency' => $currency,
            'issue_date' => $input['issue_date'],
            'due_date' => $document->type === BillingDocument::INVOICE ? ($input['due_date'] ?? null) : null,
            'valid_until' => $document->type === BillingDocument::QUOTATION ? ($input['valid_until'] ?? null) : null,
            'tax_bps' => $taxBps,
            'subtotal_minor' => $subtotal,
            'tax_minor' => $tax,
            'total_minor' => $subtotal + $tax,
            'reference' => $input['reference'] ?? null,
            'notes' => $input['notes'] ?? null,
        ])->save();

        $this->remember($rows, $currency, $by);

        $document->lines()->delete();
        foreach ($rows as $row) {
            $document->lines()->create($row);
        }
        $document->unsetRelation('lines');
    }

    /**
     * The chosen customer, or the one typed by name: an existing active
     * customer with that name, otherwise a new one (individual, no credit
     * limit) that can be completed later on the Customers page.
     *
     * @param  array<string, mixed>  $input
     */
    private function customer(array $input, User $by): Customer
    {
        $id = $input['customer_id'] ?? null;
        if (is_string($id) && $id !== '') {
            $customer = Customer::query()->whereKey($id)->first();
            if ($customer === null || ! $customer->active) {
                throw ValidationException::withMessages(['customer_id' => 'Choose an active customer.']);
            }

            return $customer;
        }

        $name = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['customer_name'] ?? '')));
        if ($name === '') {
            throw ValidationException::withMessages(['customer_id' => 'Choose a customer or type a new name.']);
        }
        $same = Customer::query()->whereRaw('lower(name) = ?', [mb_strtolower($name)])->orderByDesc('active')->first();
        if ($same !== null) {
            if (! $same->active) {
                throw ValidationException::withMessages(['customer_id' => $same->name.' is inactive. Reactivate them on the Customers page first.']);
            }

            return $same;
        }

        $customer = Customer::query()->create([
            'name' => mb_substr($name, 0, 255),
            'kind' => Customer::INDIVIDUAL,
            'credit_limit_minor' => 0,
            'active' => true,
        ]);
        $this->audit->record($by, 'customer.created', $customer, null, ['name' => $customer->name, 'source' => 'billing'], null);

        return $customer;
    }

    /**
     * Lines that are not a fuel grade or a service become (or update) a
     * remembered billing item with the unit and price just used.
     *
     * @param  list<array{description: string, unit: string|null, unit_price_minor: int}>  $rows
     */
    private function remember(array $rows, string $currency, User $by): void
    {
        $known = FuelProduct::query()->pluck('name')
            ->merge(ServiceOffering::query()->pluck('name'))
            ->map(fn ($name) => BillingItem::keyFor((string) $name))
            ->flip();

        foreach ($rows as $row) {
            $key = BillingItem::keyFor($row['description']);
            if ($key === '' || $known->has($key)) {
                continue;
            }
            $item = BillingItem::query()->where('name_key', $key)->first();
            if ($item === null) {
                BillingItem::query()->create([
                    'name' => $row['description'],
                    'name_key' => $key,
                    'unit' => $row['unit'],
                    'price_minor' => $row['unit_price_minor'],
                    'currency' => $currency,
                    'active' => true,
                    'created_by' => $by->id,
                ]);
            } else {
                $item->forceFill([
                    'unit' => $row['unit'] ?? $item->unit,
                    'price_minor' => $row['unit_price_minor'],
                    'currency' => $currency,
                    'active' => true,
                ])->save();
            }
            $known->put($key, true);
        }
    }

    private function lock(BillingDocument $document): BillingDocument
    {
        return BillingDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * @param  list<string>  $from
     */
    private function move(BillingDocument $document, string $type, array $from, string $to, User $by, string $action, ?string $reason = null): BillingDocument
    {
        return DB::transaction(function () use ($document, $type, $from, $to, $by, $action, $reason) {
            $locked = $this->lock($document);
            if ($locked->type !== $type || ! in_array($locked->status, $from, true)) {
                throw ValidationException::withMessages(['document' => 'This '.$locked->type.' is already '.str_replace('_', ' ', $locked->status).'.']);
            }
            $before = $locked->status;
            $locked->forceFill(['status' => $to])->save();
            $this->audit->record($by, $action, $locked, ['status' => $before], ['status' => $to, 'reason' => $reason], $locked->branch_id);

            return $locked;
        });
    }
}
