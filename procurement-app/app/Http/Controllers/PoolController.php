<?php

namespace App\Http\Controllers;

use App\Procurement\Categories;
use App\Procurement\Models\ProcurementCategory;
use App\Procurement\Models\Supplier;
use App\Procurement\Models\SupplierPool;
use App\Procurement\Models\SupplierPoolMember;
use App\Procurement\SupplierDocuments;
use App\Procurement\SupplierPools;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Dynamic supplier pools (ADR-0044 Phase 5). */
class PoolController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('pools/index', [
            'enabled' => SupplierPools::enabled(),
            'pools' => SupplierPool::query()->with('category')->withCount([
                'members as admitted' => fn ($q) => $q->where('status', 'admitted'),
                'members as waiting' => fn ($q) => $q->where('status', 'applied'),
            ])->orderBy('name')->get()->map(fn (SupplierPool $p) => [
                'id' => $p->id, 'name' => $p->name, 'category' => $p->category?->path(), 'status' => $p->status,
                'validUntil' => self::date($p->valid_until), 'admitted' => $p->getAttribute('admitted'), 'waiting' => $p->getAttribute('waiting'),
            ])->all(),
            ...$this->options(),
            'canManage' => Gate::allows('procurement.suppliers.manage'),
        ]);
    }

    public function show(SupplierPool $pool): Response
    {
        return Inertia::render('pools/show', [
            'enabled' => SupplierPools::enabled(),
            'pool' => [
                ...$pool->only(['id', 'name', 'category_id', 'description', 'admission_criteria', 'status']),
                'required_document_types' => $pool->required_document_types ?? [], 'valid_until' => self::date($pool->valid_until),
                'category' => $pool->category?->path(),
            ],
            'members' => $pool->members()->with('supplier')->orderByRaw("case status when 'applied' then 0 when 'admitted' then 1 else 2 end")->get()
                ->map(fn (SupplierPoolMember $m) => [
                    'id' => $m->id, 'supplierId' => $m->supplier_id, 'supplier' => $m->supplier->name, 'status' => $m->status,
                    'qualification' => $m->supplier->qualification, 'note' => $m->application_note, 'decisionNote' => $m->decision_note,
                    'appliedAt' => self::date($m->applied_at), 'decidedAt' => self::date($m->decided_at),
                    'missing' => SupplierPools::missingDocuments($pool, $m->supplier),
                ])->all(),
            'suppliers' => Supplier::query()->where('status', 'active')->orderBy('name')->get(['id', 'name'])->map(fn ($s) => ['value' => $s->id, 'label' => $s->name])->all(),
            ...$this->options(),
            'canManage' => Gate::allows('procurement.suppliers.manage'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $pool = SupplierPools::save(null, $this->validated($request), $this->user());

        return redirect()->route('pools.show', $pool)->with('success', "{$pool->name} created.");
    }

    public function update(Request $request, SupplierPool $pool): RedirectResponse
    {
        SupplierPools::save($pool, $this->validated($request), $this->user());

        return back()->with('success', 'Saved.');
    }

    /** Staff apply on a supplier's behalf (a supplier without portal access). */
    public function addMember(Request $request, SupplierPool $pool): RedirectResponse
    {
        $data = $request->validate(['supplier_id' => ['required', 'uuid'], 'note' => ['nullable', 'string', 'max:2000']]);
        SupplierPools::apply($pool, Supplier::query()->whereKey($data['supplier_id'])->firstOrFail(), $data['note'] ?? null, $this->user());

        return back()->with('success', 'Application recorded; decide it below.');
    }

    public function decide(Request $request, SupplierPool $pool, string $member): RedirectResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:admitted,rejected,suspended'], 'note' => ['nullable', 'string', 'max:2000']]);
        SupplierPools::decide($pool->members()->findOrFail($member), $data['decision'], $data['note'] ?? null, $this->user());

        return back()->with('success', 'Decided; the supplier is told.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'category_id' => ['nullable', 'uuid'],
            'description' => ['nullable', 'string', 'max:5000'],
            'admission_criteria' => ['required', 'string', 'max:10000'],
            'required_document_types' => ['array'],
            'required_document_types.*' => ['uuid'],
            'status' => ['required', 'in:open,closed'],
            'valid_until' => ['nullable', 'date'],
        ]);
    }

    /** @return array<string, mixed> */
    private function options(): array
    {
        return [
            'categories' => Categories::all(true)->map(fn (ProcurementCategory $c) => ['value' => $c->id, 'label' => $c->path()])->all(),
            'documentTypes' => SupplierDocuments::types(true)->map(fn ($t) => ['value' => $t->id, 'label' => $t->name])->all(),
        ];
    }
}
