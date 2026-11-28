<?php

namespace App\Logbook;

use App\Logbook\Models\LogResource;
use App\Logbook\Models\Maintenance;
use App\Logbook\Models\MaintenancePlan;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Preventive maintenance plans (ADR-0034 decision 6, §16): every so many
 * days and/or so much usage (odometer km, hour-meter hours). The cycle
 * comes due a few days (or a little usage) early; the first limit reached
 * wins. Each cycle opens one approved preventive record, and the next
 * cycle starts only when that record is verified.
 */
final class MaintenancePlans
{
    public const MEASURES = ['odometer' => 'km on the odometer', 'hour_meter' => 'hours on the hour meter'];

    public static function manages(?Member $member = null): bool
    {
        $member ??= Member::current();

        return MaintenanceWork::approves($member) || $member->can('logbook.assets.manage');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function save(LogResource $resource, array $data, User $by, ?MaintenancePlan $plan = null): MaintenancePlan
    {
        abort_unless(self::manages(), 403, 'Only maintenance approvers and asset managers plan maintenance.');
        $errors = [];
        $title = is_string($data['title'] ?? null) ? trim($data['title']) : '';
        if ($title === '' || mb_strlen($title) > 160) {
            $errors['title'] = 'Name the service, in up to 160 characters.';
        }
        $days = self::int($data['interval_days'] ?? null);
        $usage = self::decimal($data['interval_usage'] ?? null);
        $measure = is_string($data['usage_measure'] ?? null) && $data['usage_measure'] !== '' ? $data['usage_measure'] : null;
        if ($days === null && $usage === null) {
            $errors['interval_days'] = 'Give an interval in days, in usage, or both.';
        }
        if ($days !== null && ($days < 1 || $days > 3660)) {
            $errors['interval_days'] = 'Between 1 and 3660 days.';
        }
        if ($usage !== null && ($usage <= 0 || ! array_key_exists((string) $measure, self::MEASURES))) {
            $errors['usage_measure'] = 'Choose the odometer or the hour meter, with an interval above 0.';
        }
        $leadDays = self::int($data['lead_days'] ?? null) ?? 7;
        if ($leadDays < 0 || $leadDays > 365) {
            $errors['lead_days'] = 'Between 0 and 365 days.';
        }
        $leadUsage = self::decimal($data['lead_usage'] ?? null);
        $priority = $data['priority'] ?? 'normal';
        if (! array_key_exists((string) $priority, Maintenance::PRIORITIES)) {
            $errors['priority'] = 'Choose a priority.';
        }
        $lastOn = is_string($data['last_done_on'] ?? null) && $data['last_done_on'] !== '' ? CarbonImmutable::parse($data['last_done_on'])->toDateString() : null;
        $lastReading = self::decimal($data['last_done_reading'] ?? null);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        // Usage counts from the meter as it reads now when no last service reading is given.
        if ($usage !== null && $lastReading === null && $plan?->last_done_reading === null) {
            $lastReading = Fuel::currentReading($resource->id, (string) $measure);
        }

        return DB::transaction(function () use ($resource, $data, $by, $plan, $title, $days, $usage, $measure, $leadDays, $leadUsage, $priority, $lastOn, $lastReading) {
            $values = [
                'title' => $title,
                'description' => is_string($data['description'] ?? null) && trim($data['description']) !== '' ? mb_substr(trim($data['description']), 0, 5000) : null,
                'interval_days' => $days,
                'interval_usage' => $usage,
                'usage_measure' => $usage !== null ? $measure : null,
                'lead_days' => $leadDays,
                'lead_usage' => $usage !== null ? $leadUsage : null,
                'priority' => $priority,
                'take_out_of_service' => (bool) ($data['take_out_of_service'] ?? false),
                'active' => (bool) ($data['active'] ?? true),
            ];
            if ($lastOn !== null || $plan === null) {
                $values['last_done_on'] = $lastOn ?? CarbonImmutable::today()->toDateString();
            }
            if ($lastReading !== null) {
                $values['last_done_reading'] = $lastReading;
            }
            if ($plan === null) {
                $plan = MaintenancePlan::query()->create([...$values, 'resource_id' => $resource->id, 'created_by' => $by->id]);
                AuditTrail::record('resource.maintenance_plan', $resource, $by, ['plan' => $title, 'action' => 'added', 'every' => self::every($plan)]);
            } else {
                $plan->fill($values)->save();
                AuditTrail::record('resource.maintenance_plan', $resource, $by, ['plan' => $title, 'action' => $plan->active ? 'changed' : 'paused', 'every' => self::every($plan)]);
            }

            return $plan;
        });
    }

    /**
     * When the plan's current cycle is due: the date, the usage reading,
     * and what the meter reads now.
     *
     * @return array{dueOn: string|null, dueReading: float|null, reading: float|null, due: bool, why: string|null, cycle: string}
     */
    public static function status(MaintenancePlan $plan, ?CarbonImmutable $today = null): array
    {
        $today = ($today ?? CarbonImmutable::today())->startOfDay();
        $dueOn = $plan->interval_days !== null ? ($plan->last_done_on ?? $plan->created_at ?? $today)->startOfDay()->addDays($plan->interval_days) : null;
        $reading = $plan->usage_measure !== null ? Fuel::currentReading($plan->resource_id, $plan->usage_measure) : null;
        $dueReading = $plan->interval_usage !== null && $plan->last_done_reading !== null ? (float) $plan->last_done_reading + (float) $plan->interval_usage : null;

        $why = null;
        if ($dueOn !== null && $today->gte($dueOn->subDays($plan->lead_days))) {
            $why = 'Due by date: '.$dueOn->toDateString().'.';
        }
        if ($why === null && $dueReading !== null && $reading !== null && $reading >= $dueReading - (float) ($plan->lead_usage ?? 0)) {
            $why = 'Due by usage: '.self::figure($dueReading).' '.self::MEASURES[$plan->usage_measure].' (now '.self::figure($reading).').';
        }

        return [
            'dueOn' => $dueOn?->toDateString(), 'dueReading' => $dueReading, 'reading' => $reading,
            'due' => $why !== null, 'why' => $why,
            // The cycle is the last service: a new one starts when that changes.
            'cycle' => ($plan->last_done_on?->toDateString() ?? 'start').'@'.($plan->last_done_reading ?? '-'),
        ];
    }

    /**
     * Opens the preventive record of every plan that came due, once per
     * cycle; nothing while the previous record is still open.
     *
     * @return int records opened
     */
    public static function generate(?CarbonImmutable $now = null): int
    {
        $today = ($now ?? CarbonImmutable::now())->setTimezone(Workspace::current()->timezone ?? 'UTC')->startOfDay();
        $opened = 0;
        MaintenancePlan::query()->where('active', true)->whereHas('resource', fn ($q) => $q->whereNotIn('lifecycle_stage', ['disposed', 'retired', 'decommissioned']))
            ->orderBy('id')->chunkById(200, function ($plans) use ($today, &$opened) {
                foreach ($plans as $plan) {
                    if (Maintenance::query()->where('plan_id', $plan->id)->whereNotIn('status', Maintenance::ENDED)->exists()) {
                        continue;
                    }
                    $status = self::status($plan, $today);
                    if (! $status['due']) {
                        continue;
                    }
                    try {
                        $dueOn = $status['dueOn'] !== null ? CarbonImmutable::parse($status['dueOn']) : $today;
                        if (MaintenanceWork::fromPlan($plan, $status['cycle'], $dueOn, (string) $status['why']) !== null) {
                            $opened++;
                        }
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });

        return $opened;
    }

    public static function every(MaintenancePlan $plan): string
    {
        $parts = [];
        if ($plan->interval_days !== null) {
            $parts[] = $plan->interval_days.' days';
        }
        if ($plan->interval_usage !== null && $plan->usage_measure !== null) {
            $parts[] = self::figure((float) $plan->interval_usage).' '.self::MEASURES[$plan->usage_measure];
        }

        return 'Every '.implode(' or ', $parts).', whichever comes first';
    }

    private static function figure(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1, '.', ','), '0'), '.');
    }

    private static function int(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_numeric($value)) {
            throw ValidationException::withMessages(['interval_days' => 'Numbers only.']);
        }

        return (int) $value;
    }

    private static function decimal(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_numeric($value)) {
            throw ValidationException::withMessages(['interval_usage' => 'Numbers only.']);
        }

        return round((float) $value, 1);
    }
}
