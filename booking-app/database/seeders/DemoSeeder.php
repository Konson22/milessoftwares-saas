<?php

namespace Database\Seeders;

use App\Enums\ApprovalPolicy;
use App\Enums\BlockReason;
use App\Enums\BookingStatus;
use App\Enums\HallStatus;
use App\Enums\RecurrenceFrequency;
use App\Models\Booking;
use App\Models\BookingSeries;
use App\Models\BookingStatusHistory;
use App\Models\Department;
use App\Models\Equipment;
use App\Models\Hall;
use App\Models\HallBlock;
use App\Models\Member;
use App\Models\User;
use App\Platform\SetUpWorkspace;
use App\Services\Availability;
use App\Support\Audit;
use App\Support\Clock;
use App\Support\Settings;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Miles\PlatformClient\Tenancy\CurrentTenant;
use RuntimeException;

/**
 * DEMONSTRATION DATA — ENTIRELY FICTIONAL. Its people, halls and meetings
 * do not exist. Dates are relative to today, so the dashboard and calendar
 * always have something current to show.
 *
 * Runs inside one workspace (`php artisan booking:demo-data {workspace}`),
 * never in production. The demo people are organizers and hall managers
 * only: they are not platform accounts and cannot sign in. Whoever runs the
 * demo signs in with their own workspace account (an owner, or someone
 * with a Booking role) and sees everything their role allows.
 */
class DemoSeeder extends Seeder
{
    /** @var array<string, User> */
    private array $users = [];

    /** @var array<string, Department> */
    private array $departments = [];

