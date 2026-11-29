<?php

namespace App\Logbook;

use App\Logbook\Models\Logbook;
use App\Logbook\Models\LogCategory;
use App\Logbook\Models\LogSheet;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Template packages (ADR-0037 A8): one step installs a logbook with its
 * category, log sheets copied from the starters (published, or left as
 * drafts), a schedule for each scheduled sheet and its assignments. All of
 * it is ordinary configuration afterwards: change, add or archive any
 * part. Codes already taken in the workspace move on to the next free one
 * (TMP, TMP2…). Normal ranges and thresholds are left to the
 * organization, as the starters do.
 *
 * Assignments: sheets about an asset go to its custodians (or operators
 * where people run it), so expected entries reach whoever holds the
 * asset; with a department chosen, every sheet is also assigned to it.
 */
final class Packages
{
    /**
     * @return array<string, array{name: string, description: string, icon: string, category: string, sheets: list<array{starter: string, schedule?: array<string, mixed>, assign?: string}>}>
     */
    public static function all(): array
    {
        $daily = fn (array $times) => ['frequency' => 'daily', 'times' => $times, 'late_minutes' => 120];
        $weekly = fn (array $days, string $opens, string $due) => ['frequency' => 'weekly', 'weekdays' => $days, 'times' => [['opens' => $opens, 'due' => $due]], 'late_minutes' => 240];

        return [
            'vehicle' => [
                'name' => 'Vehicle operations', 'icon' => 'truck', 'category' => 'vehicle',
                'description' => 'Trips with odometer and fuel, a weekly vehicle inspection, servicing and incidents.',
                'sheets' => [
                    ['starter' => 'vehicle_movement', 'assign' => 'operator'],
                    ['starter' => 'equipment_inspection', 'schedule' => $weekly([1], '07:00', '10:00'), 'assign' => 'custodian'],
                    ['starter' => 'equipment_maintenance', 'assign' => 'custodian'],
                    ['starter' => 'incident_report'],
                ],
            ],
            'generator' => [
                'name' => 'Generator operations', 'icon' => 'zap', 'category' => 'generator',
                'description' => 'Each run with hour meter and fuel, a weekly inspection and servicing.',
                'sheets' => [
                    ['starter' => 'generator_operation', 'assign' => 'operator'],
                    ['starter' => 'equipment_inspection', 'schedule' => $weekly([1], '07:00', '10:00'), 'assign' => 'custodian'],
                    ['starter' => 'equipment_maintenance', 'assign' => 'custodian'],
                ],
            ],
            'cold_storage' => [
                'name' => 'Cold storage', 'icon' => 'server', 'category' => 'cold_storage',
                'description' => 'Temperature readings twice a day for each cold room, fridge or freezer, and repairs. Set each unit\'s thresholds after installing.',
                'sheets' => [
                    ['starter' => 'temperature_monitoring', 'schedule' => [...$daily([['opens' => '07:30', 'due' => '08:30'], ['opens' => '15:30', 'due' => '16:30']]), 'responsibility' => 'asset'], 'assign' => 'custodian'],
                    ['starter' => 'equipment_maintenance', 'assign' => 'custodian'],
                ],
            ],
            'security' => [
                'name' => 'Security operations', 'icon' => 'shield', 'category' => 'security',
                'description' => 'Patrols every four hours, the visitor log and incidents.',
                'sheets' => [
                    ['starter' => 'security_patrol', 'schedule' => ['frequency' => 'hourly', 'interval' => 4, 'times' => [['opens' => '06:00', 'due' => '07:00']], 'late_minutes' => 60]],
                    ['starter' => 'visitor_log'],
                    ['starter' => 'incident_report'],
                ],
            ],
            'rental' => [
                'name' => 'Rental and hire', 'icon' => 'clipboard', 'category' => 'rental',
                'description' => 'Condition checks at handover and return, started from the rental, and damage incidents.',
                'sheets' => [
                    ['starter' => 'rental_condition_check'],
                    ['starter' => 'incident_report'],
                ],
            ],
            'ict' => [
                'name' => 'ICT operations', 'icon' => 'server', 'category' => 'ict',
                'description' => 'Repairs and upgrades of IT equipment, and a monthly inspection.',
                'sheets' => [
                    ['starter' => 'it_maintenance', 'assign' => 'custodian'],
                    ['starter' => 'equipment_inspection', 'schedule' => ['frequency' => 'monthly', 'day_of_month' => 1, 'times' => [['opens' => '08:00', 'due' => '17:00']], 'late_minutes' => 1440], 'assign' => 'custodian'],
                ],
            ],
            'facilities' => [
                'name' => 'Facility management', 'icon' => 'building', 'category' => 'facility',
                'description' => 'Water pumps, weekly inspections of building equipment, repairs and incidents.',
                'sheets' => [
                    ['starter' => 'water_pump_operation', 'assign' => 'operator'],
                    ['starter' => 'equipment_inspection', 'schedule' => $weekly([1, 4], '08:00', '12:00'), 'assign' => 'custodian'],
                    ['starter' => 'equipment_maintenance', 'assign' => 'custodian'],
                    ['starter' => 'incident_report'],
                ],
            ],
            'general' => [
                'name' => 'General operations', 'icon' => 'book', 'category' => 'general',
                'description' => 'A daily activity log and incidents.',
                'sheets' => [
                    ['starter' => 'daily_activity'],
                    ['starter' => 'incident_report'],
                ],
            ],
        ];
    }

