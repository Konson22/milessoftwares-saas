<?php

namespace App\Logbook;

use App\Logbook\Models\LogResource;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\Models\ResourceSubcategory;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Two-level classification and the one specification engine (ADR-0040 O2,
 * brief §9–§10).
 *
 * - Category → subcategory → individual assets. Categories and
 *   subcategories are deactivated, never deleted once an asset uses them.
 * - A subcategory inherits its category's specification fields and adds
 *   its own; one with the same name overrides the category's. Field types
 *   and checks are AssetTemplates' (one engine for templates too).
 * - An asset keeps the definitions it was registered or reclassified with
 *   (log_resources.spec_fields), so its values stay readable when the
 *   definitions change.
 */
final class Classification
{
    public static function manages(?Member $member = null): bool
    {
        $member ??= Member::current();

        return $member->can('logbook.assets.manage') || $member->can('logbook.manage');
    }

    /** Every type name the category lists exists as one of its subcategories. */
    public static function syncTypes(ResourceCategory $category): void
    {
        foreach ((array) ($category->types ?? []) as $name) {
            self::subcategoryFor($category->id, (string) $name);
        }
    }

    /** The subcategory of this name in the category, made the first time an asset uses it. */
    public static function subcategoryFor(?string $categoryId, string $name): ?ResourceSubcategory
    {
        $name = mb_substr(trim($name), 0, 60);
        if ($categoryId === null || $name === '') {
            return null;
        }

        return ResourceSubcategory::query()->where('category_id', $categoryId)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->first()
            ?? ResourceSubcategory::query()->create([
                'category_id' => $categoryId, 'name' => $name,
                'sort' => (int) ResourceSubcategory::query()->where('category_id', $categoryId)->max('sort') + 10,
            ]);
    }

    /**
     * The fields an asset of this subcategory is described by: the
     * category's, then the subcategory's (same name: the subcategory wins).
     *
     * @return list<array<string, mixed>>
     */
    public static function fields(?string $categoryId, ?string $subcategoryId): array
    {
        $out = [];
        $category = $categoryId !== null ? ResourceCategory::query()->find($categoryId) : null;
        foreach ((array) ($category->fields ?? []) as $f) {
            if (is_string($f['name'] ?? null)) {
                $out[$f['name']] = [...$f, 'from' => 'category'];
            }
        }
        $sub = $subcategoryId !== null ? ResourceSubcategory::query()->find($subcategoryId) : null;
        foreach ((array) ($sub->fields ?? []) as $f) {
            if (is_string($f['name'] ?? null)) {
                $out[$f['name']] = [...$f, 'from' => 'subcategory'];
            }
        }

        return array_values($out);
    }

    /** @param  array<string, mixed>  $data  fields */
    public static function saveCategoryFields(ResourceCategory $category, array $data, User $by): ResourceCategory
    {
        abort_unless(self::manages(), 403, 'Only asset managers change classification.');
        [$fields, $errors] = AssetTemplates::fieldsInput($data['fields'] ?? []);
        $code = self::code($data['code'] ?? null);
        if ($code !== null && ResourceCategory::query()->where('code', $code)->whereKeyNot($category->id)->exists()) {
            $errors['code'] = 'Another category has this code.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $before = ['fields' => $category->fields, 'code' => $category->code, 'icon' => $category->icon];
        $category->forceFill([
            'fields' => $fields === [] ? null : $fields, 'code' => $code,
            'icon' => is_string($data['icon'] ?? null) && trim($data['icon']) !== '' ? mb_substr(trim($data['icon']), 0, 32) : null,
        ])->save();
        AuditTrail::record('resource_category.fields_changed', $category, $by, ['before' => $before, 'after' => $category->only(['fields', 'code', 'icon'])]);

        return $category;
    }

    /** @param  array<string, mixed>  $data  category_id, name, code, description, fields, maintenance_interval_days, active */
    public static function saveSubcategory(?ResourceSubcategory $sub, array $data, User $by): ResourceSubcategory
    {
        abort_unless(self::manages(), 403, 'Only asset managers change classification.');
        $errors = [];
        $categoryId = $sub->category_id ?? ($data['category_id'] ?? null);
        $category = is_string($categoryId) ? ResourceCategory::query()->whereKey($categoryId)->first() : null;
        if ($category === null) {
            $errors['category_id'] = 'Choose the category.';
        }
        $name = is_string($data['name'] ?? null) ? mb_substr(trim($data['name']), 0, 60) : '';
        if ($name === '') {
            $errors['name'] = 'Name the subcategory.';
        } elseif ($category !== null && ResourceSubcategory::query()->where('category_id', $category->id)->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->when($sub !== null, fn ($q) => $q->whereKeyNot($sub->id))->exists()) {
            $errors['name'] = 'This category already has a subcategory of that name.';
        }
        [$fields, $fieldErrors] = AssetTemplates::fieldsInput($data['fields'] ?? []);
        $interval = isset($data['maintenance_interval_days']) && $data['maintenance_interval_days'] !== ''
            ? filter_var($data['maintenance_interval_days'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3650]]) : null;
        if ($interval === false) {
            $errors['maintenance_interval_days'] = 'Between 1 and 3650 days.';
        }
        $errors = [...$errors, ...$fieldErrors];
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        /** @var ResourceCategory $category */
        $active = filter_var($data['active'] ?? true, FILTER_VALIDATE_BOOL);
        $values = [
            'category_id' => $category->id, 'name' => $name, 'code' => self::code($data['code'] ?? null),
            'description' => is_string($data['description'] ?? null) && trim($data['description']) !== '' ? mb_substr(trim($data['description']), 0, 500) : null,
            'fields' => $fields === [] ? null : $fields, 'maintenance_interval_days' => $interval, 'active' => $active,
        ];

        return DB::transaction(function () use ($sub, $values, $by) {
            $before = $sub?->only(array_keys($values));
            if ($sub === null) {
                $sub = ResourceSubcategory::query()->create([...$values, 'sort' => (int) ResourceSubcategory::query()->where('category_id', $values['category_id'])->max('sort') + 10]);
            } else {
                $previous = $sub->name;
                $sub->forceFill($values)->save();
                if ($previous !== $values['name']) {
                    // The free-text type and the category's type list follow the subcategory's name.
                    LogResource::query()->where('subcategory_id', $sub->id)->update(['type' => $values['name']]);
                    self::renameType($sub->category()->firstOrFail(), $previous, $values['name']);
                }
            }
            AuditTrail::record($before === null ? 'resource_subcategory.created' : 'resource_subcategory.updated', $sub->category()->firstOrFail(), $by, [
                'subcategory' => $sub->name, 'before' => $before, 'after' => $values,
            ]);

            return $sub;
        });
    }

