<?php

namespace App\Procurement;

use App\Models\User;
use App\Models\Workspace;
use App\Procurement\Models\Supplier;
use App\Procurement\Models\SupplierDocument;
use App\Procurement\Models\SupplierDocumentType;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Supplier compliance documents (ADR-0041 D8): the kinds of document the
 * organization asks for, each supplier's versions of them, their
 * verification, and what is missing, expired or expiring.
 *
 * A new upload supersedes the previous version (kept, never deleted).
 * Verification is a separate decision, by someone other than the uploader
 * unless the organization allows self-approval.
 */
final class SupplierDocuments
{
    /** Days before expiry a document counts as expiring. */
    public const EXPIRING_DAYS = 30;

    /** A starting set an organization may adopt and then change. */
    public const STANDARD = [
        ['Business registration certificate', true, false],
        ['Tax clearance certificate', true, true],
        ['Operating licence', false, true],
        ['Bank details letter', false, false],
        ['Anti-fraud and anti-corruption declaration', false, false],
        ['Ethical conduct declaration', false, false],
        ['Insurance certificate', false, true],
        ['Manufacturer authorization letter', false, true],
        ['Quality certification', false, true],
    ];

    public static function key(string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/', ' ', $name)));
    }

    /** @return Collection<int, SupplierDocumentType> */
    public static function types(bool $activeOnly = false): Collection
    {
        return SupplierDocumentType::query()->when($activeOnly, fn ($q) => $q->where('active', true))->orderBy('sort')->orderBy('name')->get();
    }

    public static function adoptStandard(User $by): int
    {
        $added = 0;
        DB::transaction(function () use (&$added, $by) {
            foreach (self::STANDARD as [$name, $required, $expires]) {
                if (SupplierDocumentType::query()->where('name_key', self::key($name))->exists()) {
                    continue;
                }
                $type = SupplierDocumentType::query()->create([
                    'name' => $name, 'name_key' => self::key($name), 'required' => $required, 'expires' => $expires,
                    'sort' => (int) SupplierDocumentType::query()->max('sort') + 10,
                ]);
                AuditTrail::record('document_type.created', $type, $by, ['standard' => true]);
                $added++;
            }
        });

        return $added;
    }

