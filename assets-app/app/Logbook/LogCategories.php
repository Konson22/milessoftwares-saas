<?php

namespace App\Logbook;

use App\Logbook\Models\LogCategory;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Logbook categories (ADR-0037 A2, brief §6): data, not modules. Every
 * workspace starts with the brief's list and adds its own; a category is
 * renamed or hidden, never deleted, so logbooks and sheets keep theirs.
 */
final class LogCategories
{
    public const STARTERS = [
        'general' => 'General operations', 'vehicle' => 'Vehicle operations', 'generator' => 'Generator operations',
        'equipment' => 'Equipment monitoring', 'inspection' => 'Asset inspections', 'security' => 'Security operations',
        'warehouse' => 'Warehouse operations', 'cold_storage' => 'Cold storage', 'facility' => 'Facility management',
        'cleaning' => 'Cleaning and housekeeping', 'ict' => 'ICT operations', 'medical' => 'Medical equipment',
        'water' => 'Water operations', 'maintenance' => 'Maintenance', 'rental' => 'Rental and hire',
        'department' => 'Departmental activities',
    ];

    /** Adds the starter categories the workspace does not have yet (by key or name). */
    public static function ensure(): void
    {
        $have = LogCategory::query()->get(['key', 'name']);
        $keys = $have->pluck('key')->filter()->all();
        $names = $have->pluck('name')->map(fn ($n) => mb_strtolower((string) $n))->all();
        $sort = 0;
        foreach (self::STARTERS as $key => $name) {
            $sort += 10;
            if (in_array($key, $keys, true) || in_array(mb_strtolower($name), $names, true)) {
                continue;
            }
            LogCategory::query()->create(['key' => $key, 'name' => $name, 'sort' => $sort]);
        }
    }

    /** @return list<array{value: string, label: string}> active categories for a select */
    public static function options(): array
    {
        self::ensure();

        return array_values(LogCategory::query()->where('active', true)->orderBy('sort')->orderBy('name')->get(['id', 'name'])
            ->map(fn (LogCategory $c) => ['value' => $c->id, 'label' => $c->name])->all());
    }

    /** @return array<string, string> id => name, hidden ones included (for labels) */
    public static function names(): array
    {
        return LogCategory::query()->pluck('name', 'id')->map(fn ($n) => (string) $n)->all();
    }

    /** @param  array<string, mixed>  $data  name, description, active */
    public static function save(?LogCategory $category, array $data, User $by): LogCategory
    {
        abort_unless(Access::manages(), 403, 'Only Logsheet managers keep categories.');
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 80) {
            throw ValidationException::withMessages(['name' => 'Give the category a name (up to 80 characters).']);
        }
        $taken = LogCategory::query()->whereRaw('lower(name) = ?', [mb_strtolower($name)])->when($category !== null, fn ($q) => $q->whereKeyNot($category->id))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['name' => 'Another category has this name.']);
        }

        return DB::transaction(function () use ($category, $data, $name, $by) {
            $category ??= new LogCategory(['sort' => (int) LogCategory::query()->max('sort') + 10]);
            $before = $category->exists ? $category->only(['name', 'description', 'active']) : null;
            $description = trim((string) ($data['description'] ?? ''));
            $category->fill([
                'name' => $name, 'description' => $description !== '' ? mb_substr($description, 0, 300) : null,
                'active' => array_key_exists('active', $data) ? (bool) $data['active'] : ($category->active ?? true),
            ])->save();
            AuditTrail::record($before === null ? 'category.created' : 'category.updated', $category, $by,
                $before === null ? ['name' => $name] : ['from' => $before, 'to' => $category->only(['name', 'description', 'active'])]);

            return $category;
        });
    }
}