    /** Removes an unused subcategory; one an asset uses is deactivated instead (brief §9). */
    public static function remove(ResourceSubcategory $sub, User $by): void
    {
        abort_unless(self::manages(), 403, 'Only asset managers change classification.');
        if (LogResource::query()->where('subcategory_id', $sub->id)->exists()) {
            throw ValidationException::withMessages(['subcategory' => 'Assets use this subcategory: deactivate it instead.']);
        }
        $category = $sub->category()->firstOrFail();
        AuditTrail::record('resource_subcategory.removed', $category, $by, ['subcategory' => $sub->name]);
        $sub->delete();
        self::renameType($category, $sub->name, null);
    }

    /**
     * The brief's example ICT set (§9), added once on request: categories
     * and subcategories with their specification fields. Existing ones of
     * the same name are left as they are.
     */
    public static function applyPreset(User $by): int
    {
        abort_unless(self::manages(), 403, 'Only asset managers change classification.');
        $f = fn (string $label, string $type = 'text', array $extra = []) => ['name' => Fields::nameFor($label), 'label' => $label, 'type' => $type, ...$extra];
        $set = [
            'ICT Equipment' => ['ICT', [], [
                'Laptops' => [$f('Processor', 'text', ['required' => true]), $f('RAM', 'integer', ['unit' => 'GB', 'required' => true]), $f('Storage capacity', 'integer', ['unit' => 'GB', 'required' => true]),
                    $f('Storage type', 'dropdown', ['choices' => ['SSD', 'HDD', 'eMMC'], 'required' => true]), $f('Operating system'), $f('Screen size', 'decimal', ['unit' => 'in']), $f('MAC address')],
                'Desktops' => [$f('Processor'), $f('RAM', 'integer', ['unit' => 'GB']), $f('Storage capacity', 'integer', ['unit' => 'GB']), $f('Operating system')],
                'Servers' => [$f('Processor'), $f('RAM', 'integer', ['unit' => 'GB']), $f('Storage capacity', 'integer', ['unit' => 'GB']), $f('Management IP address')],
                'Tablets' => [$f('Storage capacity', 'integer', ['unit' => 'GB']), $f('Operating system'), $f('IMEI')],
                'Monitors' => [$f('Screen size', 'decimal', ['unit' => 'in']), $f('Resolution')],
            ]],
            'Network Equipment' => ['NET', [$f('MAC address'), $f('Management IP address'), $f('Firmware version')], [
                'Routers' => [], 'Switches' => [$f('Number of ports', 'integer', ['required' => true]), $f('Port speed', 'dropdown', ['choices' => ['100 Mbps', '1 Gbps', '2.5 Gbps', '10 Gbps']]), $f('PoE capability', 'boolean')],
                'Access Points' => [], 'Firewalls' => [],
            ]],
            'Printing Equipment' => ['PRT', [], ['Printers' => [], 'Scanners' => [], 'Photocopiers' => []]],
            'Office Furniture' => ['FUR', [$f('Material'), $f('Dimensions'), $f('Color'), $f('Manufacturer'), $f('Model')], ['Chairs' => [], 'Tables' => [], 'Desks' => [], 'Cabinets' => [], 'Shelves' => []]],
            'Cooling Equipment' => ['COOL', [], [
                'Air Conditioners' => [$f('Cooling capacity', 'integer', ['unit' => 'BTU', 'required' => true]), $f('Power rating', 'decimal', ['unit' => 'W']), $f('Refrigerant type'),
                    $f('Installation date', 'date'), $f('Maintenance interval', 'integer', ['unit' => 'days'])],
                'Refrigerators' => [], 'Fans' => [],
            ]],
            'Electrical Equipment' => ['ELEC', [], ['UPS' => [$f('Power rating', 'decimal', ['unit' => 'VA', 'required' => true]), $f('Battery capacity', 'decimal', ['unit' => 'Ah'])], 'Inverters' => [], 'Stabilizers' => []]],
            'Communication Equipment' => ['COMM', [], ['Mobile Phones' => [$f('IMEI'), $f('Phone number')], 'Radios' => [$f('Call sign')], 'Satellite Phones' => [$f('IMEI')]]],
            'Power Equipment' => ['PWR', [], [
                'Generators' => [$f('Power capacity', 'decimal', ['unit' => 'kVA', 'required' => true]), $f('Fuel type', 'dropdown', ['choices' => ['Diesel', 'Petrol', 'Gas']]), $f('Engine model'),
                    $f('Running hours', 'decimal', ['unit' => 'h']), $f('Installation date', 'date'), $f('Maintenance interval', 'integer', ['unit' => 'days'])],
                'Solar Panels' => [$f('Capacity', 'decimal', ['unit' => 'kWp'])], 'Batteries' => [$f('Capacity', 'decimal', ['unit' => 'kWh'])],
            ]],
            'Security Equipment' => ['SEC', [], ['CCTV Cameras' => [], 'Access Control Devices' => []]],
            'Vehicles' => ['VEH', [], ['Cars' => [], 'Motorcycles' => [], 'Trucks' => []]],
            'Other Equipment' => ['OTH', [], []],
        ];
        $made = 0;
        DB::transaction(function () use ($set, &$made, $by) {
            foreach ($set as $categoryName => [$code, $fields, $subs]) {
                $category = ResourceCategory::query()->whereRaw('lower(name) = ?', [mb_strtolower($categoryName)])->first();
                if ($category === null) {
                    $category = ResourceCategory::query()->create([
                        'name' => $categoryName, 'code' => ResourceCategory::query()->where('code', $code)->exists() ? null : $code,
                        'fields' => $fields === [] ? null : $fields, 'types' => array_keys($subs), 'active' => true,
                        'sort' => (int) ResourceCategory::query()->max('sort') + 10,
                    ]);
                    $made++;
                }
                foreach ($subs as $name => $subFields) {
                    $existing = ResourceSubcategory::query()->where('category_id', $category->id)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->first();
                    if ($existing === null) {
                        ResourceSubcategory::query()->create(['category_id' => $category->id, 'name' => $name, 'fields' => $subFields === [] ? null : $subFields,
                            'sort' => (int) ResourceSubcategory::query()->where('category_id', $category->id)->max('sort') + 10]);
                        $made++;
                    } elseif (($existing->fields ?? []) === [] && $subFields !== []) {
                        // One without fields (made from a type name) takes the preset's; any of its own stay.
                        $existing->forceFill(['fields' => $subFields])->save();
                    }
                }
            }
            AuditTrail::record('resource_category.preset_applied', ResourceCategory::query()->orderBy('sort')->firstOrFail(), $by, ['preset' => 'ict', 'added' => $made]);
        });

        return $made;
    }

    /** The category's type list follows a renamed or removed subcategory (without re-syncing). */
    private static function renameType(ResourceCategory $category, string $from, ?string $to): void
    {
        $types = [];
        foreach ((array) ($category->types ?? []) as $t) {
            if (mb_strtolower((string) $t) === mb_strtolower($from)) {
                if ($to !== null) {
                    $types[] = $to;
                }
            } else {
                $types[] = $t;
            }
        }
        $category->forceFill(['types' => array_values(array_unique($types))])->saveQuietly();
    }

    private static function code(mixed $value): ?string
    {
        $code = is_string($value) ? strtoupper(trim($value)) : '';

        return $code !== '' ? mb_substr($code, 0, 20) : null;
    }
}
