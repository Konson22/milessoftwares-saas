<?php

namespace App\Procurement;

use App\Models\User;
use App\Procurement\Models\ProcurementCategory;
use App\Procurement\Models\Supplier;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Procurement categories (ADR-0041 D7): each organization's own tree of
 * categories and subcategories, what suppliers serve and what events buy.
 * Categories are deactivated, never deleted once used.
 */
final class Categories
{
    public static function key(string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/', ' ', $name)));
    }

    /**
     * Every category, parents first, with its path.
     *
     * @return Collection<int, ProcurementCategory>
     */
    public static function all(bool $activeOnly = false): Collection
    {
        return ProcurementCategory::query()->with('parent')->when($activeOnly, fn ($q) => $q->where('active', true))
            ->orderBy('sort')->orderBy('name')->get()
            ->sortBy(fn (ProcurementCategory $c) => mb_strtolower($c->path()))->values();
    }

    /** @param  array<string, mixed>  $data  name, parent_id, code, kind, description, active */
    public static function save(?ProcurementCategory $category, array $data, User $by): ProcurementCategory
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Name the category.']);
        }
        $parentId = is_string($data['parent_id'] ?? null) && $data['parent_id'] !== '' ? $data['parent_id'] : null;
        $parent = $parentId !== null ? ProcurementCategory::query()->find($parentId) : null;
        if ($parentId !== null && ($parent === null || $parent->parent_id !== null || $parent->id === $category?->id)) {
            throw ValidationException::withMessages(['parent_id' => 'Choose a top-level category (two levels: category and subcategory).']);
        }
        $kind = is_string($data['kind'] ?? null) && array_key_exists($data['kind'], ProcurementCategory::KINDS) ? $data['kind'] : ($parent->kind ?? 'goods');
        $key = self::key($name);
        $clash = ProcurementCategory::query()->where('parent_key', $parent->id ?? '')->where('name_key', $key)
            ->when($category !== null, fn ($q) => $q->whereKeyNot($category->id))->exists();
        if ($clash) {
            throw ValidationException::withMessages(['name' => 'There is already a category of this name here.']);
        }

        return DB::transaction(function () use ($category, $data, $by, $name, $key, $parent, $kind) {
            $model = $category ?? new ProcurementCategory;
            $before = $category?->only(['name', 'parent_id', 'kind', 'active']);
            $model->fill([
                'name' => mb_substr($name, 0, 120), 'name_key' => mb_substr($key, 0, 120), 'parent_id' => $parent?->id, 'parent_key' => $parent->id ?? '',
                'code' => is_string($data['code'] ?? null) && trim($data['code']) !== '' ? strtoupper(mb_substr(trim($data['code']), 0, 20)) : null,
                'kind' => $kind, 'description' => is_string($data['description'] ?? null) && trim($data['description']) !== '' ? trim($data['description']) : null,
                'active' => filter_var($data['active'] ?? true, FILTER_VALIDATE_BOOL), 'needs_review' => false,
                // ADR-0044: quality-critical (medicines, devices…): never bought or auctioned on price alone.
                'sensitive' => filter_var($data['sensitive'] ?? $model->getAttribute('sensitive') ?? false, FILTER_VALIDATE_BOOL),
            ]);
            if (! $model->exists) {
                $model->sort = (int) ProcurementCategory::query()->max('sort') + 10;
            }
            $model->save();
            AuditTrail::record($category === null ? 'category.created' : 'category.updated', $model, $by, ['before' => $before, 'name' => $model->name]);

            return $model;
        });
    }

    /**
     * The supplier serves these categories, given by id or by name. A name
     * no category has becomes a new top-level category flagged for review,
     * so nothing typed is lost. The legacy text column follows.
     *
     * @param  array<int, string>  $values
     */
    public static function syncSupplier(Supplier $supplier, array $values): void
    {
        $ids = [];
        foreach ($values as $value) {
            $value = trim($value);
            if ($value === '') {
                continue;
            }
            $category = Str::isUuid($value) ? ProcurementCategory::query()->find($value) : null;
            $category ??= ProcurementCategory::query()->where('name_key', self::key($value))->orderBy('parent_key')->first();
            $category ??= ProcurementCategory::query()->create([
                'name' => mb_substr($value, 0, 120), 'name_key' => mb_substr(self::key($value), 0, 120), 'parent_key' => '',
                'kind' => 'goods', 'needs_review' => true, 'sort' => (int) ProcurementCategory::query()->max('sort') + 10,
            ]);
            $ids[$category->id] = $category->name;
        }
        DB::table('supplier_categories')->where('organization_id', $supplier->organization_id)->where('supplier_id', $supplier->id)
            ->whereNotIn('category_id', array_keys($ids))->delete();
        foreach (array_keys($ids) as $id) {
            DB::table('supplier_categories')->insertOrIgnore([
                'id' => (string) Str::uuid7(), 'organization_id' => $supplier->organization_id, 'supplier_id' => $supplier->id, 'category_id' => $id, 'created_at' => now(),
            ]);
        }
        $supplier->forceFill(['categories' => array_values($ids) ?: null])->saveQuietly();
    }

    /** ADR-0044: the category, or the category it belongs to, is marked sensitive. */
    public static function sensitive(?string $categoryId): bool
    {
        if ($categoryId === null) {
            return false;
        }
        $category = ProcurementCategory::query()->with('parent')->find($categoryId);

        return $category !== null && ((bool) $category->getAttribute('sensitive') || (bool) $category->parent?->getAttribute('sensitive'));
    }

    /** @return array<int, string> category ids the supplier serves */
    public static function ofSupplier(string $supplierId): array
    {
        return DB::table('supplier_categories')->where('supplier_id', $supplierId)
            ->whereIn('category_id', ProcurementCategory::query()->select('id'))->pluck('category_id')->map(fn ($id) => (string) $id)->all();
    }

    /**
     * Suppliers serving this category or one of its subcategories (a parent covers its children).
     *
     * @return array<int, string>
     */
    public static function suppliersFor(string $categoryId): array
    {
        $ids = ProcurementCategory::query()->where(fn ($q) => $q->whereKey($categoryId)->orWhere('parent_id', $categoryId))->pluck('id');

        return DB::table('supplier_categories')->whereIn('category_id', $ids)->whereIn('supplier_id', Supplier::query()->select('id'))
            ->distinct()->pluck('supplier_id')->map(fn ($id) => (string) $id)->all();
    }
}
