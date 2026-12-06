<?php

namespace App\Petrol;

use App\Models\BillingDocument;
use App\Models\BillingDocumentLine;
use App\Models\CreditEntry;
use App\Models\Customer;
use App\Models\FuelSale;
use App\Models\SalePayment;
use App\Models\User;
use App\Models\Workspace;
use App\Support\CurrentBranch;
use App\Support\Money;
use App\Support\Volume;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Miles\PlatformClient\Tenancy\CurrentTenant;
use Throwable;

/**
 * Quotations, invoices and receipts as one printable page: the same HTML is
 * shown for the browser's print dialog and turned into a PDF. The logo is
 * embedded (dompdf fetches nothing from the network).
 */
class PrintedDocuments
{
    public const LOGO_DISK = 'local';

    /**
     * @return array<string, mixed>
     */
    public function forDocument(BillingDocument $document): array
    {
        $document->loadMissing(['lines', 'customer']);
        $currency = $document->currency;
        $isInvoice = $document->isInvoice();

        return $this->page([
            'kind' => $document->type,
            'title' => $isInvoice ? 'Invoice' : 'Quotation',
            'number' => $document->number,
            'status' => $document->status,
            'stamp' => match ($document->status) {
                BillingDocument::DRAFT => 'Draft',
                BillingDocument::VOID => 'Void',
                BillingDocument::DECLINED => 'Declined',
                BillingDocument::PAID => 'Paid',
                default => null,
            },
            'facts' => array_filter([
                'Date' => $document->issue_date->format('d M Y'),
                'Due' => $document->due_date?->format('d M Y'),
                'Valid until' => $document->valid_until?->format('d M Y'),
                'Reference' => $document->reference,
                'Currency' => $currency,
            ]),
            'party' => $this->party($document->customer, $isInvoice ? 'Bill to' : 'Prepared for'),
            'lines' => $document->lines->map(fn (BillingDocumentLine $line) => [
                'description' => $line->description,
                'quantity' => $this->quantity($line->quantity_milli),
                'unit' => $line->unit,
                'price' => Money::toMajor($line->unit_price_minor, $currency),
                'amount' => Money::toMajor($line->amount_minor, $currency),
            ])->all(),
            'totals' => array_filter([
                'Subtotal' => Money::format($document->subtotal_minor, $currency),
                'Tax ('.rtrim(rtrim(number_format($document->tax_bps / 100, 2), '0'), '.').'%)' => $document->tax_bps > 0 ? Money::format($document->tax_minor, $currency) : null,
                'Total' => Money::format($document->total_minor, $currency),
                'Paid' => $isInvoice && $document->posted() ? Money::format($document->paidMinor(), $currency) : null,
                'Balance due' => $isInvoice && $document->posted() ? Money::format($document->balanceMinor(), $currency) : null,
            ]),
            'notes' => $document->notes,
            'footnote' => $document->status === BillingDocument::VOID ? 'Voided: '.$document->void_reason : null,
        ]);
    }

    /**
     * A customer payment (CP-…), optionally against an invoice.
     *
     * @return array<string, mixed>
     */
    public function forPayment(CreditEntry $payment): array
    {
        $payment->loadMissing(['customer', 'document', 'recorder']);
        $currency = $payment->currency ?: Money::currency();
        $amount = -$payment->amount_minor;
        $invoice = $payment->document;

        return $this->page([
            'kind' => 'receipt',
            'title' => 'Receipt',
            'number' => $payment->number ?? strtoupper(substr($payment->id, -8)),
            'status' => 'paid',
            'stamp' => null,
            'facts' => array_filter([
                'Date' => $payment->occurred_at->format('d M Y H:i'),
                'Method' => $payment->method === null ? null : ucwords(str_replace('_', ' ', $payment->method)),
                'Reference' => $payment->note,
                'Received by' => $payment->recorder?->name,
            ]),
            'party' => $this->party($payment->customer, 'Received from'),
            'lines' => [[
                'description' => $invoice !== null ? 'Payment of invoice '.$invoice->number : 'Payment on account',
                'quantity' => null,
                'unit' => null,
                'price' => null,
                'amount' => Money::toMajor($amount, $currency),
            ]],
            'totals' => array_filter([
                'Amount received' => Money::format($amount, $currency),
                'Invoice balance' => $invoice !== null ? Money::format($invoice->balanceMinor(), $invoice->currency) : null,
            ]),
            'notes' => null,
            'footnote' => null,
        ]);
    }