    /** @param  array<string, mixed>  $data  name, description, required, expires, category_id, active */
    public static function saveType(?SupplierDocumentType $type, array $data, User $by): SupplierDocumentType
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Name the document.']);
        }
        if (SupplierDocumentType::query()->where('name_key', self::key($name))->when($type !== null, fn ($q) => $q->whereKeyNot($type->id))->exists()) {
            throw ValidationException::withMessages(['name' => 'There is already a document of this name.']);
        }
        $category = is_string($data['category_id'] ?? null) && $data['category_id'] !== '' ? $data['category_id'] : null;
        if ($category !== null && ! Models\ProcurementCategory::query()->whereKey($category)->exists()) {
            throw ValidationException::withMessages(['category_id' => 'Choose one of your categories.']);
        }

        return DB::transaction(function () use ($type, $data, $by, $name, $category) {
            $model = $type ?? new SupplierDocumentType(['sort' => (int) SupplierDocumentType::query()->max('sort') + 10]);
            $model->fill([
                'name' => mb_substr($name, 0, 120), 'name_key' => mb_substr(self::key($name), 0, 120),
                'description' => is_string($data['description'] ?? null) && trim($data['description']) !== '' ? trim($data['description']) : null,
                'required' => filter_var($data['required'] ?? false, FILTER_VALIDATE_BOOL),
                'expires' => filter_var($data['expires'] ?? false, FILTER_VALIDATE_BOOL),
                'category_id' => $category,
                'active' => filter_var($data['active'] ?? true, FILTER_VALIDATE_BOOL),
            ])->save();
            AuditTrail::record($type === null ? 'document_type.created' : 'document_type.updated', $model, $by, ['required' => $model->required, 'expires' => $model->expires]);

            return $model;
        });
    }

    /**
     * A new version of a supplier's document of this type; the current one is superseded.
     *
     * @param  array<string, mixed>  $data  reference, issued_on, expires_on, note
     */
    public static function upload(Supplier $supplier, SupplierDocumentType $type, UploadedFile $file, array $data, User $by): SupplierDocument
    {
        if (! $type->active) {
            throw ValidationException::withMessages(['type_id' => 'This kind of document is no longer asked for.']);
        }
        $issued = self::date($data['issued_on'] ?? null, 'issued_on');
        $expires = self::date($data['expires_on'] ?? null, 'expires_on');
        if ($type->expires && $expires === null) {
            throw ValidationException::withMessages(['expires_on' => "Give the date the {$type->name} expires."]);
        }
        if ($issued !== null && $expires !== null && $expires < $issued) {
            throw ValidationException::withMessages(['expires_on' => 'It cannot expire before it was issued.']);
        }

        return DB::transaction(function () use ($supplier, $type, $file, $data, $by, $issued, $expires) {
            $current = SupplierDocument::query()->where('supplier_id', $supplier->id)->where('type_id', $type->id)
                ->where('status', '!=', 'superseded')->lockForUpdate()->first();
            $stored = Documents::attach('supplier', $supplier, $file, $by);
            $current?->forceFill(['status' => 'superseded'])->save();
            $document = SupplierDocument::query()->create([
                'supplier_id' => $supplier->id, 'type_id' => $type->id, 'document_id' => $stored->id,
                'reference' => is_string($data['reference'] ?? null) && trim($data['reference']) !== '' ? mb_substr(trim($data['reference']), 0, 120) : null,
                'issued_on' => $issued, 'expires_on' => $expires,
                'note' => is_string($data['note'] ?? null) && trim($data['note']) !== '' ? trim($data['note']) : null,
                'version' => ($current->version ?? 0) + 1, 'uploaded_by' => $by->id, 'status' => 'pending',
            ]);
            AuditTrail::record('supplier.document_added', $supplier, $by, [
                'document' => $type->name, 'version' => $document->version, 'expires_on' => $expires,
            ]);

            return $document;
        });
    }

    public static function verify(SupplierDocument $document, string $decision, ?string $note, User $by): SupplierDocument
    {
        if (! in_array($decision, ['verified', 'rejected'], true)) {
            throw ValidationException::withMessages(['decision' => 'Verify or reject.']);
        }
        if ($decision === 'rejected' && trim((string) $note) === '') {
            throw ValidationException::withMessages(['note' => 'Say why the document is rejected.']);
        }

        return DB::transaction(function () use ($document, $decision, $note, $by) {
            $document = SupplierDocument::query()->with(['type', 'supplier'])->lockForUpdate()->findOrFail($document->id);
            if ($document->status !== 'pending') {
                throw ValidationException::withMessages(['decision' => 'Only a document waiting for verification is decided.']);
            }
            if ($document->uploaded_by === $by->id && ! Workspace::settings()->allow_self_approval) {
                throw ValidationException::withMessages(['decision' => 'Someone other than whoever uploaded it verifies the document.']);
            }
            $document->forceFill([
                'status' => $decision, 'verified_by' => $by->id, 'verified_at' => now(),
                'verification_note' => $note !== null && trim($note) !== '' ? trim($note) : null,
            ])->save();
            AuditTrail::record('supplier.document_'.$decision, $document->supplier, $by, ['document' => $document->type->name, 'version' => $document->version, 'note' => $note]);

            return $document;
        });
    }

    /**
     * Each document the supplier is asked for, and where it stands:
     * missing, pending, rejected, expired, expiring, verified.
     *
     * @return list<array{type: SupplierDocumentType, document: SupplierDocument|null, state: string}>
     */
    public static function compliance(Supplier $supplier, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $categories = Categories::ofSupplier($supplier->id);
        $current = SupplierDocument::query()->where('supplier_id', $supplier->id)->where('status', '!=', 'superseded')->get()->keyBy('type_id');
        $rows = [];
        foreach (self::types(true) as $type) {
            $applies = $type->category_id === null || in_array($type->category_id, $categories, true);
            $document = $current->get($type->id);
            if (! $applies && $document === null) {
                continue;
            }
            $rows[] = ['type' => $type, 'document' => $document, 'state' => self::state($document, $today)];
        }

        return $rows;
    }

    /** missing, pending, rejected, expired, expiring or verified. */
    public static function state(?SupplierDocument $document, CarbonImmutable $today): string
    {
        return match (true) {
            $document === null => 'missing',
            $document->expires_on !== null && $document->expires_on->lt($today) => 'expired',
            $document->status === 'rejected' => 'rejected',
            $document->status === 'pending' => 'pending',
            $document->expires_on !== null && $document->expires_on->lte($today->addDays(self::EXPIRING_DAYS)) => 'expiring',
            default => 'verified',
        };
    }

    /** Whether every required document is verified and in date. */
    public static function complete(Supplier $supplier): bool
    {
        foreach (self::compliance($supplier) as $row) {
            if ($row['type']->required && ! in_array($row['state'], ['verified', 'expiring'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Current documents that have expired or expire within the window, soonest first.
     *
     * @return Collection<int, SupplierDocument>
     */
    public static function expiring(?CarbonImmutable $today = null): Collection
    {
        $today ??= CarbonImmutable::today();

        return SupplierDocument::query()->with(['type', 'supplier'])->where('status', '!=', 'superseded')->whereNotNull('expires_on')
            ->whereDate('expires_on', '<=', $today->addDays(self::EXPIRING_DAYS)->toDateString())->orderBy('expires_on')->get();
    }

    private static function date(mixed $value, string $field): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            throw ValidationException::withMessages([$field => 'Give a date (YYYY-MM-DD).']);
        }

        return $value;
    }
}
