<?php

namespace App\Http\Controllers;

use App\Procurement\Categories;
use App\Procurement\Models\ProcurementCategory;
use App\Procurement\Models\Supplier;
use App\Procurement\Models\SupplierDocument;
use App\Procurement\Models\SupplierDocumentType;
use App\Procurement\SupplierDocuments;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Supplier compliance documents (ADR-0041 D8): the kinds of document asked
 * for, uploads and verification on a supplier, and what is expiring.
 */
class SupplierDocumentController extends Controller
{
    public function index(): Response
    {
        $today = CarbonImmutable::today();

        return Inertia::render('suppliers/documents', [
            'types' => SupplierDocuments::types()->map(fn (SupplierDocumentType $t) => [
                'id' => $t->id, 'name' => $t->name, 'description' => $t->description, 'required' => $t->required, 'expires' => $t->expires,
                'categoryId' => $t->category_id, 'active' => $t->active,
            ])->all(),
            'expiring' => SupplierDocuments::expiring($today)->map(fn (SupplierDocument $d) => [
                'id' => $d->id, 'supplierId' => $d->supplier_id, 'supplier' => $d->supplier->name, 'type' => $d->type->name,
                'expiresOn' => $d->expires_on?->toDateString(), 'state' => SupplierDocuments::state($d, $today), 'status' => $d->status,
            ])->all(),
            'categories' => Categories::all(true)->map(fn (ProcurementCategory $c) => ['value' => $c->id, 'label' => $c->path()])->all(),
            'expiringDays' => SupplierDocuments::EXPIRING_DAYS,
            'canManage' => Gate::allows('procurement.suppliers.manage'),
        ]);
    }

    public function storeType(Request $request): RedirectResponse
    {
        $type = SupplierDocuments::saveType(null, $this->typeInput($request), $this->user());

        return back()->with('success', "{$type->name} added.");
    }

    public function updateType(Request $request, SupplierDocumentType $type): RedirectResponse
    {
        SupplierDocuments::saveType($type, $this->typeInput($request), $this->user());

        return back()->with('success', 'Saved.');
    }

    public function standard(): RedirectResponse
    {
        $added = SupplierDocuments::adoptStandard($this->user());

        return back()->with('success', $added > 0 ? "{$added} kinds of document added. Change which are required to suit your policy." : 'You already have the standard documents.');
    }

    public function upload(Request $request, Supplier $supplier): RedirectResponse
    {
        $data = $request->validate([
            'type_id' => ['required', 'uuid'],
            'file' => ['required', 'file', 'max:20480', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx'],
            'reference' => ['nullable', 'string', 'max:120'],
            'issued_on' => ['nullable', 'date_format:Y-m-d'],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        $type = SupplierDocumentType::query()->whereKey($data['type_id'])->firstOrFail();
        $document = SupplierDocuments::upload($supplier, $type, $request->file('file'), $data, $this->user());

        return back()->with('success', "{$type->name} added (version {$document->version}). It waits for verification.");
    }

    public function verify(Request $request, SupplierDocument $document): RedirectResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:verified,rejected'], 'note' => ['nullable', 'string', 'max:2000']]);
        SupplierDocuments::verify($document, $data['decision'], $data['note'] ?? null, $this->user());

        return back()->with('success', $data['decision'] === 'verified' ? 'Document verified.' : 'Document rejected.');
    }

    /** @return array<string, mixed> */
    private function typeInput(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'required' => ['boolean'],
            'expires' => ['boolean'],
            'category_id' => ['nullable', 'uuid'],
            'active' => ['boolean'],
        ]);
    }
}