    private int $seq = 0;

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('Demonstration data is never seeded in production.');
        }
        if (Hall::query()->where('code', 'MCH')->exists()) {
            $this->command?->info('Demo data already present in this workspace: skipped.');

            return;
        }

        (new SetUpWorkspace)->provision(app(CurrentTenant::class)->require());
        Settings::put(['address' => 'Fictional demonstration address, Juba', 'contact_email' => 'facilities@demo.test']);

        $this->departments();
        $this->users();
        [$main, $exec] = $this->halls();
        $this->bookings($main, $exec);

        $this->command?->info('Demonstration halls, people and meetings added (fictional data).');
    }

    private function departments(): void
    {
        foreach ([
            'ADM' => 'Administration', 'OPS' => 'Operations', 'FIN' => 'Finance',
            'HR' => 'Human Resources', 'IT' => 'Information Technology', 'PRG' => 'Programs',
        ] as $code => $name) {
            $this->departments[$code] = Department::query()->firstOrCreate(['code' => $code], ['name' => $name, 'description' => "{$name} unit (demonstration)", 'is_active' => true]);
        }
    }

    private function users(): void
    {
        $people = [
            'admin' => ['Amina Deng', 'ADM', 'Administration Officer'],
            'manager' => ['Joseph Lado', 'OPS', 'Facilities and Hall Manager'],
            'staff' => ['Grace Akol', 'PRG', 'Programme Officer'],
            'finance' => ['Peter Wani', 'FIN', 'Finance Officer'],
            'hr' => ['Mary Achieng', 'HR', 'HR Associate'],
            'it' => ['Samuel Taban', 'IT', 'ICT Officer'],
            'ops' => ['Rebecca Nyandeng', 'OPS', 'Operations Assistant'],
            'lead' => ['Daniel Kenyi', 'PRG', 'Programme Lead'],
        ];

        foreach ($people as $key => [$name, $dept, $job]) {
            // Fictional people: local rows only, never platform accounts.
            $user = (new User)->forceFill(['id' => (string) Str::uuid(), 'name' => $name.' (demo)', 'email' => null]);
            $user->save();
            Member::query()->create([
                'user_id' => $user->id,
                'department_id' => $this->departments[$dept]->id,
                'job_title' => $job,
                'phone' => '+211 900 000 '.str_pad((string) (count($this->users) + 1), 3, '0', STR_PAD_LEFT),
            ]);
            $this->users[$key] = $user;
        }
    }

    /**
     * @return array{0: Hall, 1: Hall}
     */
    private function halls(): array
    {
        $eq = Equipment::query()->pluck('id', 'code');

        $main = Hall::query()->create([
            'name' => 'Main Conference Hall', 'code' => 'MCH',
            'description' => 'Ground-floor conference hall for workshops, coordination meetings and trainings. (Demonstration hall.)',
            'location' => 'Block A, ground floor', 'capacity' => 50,
            'contact_name' => 'Joseph Lado', 'contact_phone' => '+211 900 000 002', 'contact_email' => null,
            'status' => HallStatus::Active, 'approval_policy' => ApprovalPolicy::Manual,
        ]);
        $main->equipment()->sync([
            $eq['projector'] => ['quantity' => 1], $eq['sound-system'] => ['quantity' => 1], $eq['microphone'] => ['quantity' => 6],
            $eq['video-conference'] => ['quantity' => 1], $eq['whiteboard'] => ['quantity' => 2], $eq['internet'] => ['quantity' => 1],
            $eq['air-conditioning'] => ['quantity' => 1], $eq['conference-furniture'] => ['quantity' => 1],
        ]);

        $exec = Hall::query()->create([
            'name' => 'Executive Meeting Room', 'code' => 'EMR',
            'description' => 'Board-style room for senior management and partner meetings. (Demonstration hall.)',
            'location' => 'Block B, first floor', 'capacity' => 15,
            'contact_name' => 'Joseph Lado', 'contact_phone' => '+211 900 000 002', 'contact_email' => null,
            'status' => HallStatus::Active, 'approval_policy' => ApprovalPolicy::Authorized, 'auto_approve_max_minutes' => 240,
        ]);
        $exec->equipment()->sync([
            $eq['display-screen'] => ['quantity' => 1], $eq['video-conference'] => ['quantity' => 1], $eq['whiteboard'] => ['quantity' => 1],
            $eq['internet'] => ['quantity' => 1], $eq['air-conditioning'] => ['quantity' => 1],
        ]);

        foreach ([$main, $exec] as $hall) {
            for ($day = 1; $day <= 5; $day++) {
                $hall->schedules()->create(['weekday' => $day, 'opens_at' => '07:30', 'closes_at' => '18:00']);
            }
            $hall->managers()->sync([$this->users['manager']->id]);
        }
        $main->schedules()->create(['weekday' => 6, 'opens_at' => '09:00', 'closes_at' => '13:00']);

        // Scenario 4: Grace (staff) and Daniel are authorized for automatic approval here.
        $exec->autoApprovers()->sync([$this->users['staff']->id, $this->users['lead']->id]);

        return [$main->fresh(['schedules', 'equipment']), $exec->fresh(['schedules', 'equipment'])];
    }

    private function bookings(Hall $main, Hall $exec): void
    {
        $today = Clock::today();
        $u = $this->users;

        $meetings = [
            ['Weekly senior management meeting', 'Review of priorities and decisions for the week.', 'ADM', 'admin', 12],
            ['Partner coordination meeting', 'Coordination with implementing partners on field activities.', 'PRG', 'lead', 30],
            ['Budget review session', 'Quarterly review of budget execution.', 'FIN', 'finance', 10],
            ['Staff induction', 'Orientation for newly recruited staff.', 'HR', 'hr', 18],
            ['ICT security awareness training', 'Phishing and password safety training.', 'IT', 'it', 35],
            ['Logistics planning', 'Planning of convoys and warehouse dispatches.', 'OPS', 'ops', 14],
            ['Programme quarterly review', 'Results review with programme teams.', 'PRG', 'staff', 40],
            ['Procurement committee', 'Evaluation of bids (confidential).', 'FIN', 'finance', 8],
            ['Health cluster briefing', 'Briefing on the cluster response plan.', 'PRG', 'lead', 45],
            ['HR policy consultation', 'Consultation on the revised leave policy.', 'HR', 'hr', 25],
        ];

        // Past six weeks: completed meetings, a few cancelled and rejected.
        $slots = [['09:00', '10:30'], ['11:00', '12:30'], ['14:00', '15:30'], ['10:00', '11:00'], ['15:00', '16:30']];
        for ($daysAgo = 42; $daysAgo >= 1; $daysAgo--) {
            $date = $today->subDays($daysAgo);
            if ($date->isoWeekday() > 5) {
                continue;
            }
            foreach ([$main, $exec] as $h => $hall) {
                $n = ($daysAgo + $h) % 3; // 0-2 meetings per hall per day
                for ($i = 0; $i < $n; $i++) {
                    $m = $meetings[($daysAgo * 3 + $i + $h) % count($meetings)];
                    if ($m[4] > $hall->capacity) {
                        $m[4] = $hall->capacity - 2;
                    }
                    [$start, $end] = $slots[($daysAgo + $i * 2 + $h) % count($slots)];
                    $roll = ($daysAgo * 7 + $i + $h) % 11;
                    $status = match (true) {
                        $roll === 3 => BookingStatus::Cancelled,
                        $roll === 7 => BookingStatus::Rejected,
                        default => BookingStatus::Completed,
                    };
                    $this->make($hall, $m, $date, $start, $end, $status, [
                        'cancellation_reason' => ['Facilitator travelling', 'Merged with another meeting', 'Security situation in town'][$daysAgo % 3],
                        'decision_reason' => 'The hall is reserved for a priority event at that time.',
                        'confidential' => str_contains($m[0], 'Procurement'),
                    ]);
                }
            }
        }

        // Today: something on now (if within hours), earlier and later.
        $this->make($main, $meetings[0], $today, '08:00', '09:30', $today->isPast() && Clock::now()->format('H:i') > '09:30' ? BookingStatus::Completed : BookingStatus::Approved);
        $this->make($main, $meetings[6], $today, '13:00', '15:00', BookingStatus::Approved);
        $this->make($exec, $meetings[2], $today, '10:00', '11:30', BookingStatus::Approved);
        $this->make($exec, $meetings[7], $today, '15:30', '17:00', BookingStatus::Approved, ['confidential' => true]);

        // Next weeks: approved, pending (two compete for one slot), cancelled.
        $future = [
            [1, $main, 1, '09:00', '12:00', BookingStatus::Approved],
            [1, $exec, 5, '14:00', '15:00', BookingStatus::Approved],
            [2, $main, 3, '10:00', '12:00', BookingStatus::Pending],
            [2, $main, 9, '10:30', '11:30', BookingStatus::Pending],
            [3, $exec, 2, '09:00', '10:00', BookingStatus::Approved],
            [3, $main, 4, '14:00', '16:00', BookingStatus::Approved],
            [4, $main, 8, '09:00', '13:00', BookingStatus::Pending],
            [5, $exec, 7, '11:00', '12:30', BookingStatus::Approved],
            [6, $main, 5, '13:30', '15:00', BookingStatus::Cancelled],
            [8, $main, 6, '09:00', '16:00', BookingStatus::Pending],
            [9, $exec, 0, '10:00', '11:00', BookingStatus::Approved],
            [10, $main, 9, '14:00', '17:00', BookingStatus::Approved],
        ];
        foreach ($future as [$workdays, $hall, $m, $start, $end, $status]) {
            $meeting = $meetings[$m];
            $meeting[4] = min($meeting[4], $hall->capacity);
            $this->make($hall, $meeting, $this->workday($today, $workdays), $start, $end, $status, [
                'cancellation_reason' => 'Rescheduled by the organizer',
                'confidential' => str_contains($meeting[0], 'Procurement'),
            ]);
        }

        // A weekly recurring meeting: Mondays 10:00-11:00, 8 weeks, half held.
        $this->series($main, $u['lead'], 'Weekly programme coordination', $today->startOfWeek()->subWeeks(3), 8);

        // Maintenance: one lifted last month, one coming up (no approved booking in it).
        $past = $this->workday($today->subDays(20), 0);
        $block = HallBlock::query()->create([
            'hall_id' => $exec->id, 'reason' => BlockReason::Cleaning, 'title' => 'Deep cleaning and carpet care',
            'starts_at' => Clock::at($past->toDateString(), '07:30'), 'ends_at' => Clock::at($past->toDateString(), '09:00'),
            'created_by' => $u['manager']->id,
        ]);
        $maintenanceDay = $this->workday($today, 7);
        $avail = app(Availability::class);
        $start = Clock::at($maintenanceDay->toDateString(), '07:30');
        $end = Clock::at($maintenanceDay->toDateString(), '12:00');
        if (! $avail->isFree($main, $start, $end)) {
            $maintenanceDay = $this->workday($today, 11);
            $start = Clock::at($maintenanceDay->toDateString(), '07:30');
            $end = Clock::at($maintenanceDay->toDateString(), '12:00');
        }
        HallBlock::query()->create([
            'hall_id' => $main->id, 'reason' => BlockReason::Maintenance, 'title' => 'Projector and sound system servicing',
            'notes' => 'Technician from the (fictional) supplier on site.',
            'starts_at' => $start, 'ends_at' => $end, 'created_by' => $u['manager']->id,
        ]);
        Audit::record('block.created', $block, null, ['title' => $block->title], 'Executive Meeting Room: '.$block->title, $u['manager']);
    }

    /**
     * @param  array{0: string, 1: string, 2: string, 3: string, 4: int}  $meeting
     * @param  array<string, mixed>  $extra
     */
    private function make(Hall $hall, array $meeting, CarbonImmutable $date, string $start, string $end, BookingStatus $status, array $extra = [], ?int $seriesId = null): ?Booking
    {
        [$title, $purpose, $dept, $who, $participants] = $meeting;
        $organizer = $this->users[$who];
        $startsAt = Clock::at($date->toDateString(), $start);
        $endsAt = Clock::at($date->toDateString(), $end);

        // Seeded data obeys the same rule as real data: no overlaps.
        if ($status->holdsHall() && ! app(Availability::class)->isFree($hall, $startsAt, $endsAt)) {
            return null;
        }

        $created = $startsAt->subDays(3 + ($this->seq % 9))->subHours($this->seq % 7);
        if ($created->isFuture()) {
            $created = CarbonImmutable::now()->subHours(2 + $this->seq % 20);
        }
        $this->seq++;

        $booking = new Booking([
            'reference' => 'BK-'.Clock::local($startsAt)->format('Y').'-'.str_pad((string) DB::selectOne("select nextval('booking_reference_seq') as n")->n, 5, '0', STR_PAD_LEFT),
            'series_id' => $seriesId,
            'hall_id' => $hall->id,
            'organizer_id' => $organizer->id,
            'department_id' => $this->departments[$dept]->id,
            'created_by' => $organizer->id,
            'title' => $title,
            'purpose' => $purpose,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'blocked_until' => $endsAt,
            'participants' => min($participants, $hall->capacity),
            'is_confidential' => (bool) ($extra['confidential'] ?? false),
            'status' => BookingStatus::Pending,
        ]);
        $booking->created_at = $created;
        $booking->updated_at = $created;
        $booking->save();

        $manager = $this->users['manager'];
        $decided = $created->addHours(2 + $this->seq % 30);
        if ($decided->greaterThan($startsAt)) {
            $decided = $created->addMinutes(30);
        }
        $auto = $hall->approval_policy !== ApprovalPolicy::Manual && in_array($organizer->id, [$this->users['staff']->id, $this->users['lead']->id], true);

        $history = [[null, BookingStatus::Pending, $organizer->id, null, null, $created]];
        $fill = [];
        $decision = null;
        if (in_array($status, [BookingStatus::Approved, BookingStatus::Completed, BookingStatus::Cancelled], true) && ! ($status === BookingStatus::Cancelled && $this->seq % 2)) {
            $fill += ['approval_method' => $auto ? 'automatic' : 'manual', 'decided_by' => $auto ? null : $manager->id, 'decided_at' => $auto ? $created : $decided];
            $decision = 'approved';
            $history[] = [BookingStatus::Pending, BookingStatus::Approved, $auto ? null : $manager->id, $auto ? 'automatic' : 'manual', $auto ? 'Approved automatically: '.$hall->approval_policy->label() : null, $auto ? $created : $decided];
        }
        if ($status === BookingStatus::Rejected) {
            $fill += ['approval_method' => 'manual', 'decided_by' => $manager->id, 'decided_at' => $decided, 'decision_reason' => $extra['decision_reason'] ?? 'Not available'];
            $decision = 'rejected';
            $history[] = [BookingStatus::Pending, BookingStatus::Rejected, $manager->id, 'manual', $fill['decision_reason'], $decided];
        }
        if ($status === BookingStatus::Cancelled) {
            $at = $decided->addHours(5)->lessThan($startsAt) ? $decided->addHours(5) : $decided;
            $fill += ['cancelled_by' => $organizer->id, 'cancelled_at' => $at, 'cancellation_reason' => $extra['cancellation_reason'] ?? 'No longer needed'];
            $history[] = [end($history)[1], BookingStatus::Cancelled, $organizer->id, null, $fill['cancellation_reason'], $at];
        }
        if ($status === BookingStatus::Completed) {
            $fill += ['completed_at' => $endsAt];
            $history[] = [BookingStatus::Approved, BookingStatus::Completed, null, 'automatic', null, $endsAt];
        }

        $booking->forceFill($fill + ['status' => $status])->saveQuietly();

        foreach ($history as [$from, $to, $by, $method, $reason, $at]) {
            $row = new BookingStatusHistory(['booking_id' => $booking->id, 'from_status' => $from, 'to_status' => $to, 'user_id' => $by, 'method' => $method, 'reason' => $reason]);
            $row->created_at = $at;
            $row->save();
        }
        DB::table('audit_logs')->insert([
            'organization_id' => Tenant::id(), 'user_id' => $organizer->id, 'user_name' => $organizer->name, 'action' => 'booking.created',
            'entity_type' => 'booking', 'entity_id' => $booking->id, 'entity_label' => $booking->reference,
            'new_values' => json_encode(['title' => $title, 'hall' => $hall->name, 'starts_at' => Clock::iso($startsAt), 'status' => 'pending']),
            'created_at' => $created,
        ]);
        if ($decision !== null && isset($fill['decided_at'])) {
            DB::table('audit_logs')->insert([
                'organization_id' => Tenant::id(), 'user_id' => $fill['decided_by'] ?? null, 'user_name' => isset($fill['decided_by']) && $fill['decided_by'] ? $manager->name : null,
                'action' => 'booking.'.$decision,
                'entity_type' => 'booking', 'entity_id' => $booking->id, 'entity_label' => $booking->reference,
                'old_values' => json_encode(['status' => 'pending']), 'new_values' => json_encode(['status' => $decision, 'method' => $fill['approval_method']]),
                'created_at' => $fill['decided_at'],
            ]);
        }
        if ($status === BookingStatus::Cancelled) {
            DB::table('audit_logs')->insert([
                'organization_id' => Tenant::id(), 'user_id' => $organizer->id, 'user_name' => $organizer->name, 'action' => 'booking.cancelled',
                'entity_type' => 'booking', 'entity_id' => $booking->id, 'entity_label' => $booking->reference,
                'old_values' => json_encode(['status' => 'approved']), 'new_values' => json_encode(['status' => 'cancelled', 'reason' => $fill['cancellation_reason']]),
                'created_at' => $fill['cancelled_at'],
            ]);
        }

        return $booking;
    }

    private function series(Hall $hall, User $organizer, string $title, CarbonImmutable $firstMonday, int $weeks): void
    {
        $series = BookingSeries::query()->create([
            'reference' => 'SR-'.$firstMonday->format('Y').'-'.str_pad((string) DB::selectOne("select nextval('series_reference_seq') as n")->n, 4, '0', STR_PAD_LEFT),
            'hall_id' => $hall->id, 'organizer_id' => $organizer->id, 'created_by' => $organizer->id, 'title' => $title,
            'frequency' => RecurrenceFrequency::Weekly, 'interval' => 1, 'weekdays' => [1],
            'starts_on' => $firstMonday->toDateString(), 'max_occurrences' => $weeks, 'start_time' => '10:00', 'end_time' => '11:00',
        ]);

        for ($i = 0; $i < $weeks; $i++) {
            $date = $firstMonday->addWeeks($i);
            $status = Clock::at($date->toDateString(), '11:00')->isPast() ? BookingStatus::Completed : BookingStatus::Approved;
            $this->make($hall, [$title, 'Weekly coordination of programme teams (recurring).', 'PRG', 'lead', 20], $date, '10:00', '11:00', $status, [], $series->id);
        }
    }

    private function workday(CarbonImmutable $from, int $workdays): CarbonImmutable
    {
        $date = $from;
        $count = 0;
        while ($count < $workdays || $date->isoWeekday() > 5) {
            $date = $date->addDay();
            if ($date->isoWeekday() <= 5) {
                $count++;
            }
        }

        return $date;
    }
}
