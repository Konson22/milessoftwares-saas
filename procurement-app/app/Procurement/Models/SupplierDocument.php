<?php

namespace App\Procurement\Models;

use App\Procurement\Models\Concerns\TenantModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One version of a supplier's compliance document (ADR-0041 D8).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $supplier_id
 * @property string $type_id
 * @property string $document_id the file (procurement_documents)
 * @property string|null $reference
 * @property CarbonImmutable|null $issued_on
 * @property CarbonImmutable|null $expires_on
 * @property string $status pending, verified, rejected or superseded
 * @property string|null $note
 * @property int $version
 * @property string $uploaded_by
 * @property string|null $verified_by
 * @property CarbonImmutable|null $verified_at
 * @property string|null $verification_note
 * @property CarbonImmutable|null $created_at
 * @property-read SupplierDocumentType $type
 * @property-read Supplier $supplier
 * @property-read Document $file
 */
class SupplierDocument extends Model
{
    use TenantModel;

    protected $table = 'supplier_documents';

    protected $guarded = ['id', 'organization_id'];

    /** @return BelongsTo<SupplierDocumentType, $this> */
    public function type(): BelongsTo
    {
        return $this->belongsTo(SupplierDocumentType::class, 'type_id');
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return BelongsTo<Document, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'document_id');
    }

    protected function casts(): array
    {
        return ['issued_on' => 'immutable_date', 'expires_on' => 'immutable_date', 'verified_at' => 'immutable_datetime'];
    }
}