    /**
     * Installs a package as a new logbook.
     *
     * @param  array<string, mixed>  $data  name, department_id, restricted, publish
     * @return array{logbook: Logbook, sheets: list<LogSheet>, drafts: list<string>}
     */
    public static function install(string $key, array $data, User $by): array
    {
        $package = self::all()[$key] ?? throw ValidationException::withMessages(['package' => 'Choose one of the packages.']);
        $starters = StarterTemplates::all();
        $name = is_string($data['name'] ?? null) && trim($data['name']) !== '' ? mb_substr(trim($data['name']), 0, 120) : $package['name'];
        $department = is_string($data['department_id'] ?? null) && $data['department_id'] !== '' ? $data['department_id'] : null;
        $publish = (bool) ($data['publish'] ?? true);

        return DB::transaction(function () use ($key, $package, $starters, $name, $department, $publish, $data, $by) {
            LogCategories::ensure();
            $category = LogCategory::query()->where('key', $package['category'])->value('id');
            $logbook = Logbooks::create([
                'name' => $name, 'description' => $package['description'], 'icon' => $package['icon'],
                'restricted' => (bool) ($data['restricted'] ?? false), 'department_id' => $department, 'category_id' => $category,
            ], $by);
            $sheets = [];
            $drafts = [];
            foreach ($package['sheets'] as $item) {
                $starter = $starters[$item['starter']];
                $sheet = Sheets::create($logbook, [
                    'name' => $starter['name'], 'code' => self::freeCode($starter['code']),
                    'description' => $starter['description'], 'review_required' => $starter['review_required'],
                ], $starter['fields'], $by, "package {$key}: starter {$item['starter']}");
                if (isset($starter['recording']) || isset($starter['location'])) {
                    Sheets::saveDraft($sheet, $starter['fields'], $by, $starter['location'] ?? null, isset($starter['location']), $starter['recording'] ?? null, isset($starter['recording']));
                }
                $sheets[] = $sheet;
                if (! $publish) {
                    $drafts[] = $sheet->code;

                    continue;
                }
                Sheets::publish($sheet, $by);
                $sheet->refresh();
                if (isset($item['schedule'])) {
                    Schedules::save($sheet, null, [
                        'timezone' => Workspace::current()->timezone ?? 'UTC', 'starts_on' => Assignments::today(),
                        'completion' => 'submitted', 'reminders' => ['due', 'after:0'], ...$item['schedule'],
                    ], $by);
                }
                if (isset($item['assign']) && Recording::subjectField($sheet->publishedVersion) !== null) {
                    SheetAssignments::add($sheet, ['target_type' => $item['assign'], 'note' => 'From the '.$package['name'].' package'], $by);
                }
                if ($department !== null) {
                    SheetAssignments::add($sheet, ['target_type' => 'department', 'target_id' => $department, 'note' => 'From the '.$package['name'].' package'], $by);
                }
            }
            AuditTrail::record('logbook.package_installed', $logbook, $by, ['package' => $key, 'sheets' => array_map(fn (LogSheet $s) => $s->code, $sheets), 'published' => $publish]);

            return ['logbook' => $logbook, 'sheets' => $sheets, 'drafts' => $drafts];
        });
    }

    /** The starter's code, or the next free one (TMP, TMP2, TMP3…). */
    private static function freeCode(string $code): string
    {
        $taken = LogSheet::query()->where('code', 'like', $code.'%')->pluck('code')->all();
        if (! in_array($code, $taken, true)) {
            return $code;
        }
        for ($n = 2; in_array($code.$n, $taken, true); $n++);

        return $code.$n;
    }
}