    /**
     * The receipt for a pump sale.
     *
     * @return array<string, mixed>
     */
    public function forSale(FuelSale $sale): array
    {
        $sale->loadMissing(['payments', 'product', 'nozzle', 'attendant']);
        $currency = $sale->currency ?: Money::currency();
        $customer = $sale->customer_id === null ? null : Customer::query()->find($sale->customer_id);

        return $this->page([
            'kind' => 'sale',
            'title' => 'Receipt',
            'number' => $sale->number,
            'status' => $sale->status,
            'stamp' => $sale->isPosted() ? null : 'Void',
            'facts' => array_filter([
                'Date' => $sale->sold_at->format('d M Y H:i'),
                'Pump' => $sale->nozzle?->code,
                'Vehicle' => $sale->vehicle_plate,
                'Driver' => $sale->driver_name,
                'Attendant' => $sale->attendant?->name,
                'Served by' => User::query()->whereKey($sale->sold_by)->value('name'),
            ]),
            'party' => $customer === null ? null : $this->party($customer, 'Customer'),
            'lines' => [[
                'description' => $sale->product?->name ?? 'Fuel',
                'quantity' => $this->quantity($sale->quantity_milli),
                'unit' => 'L',
                'price' => Money::toMajor($sale->unit_price_minor, $currency),
                'amount' => Money::toMajor($sale->total_minor, $currency),
            ]],
            'totals' => ['Total' => Money::format($sale->total_minor, $currency)]
                + $sale->payments->mapWithKeys(fn (SalePayment $payment) => [
                    'Paid by '.str_replace('_', ' ', $payment->kind) => Money::format($payment->amount_minor, $payment->currency ?? $currency),
                ])->all(),
            'notes' => null,
            'footnote' => $sale->isPosted() ? null : 'Voided: '.$sale->void_reason,
        ]);
    }

    /**
     * @param  array<string, mixed>  $page
     */
    public function pdf(array $page): Response
    {
        return Pdf::loadView('documents.print', $page + ['forPdf' => true])
            ->setPaper('a4')
            ->setOption('isFontSubsettingEnabled', true)
            ->download($this->fileName($page));
    }

    /**
     * @param  array<string, mixed>  $page
     */
    public function printable(array $page): Response
    {
        return response()->view('documents.print', $page + ['forPdf' => false]);
    }

    /**
     * The logo as a data URI, for both the PDF and the print page.
     */
    public function logoData(?Workspace $workspace = null): ?string
    {
        $path = ($workspace ?? Workspace::current())?->logo_path;
        if (! is_string($path) || ! Storage::disk(self::LOGO_DISK)->exists($path)) {
            return $this->businessLogoData();
        }
        $mime = Storage::disk(self::LOGO_DISK)->mimeType($path) ?: 'image/png';

        return 'data:'.$mime.';base64,'.base64_encode((string) Storage::disk(self::LOGO_DISK)->get($path));
    }

    /**
     * The business logo the owner set on the platform (General settings),
     * used when petrol has no logo of its own. Its URL never changes meaning
     * (a new logo gets a new URL), so the downloaded image is kept for a
     * month; a failed download prints no logo and is tried again next time.
     */
    public function businessLogoUrl(): ?string
    {
        return app(CurrentTenant::class)->get()?->logoUrl;
    }

    private function businessLogoData(): ?string
    {
        $url = $this->businessLogoUrl();
        if ($url === null) {
            return null;
        }

        $key = 'petrol:business-logo:'.sha1($url);
        $cached = Cache::get($key);
        if (is_string($cached)) {
            return $cached;
        }

        try {
            $response = Http::timeout(5)->get($url);
        } catch (Throwable) {
            return null;
        }

        $mime = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));
        if (! $response->successful() || ! in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            return null;
        }

        $data = 'data:'.$mime.';base64,'.base64_encode($response->body());
        Cache::put($key, $data, now()->addDays(30));

        return $data;
    }

    /**
     * @param  array<string, mixed>  $page
     * @return array<string, mixed>
     */
    private function page(array $page): array
    {
        return $page + [
            'organization' => $this->letterhead(),
            'printedAt' => now()->format('d M Y H:i'),
        ];
    }

    /**
     * The letterhead printed on every document, and drawn on the web page by
     * components/letterhead.tsx. On paper the logo is embedded; on the web
     * it is the logo's URL.
     *
     * @return array{name: string, logo: string|null, branch: string|null, address: string|null, phone: string|null, email: string|null, taxId: string|null, footer: string|null}
     */
    public function letterhead(bool $forWeb = false): array
    {
        $workspace = Workspace::current();
        $path = $workspace?->logo_path;

        return [
            'name' => $workspace?->display_name ?? (string) config('app.name'),
            'logo' => $forWeb
                ? ($path === null ? $this->businessLogoUrl() : route('branding.logo', ['v' => substr(md5((string) $path), 0, 8)]))
                : $this->logoData($workspace),
            'branch' => app(CurrentBranch::class)->get()?->name,
            'address' => $workspace?->address,
            'phone' => $workspace?->phone,
            'email' => $workspace?->email,
            'taxId' => $workspace?->tax_id,
            'footer' => $workspace?->document_footer,
        ];
    }

    /**
     * @return array{label: string, name: string, lines: list<string>}
     */
    private function party(?Customer $customer, string $label): array
    {
        return [
            'label' => $label,
            'name' => $customer?->name ?? 'Customer',
            'lines' => array_values(array_filter([
                $customer?->phone,
                $customer?->email,
                $customer?->tax_id === null ? null : 'Tax ID '.$customer->tax_id,
            ])),
        ];
    }

    private function quantity(int $milli): string
    {
        $text = Volume::toLitres($milli);

        return rtrim(rtrim($text, '0'), '.');
    }

    /**
     * @param  array<string, mixed>  $page
     */
    private function fileName(array $page): string
    {
        return strtolower($page['title']).'-'.preg_replace('/[^A-Za-z0-9-]/', '', (string) $page['number']).'.pdf';
    }
}
