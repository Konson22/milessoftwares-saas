<?php

namespace App\Http\Controllers;

use App\Procurement\Categories;
use App\Procurement\Models\ProcurementCategory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Procurement categories (ADR-0041 D7): the organization's own category
 * and subcategory tree, with how many suppliers serve each.
 */
class CategoryController extends Controller
{
    public function index(): Response
    {
        $suppliers = DB::table('supplier_categories')->select('category_id')->selectRaw('count(*) as n')->groupBy('category_id')->pluck('n', 'category_id');

        return Inertia::render('categories/index', [
            'categories' => Categories::all()->map(fn (ProcurementCategory $c) => [
                'id' => $c->id, 'name' => $c->name, 'path' => $c->path(), 'parentId' => $c->parent_id, 'code' => $c->code,
                'kind' => $c->kind, 'kindLabel' => ProcurementCategory::KINDS[$c->kind] ?? $c->kind, 'description' => $c->description,
                'active' => $c->active, 'needsReview' => $c->needs_review, 'suppliers' => (int) ($suppliers[$c->id] ?? 0),
                'sensitive' => (bool) $c->getAttribute('sensitive'),
            ])->all(),
            'kinds' => collect(ProcurementCategory::KINDS)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values()->all(),
            'canManage' => Gate::allows('procurement.suppliers.manage'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $category = Categories::save(null, $this->validated($request), $this->user());

        return back()->with('success', "{$category->name} added.");
    }

    public function update(Request $request, ProcurementCategory $category): RedirectResponse
    {
        Categories::save($category, $this->validated($request), $this->user());

        return back()->with('success', 'Saved.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'parent_id' => ['nullable', 'uuid'],
            'code' => ['nullable', 'string', 'max:20'],
            'kind' => ['nullable', Rule::in(array_keys(ProcurementCategory::KINDS))],
            'description' => ['nullable', 'string', 'max:2000'],
            'active' => ['boolean'],
            'sensitive' => ['boolean'],
        ]);
    }
}
