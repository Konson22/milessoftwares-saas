<?php

namespace App\Http\Controllers;

use App\Logbook\Classification;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\Models\ResourceSubcategory;
use App\Logbook\ResourceCategories;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Categories and subcategories (ADR-0040 O2, brief §9–§10): the two-level
 * classification and the specification fields each level contributes.
 */
class ClassificationController extends Controller
{
    public function index(): Response
    {
        abort_unless(Classification::manages(), 403);
        $counts = LogResource::query()->where('kind', 'asset')->whereNotNull('subcategory_id')
            ->selectRaw('subcategory_id as k, count(*) as n')->groupBy('subcategory_id')->pluck('n', 'k');
        $subs = ResourceSubcategory::query()->orderBy('sort')->orderBy('name')->get()->groupBy('category_id');

        return Inertia::render('resources/classification', [
            'categories' => ResourceCategories::all(true)->map(fn (ResourceCategory $c) => [
                'id' => $c->id, 'name' => $c->name, 'code' => $c->code, 'icon' => $c->icon, 'description' => $c->description, 'active' => $c->active,
                'fields' => $c->fields ?? [],
                'subcategories' => ($subs[$c->id] ?? collect())->map(fn (ResourceSubcategory $s) => [
                    'id' => $s->id, 'name' => $s->name, 'code' => $s->code, 'description' => $s->description, 'fields' => $s->fields ?? [],
                    'maintenanceIntervalDays' => $s->maintenance_interval_days, 'active' => $s->active, 'assets' => (int) ($counts[$s->id] ?? 0),
                ])->values()->all(),
            ])->values()->all(),
        ]);
    }

    public function updateCategoryFields(Request $request, string $category): RedirectResponse
    {
        $category = Classification::saveCategoryFields(ResourceCategory::query()->findOrFail($category), $request->all(), $this->user());

        return back()->with('success', "{$category->name}: specification fields saved. Assets already registered keep theirs.");
    }

    public function storeSubcategory(Request $request): RedirectResponse
    {
        $sub = Classification::saveSubcategory(null, $request->all(), $this->user());

        return back()->with('success', "Subcategory {$sub->name} added.");
    }

    public function updateSubcategory(Request $request, string $subcategory): RedirectResponse
    {
        $sub = Classification::saveSubcategory(ResourceSubcategory::query()->findOrFail($subcategory), $request->all(), $this->user());

        return back()->with('success', "Subcategory {$sub->name} saved. Assets already registered keep their specification fields.");
    }

    public function destroySubcategory(string $subcategory): RedirectResponse
    {
        Classification::remove(ResourceSubcategory::query()->findOrFail($subcategory), $this->user());

        return back()->with('success', 'Subcategory removed.');
    }

    public function preset(): RedirectResponse
    {
        $made = Classification::applyPreset($this->user());

        return back()->with('success', $made > 0 ? "{$made} categories and subcategories added." : 'Everything in the ICT set was already there.');
    }
}
