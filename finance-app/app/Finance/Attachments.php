<?php

namespace App\Finance;

use App\Models\Attachment;
use App\Models\BankStatement;
use App\Models\Bill;
use App\Models\Budget;
use App\Models\CustomerPayment;
use App\Models\Grant;
use App\Models\Invoice;
use App\Models\Journal;
use App\Models\PaymentRequest;
use App\Models\PayrollRun;
use App\Models\PettyCashVoucher;
use App\Models\PurchaseOrderReceipt;
use App\Models\StaffAdvance;
use App\Models\SupplierPayment;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Supporting documents on the records that move money: journals, bills,
 * invoices, payment requests and supplier payments, and on grants, budgets,
 * bank reconciliations and payroll runs. Who may see a document is who may see its
 * record; who may add one is who may prepare that kind of record. Documents
 * are evidence: they are added (and audited), never replaced or removed.
 */
class Attachments
{
    public const DISK = 'local';

    /** What a document may be: PDF, Office files or a photo, up to 10 MB. */
    public const RULES = ['required', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,webp,heic,doc,docx,xls,xlsx,csv'];

    /**
     * The route word for each kind of record, its model, and the catalog
     * permissions that see it and add to it (any one of each list).
     *
     * @var array<string, array{type: string, model: class-string<Model>, view: list<string>, add: list<string>}>
     */
    public const SUBJECTS = [
        'journals' => [
            'type' => 'journal', 'model' => Journal::class,
            'view' => ['finance.journals.view'],
            'add' => ['finance.journals.prepare', 'finance.journals.post'],
        ],
        'bills' => [
            'type' => 'bill', 'model' => Bill::class,
            'view' => ['finance.payables.view'],
            'add' => ['finance.bills.manage'],
        ],
        'invoices' => [
            'type' => 'invoice', 'model' => Invoice::class,
            'view' => ['finance.receivables.view'],
            'add' => ['finance.receivables.manage'],
        ],
        'payment-requests' => [
            'type' => 'payment_request', 'model' => PaymentRequest::class,
            'view' => ['finance.payments.view', 'finance.payments.prepare', 'finance.payments.review', 'finance.payments.approve', 'finance.payments.disburse'],
            'add' => ['finance.payments.prepare'],
        ],
        // Supporting records for donors, auditors and bank reviews (RFQ 5.13.07, 5.13.10, 5.13.12).
        'grants' => [
            'type' => 'grant', 'model' => Grant::class,
            'view' => ['finance.grants.manage', 'finance.reports.view'],
            'add' => ['finance.grants.manage'],
        ],
        'bank-statements' => [
            'type' => 'bank_statement', 'model' => BankStatement::class,
            'view' => ['finance.banking.view'],
            'add' => ['finance.banking.reconcile'],
        ],
        'payroll-runs' => [
            'type' => 'payroll_run', 'model' => PayrollRun::class,
            'view' => ['finance.payroll.pay.view'],
            'add' => ['finance.payroll.runs.prepare'],
        ],
        'supplier-payments' => [
            'type' => 'supplier_payment', 'model' => SupplierPayment::class,
            'view' => ['finance.payments.view'],
            'add' => ['finance.payments.prepare', 'finance.payments.disburse'],
        ],
        'budgets' => [
            'type' => 'budget', 'model' => Budget::class,
            'view' => ['finance.budgets.manage', 'finance.reports.view'],
            'add' => ['finance.budgets.manage'],
        ],
        // Evidence on petty cash, advances and customer receipts (RFQ 5.13.01).
        'petty-cash-vouchers' => [
            'type' => 'petty_cash_voucher', 'model' => PettyCashVoucher::class,
            'view' => ['finance.banking.view'],
            'add' => ['finance.pettycash.record'],
        ],
        // The supplier's delivery note for one receipt on an order (RFQ 5.13.08).
        'delivery-notes' => [
            'type' => 'purchase_order_receipt', 'model' => PurchaseOrderReceipt::class,
            'view' => ['finance.payables.view'],
            'add' => ['finance.purchase_orders.manage'],
        ],
        'advances' => [
            'type' => 'staff_advance', 'model' => StaffAdvance::class,
            'view' => ['finance.payments.view', 'finance.payments.prepare'],
            'add' => ['finance.payments.prepare'],
        ],
        'customer-payments' => [
            'type' => 'customer_payment', 'model' => CustomerPayment::class,
            'view' => ['finance.receivables.view', 'finance.receipts.record'],
            'add' => ['finance.receivables.manage', 'finance.receipts.record'],
        ],
    ];

    /** What a document is, for the documents register. */
    public const TYPES = ['contract' => 'Contract', 'delivery_note' => 'Delivery note', 'receipt' => 'Receipt', 'approval' => 'Approval', 'other' => 'Other'];

    /** Kinds of record with a page of their own, so the register can link to them. */
    public const LINKED = ['journals', 'bills', 'invoices', 'grants', 'budgets', 'advances'];

    public function __construct(private readonly Audit $audit) {}

    /**
     * Stores the file first, then the row and the audit entry together; a
     * failed row removes the file again.
     */
    public function add(Model $subject, UploadedFile $file, User $by, ?string $documentType = null): Attachment
    {
        $type = self::typeOf($subject);
        $path = 'attachments/'.$subject->getAttribute('organization_id').'/'.Str::uuid7().'.'.($file->guessExtension() ?? 'bin');
        if (Storage::disk(self::DISK)->putFileAs(dirname($path), $file, basename($path)) === false) {
            throw ValidationException::withMessages(['file' => 'The document could not be stored.']);
        }

        try {
            return DB::transaction(function () use ($subject, $type, $file, $path, $by, $documentType) {
                $attachment = Attachment::query()->create([
                    'subject_type' => $type,
                    'subject_id' => $subject->getKey(),
                    'name' => mb_substr($file->getClientOriginalName(), 0, 255),
                    'path' => $path,
                    'mime' => mb_substr($file->getMimeType() ?? 'application/octet-stream', 0, 100),
                    'size' => (int) $file->getSize(),
                    'sha256' => hash_file('sha256', (string) $file->getRealPath()),
                    'uploaded_by' => $by->id,
                    'document_type' => $documentType,
                ]);
                $this->audit->record('attachment.added', $subject, null, ['document' => $attachment->name, 'attachment_id' => $attachment->id, 'type' => $documentType], $by);

                return $attachment;
            });
        } catch (Throwable $e) {
            Storage::disk(self::DISK)->delete($path);

            throw $e;
        }
    }

    /**
     * The record's documents, oldest first, as the pages show them.
     *
     * @return list<array{id: string, name: string, type: string|null, size: int, uploadedBy: string, uploadedAt: string}>
     */
    public function listFor(Model $subject): array
    {
        $key = $subject->getKey();

        return $this->listForMany(self::typeOf($subject), [is_string($key) ? $key : ''])[$key] ?? [];
    }

    /**
     * Documents of many records of one kind at once (lists), by record id.
     *
     * @param  list<string>  $ids
     * @return array<string, list<array{id: string, name: string, type: string|null, size: int, uploadedBy: string, uploadedAt: string}>>
     */
    public function listForMany(string $type, array $ids): array
    {
        $byRecord = [];
        if ($ids === []) {
            return $byRecord;
        }

        $attachments = Attachment::query()
            ->with('uploader:id,name')
            ->where('subject_type', $type)
            ->whereIn('subject_id', $ids)
            ->orderBy('created_at')
            ->get();
        foreach ($attachments as $attachment) {
            $byRecord[$attachment->subject_id][] = [
                'id' => $attachment->id,
                'name' => $attachment->name,
                'type' => self::TYPES[$attachment->document_type] ?? null,
                'size' => $attachment->size,
                'uploadedBy' => $attachment->uploader->name,
                'uploadedAt' => $attachment->created_at->toDateTimeString(),
            ];
        }

        return $byRecord;
    }

    /** Whether the member may add documents to this kind of record ('bills'). */
    public static function canAdd(?Authenticatable $user, string $subjects): bool
    {
        return Gate::forUser($user)->any(self::SUBJECTS[$subjects]['add']);
    }

    /** Whether the member may see documents on records of this type ('bill'). */
    public static function canView(?Authenticatable $user, string $type): bool
    {
        foreach (self::SUBJECTS as $subject) {
            if ($subject['type'] === $type) {
                return Gate::forUser($user)->any($subject['view']);
            }
        }

        return false;
    }

    private static function typeOf(Model $subject): string
    {
        foreach (self::SUBJECTS as $entry) {
            if ($subject instanceof $entry['model']) {
                return $entry['type'];
            }
        }

        throw new \LogicException('Documents cannot be attached to a '.class_basename($subject).'.');
    }
}
