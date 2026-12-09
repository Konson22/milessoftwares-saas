<?php

namespace Database\Seeders;

use App\Enums\ApprovalPolicy;
use App\Enums\BlockReason;
use App\Enums\BookingStatus;
use App\Enums\CapacityMode;
use App\Enums\HoursMode;
use App\Enums\LineApproval;
use App\Enums\RecurrenceFrequency;
use App\Enums\ResourceStatus;
use App\Models\Booking;
use App\Models\BookingLine;
use App\Models\BookingSeries;
use App\Models\BookingStatusHistory;
use App\Models\Department;
use App\Models\Member;
use App\Models\Resource;
use App\Models\ResourceBlock;
use App\Models\ResourceType;
use App\Models\User;
use App\Platform\SetUpWorkspace;
use App\Services\Availability;
use App\Support\Audit;
use App\Support\Clock;
use App\Support\References;
use App\Support\Settings;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Miles\PlatformClient\Tenancy\CurrentTenant;
use RuntimeException;

/**
 * DEMONSTRATION DATA — ENTIRELY FICTIONAL. Its people, resources and bookings
 * do not exist. Dates are relative to today, so the dashboard and calendar
 * always have something current to show.
 *
 * Runs inside one workspace (`php artisan booking:demo-data {workspace}`),
 * never in production. The demo people are organizers and resource managers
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
        if (Resource::query()->where('code', 'MCH')->exists()) {
            $this->command?->info('Demo data already present in this workspace: skipped.');

            return;
        }

        (new SetUpWorkspace)->provision(app(CurrentTenant::class)->require());
        Settings::put(['address' => 'Fictional demonstration address, Juba', 'contact_email' => 'facilities@demo.test']);

        $this->departments();
        $this->users();
        $r = $this->resources();
        $this->bookings($r);

        $this->command?->info('Demonstration resources, people and bookings added (fictional data).');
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
            'manager' => ['Joseph Lado', 'OPS', 'Facilities Manager'],
            'staff' => ['Grace Akol', 'PRG', 'Programme Officer'],
            'finance' => ['Peter Wani', 'FIN', 'Finance Officer'],
            'hr' => ['Mary Achieng', 'HR', 'HR Associate'],
            'it' => ['Samuel Taban', 'IT', 'ICT Officer'],
            'ops' => ['Rebecca Nyandeng', 'OPS', 'Fleet and Logistics Officer'],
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
     * Two rooms, two vehicles and two stocks of equipment.
     *
     * @return array<string, \App\Models\Resource>
     */
    private function resources(): array
    {
        $types = ResourceType::query()->pluck('id', 'code');
        $contact = ['contact_name' => 'Joseph Lado', 'contact_phone' => '+211 900 000 002', 'contact_email' => null];
        $make = fn (string $type, array $attributes) => Resource::query()->create($attributes + $contact + [
            'resource_type_id' => $types[$type],
            'capacity_mode' => CapacityMode::Exclusive,
            'quantity' => 1,
            'hours_mode' => HoursMode::WithinHours,
            'status' => ResourceStatus::Active,
            'approval_policy' => ApprovalPolicy::Manual,
        ]);

        $r = [
            'main' => $make('meeting-room', [
                'name' => 'Main Conference Hall', 'code' => 'MCH', 'seats' => 50,
                'description' => 'Ground-floor conference hall for workshops, coordination meetings and trainings. Projector, sound system and video conferencing. (Demonstration.)',
                'location' => 'Block A, ground floor', 'details' => ['floor' => 'Ground'],
            ]),
            'exec' => $make('meeting-room', [
                'name' => 'Executive Meeting Room', 'code' => 'EMR', 'seats' => 15,
                'description' => 'Board-style room for senior management and partner meetings. (Demonstration.)',
                'location' => 'Block B, first floor', 'details' => ['floor' => 'First'],
                'approval_policy' => ApprovalPolicy::Authorized, 'auto_approve_max_minutes' => 240,
            ]),
            'cruiser' => $make('vehicle', [
                'name' => 'Land Cruiser SSD 214A', 'code' => 'VEH-01', 'hours_mode' => HoursMode::PickupReturn,
                'description' => '4x4 station wagon for field trips. Driver arranged by the fleet desk. (Demonstration.)',
                'location' => 'Compound car park', 'details' => ['plate_number' => 'SSD 214A', 'seats_available' => 7],
                'contact_name' => 'Rebecca Nyandeng', 'contact_phone' => '+211 900 000 007',
            ]),
            'hilux' => $make('vehicle', [
                'name' => 'Hilux pickup SSD 377B', 'code' => 'VEH-02', 'hours_mode' => HoursMode::PickupReturn,
                'description' => 'Double-cabin pickup for town runs and light cargo. (Demonstration.)',
                'location' => 'Compound car park', 'details' => ['plate_number' => 'SSD 377B', 'seats_available' => 4],
                'contact_name' => 'Rebecca Nyandeng', 'contact_phone' => '+211 900 000 007',
                'approval_policy' => ApprovalPolicy::Automatic,
            ]),
            'projector' => $make('equipment', [
                'name' => 'Portable projector', 'code' => 'EQ-PRJ', 'capacity_mode' => CapacityMode::Pooled, 'quantity' => 4,
                'hours_mode' => HoursMode::PickupReturn, 'approval_policy' => ApprovalPolicy::Automatic,
                'description' => 'Portable projectors with HDMI cables, lent from the ICT store. (Demonstration.)',
                'location' => 'ICT store, Block B', 'details' => ['model' => 'Epson EB-series'],
                'contact_name' => 'Samuel Taban', 'contact_phone' => '+211 900 000 006',
            ]),
            'laptop' => $make('equipment', [
                'name' => 'Training laptop', 'code' => 'EQ-LAP', 'capacity_mode' => CapacityMode::Pooled, 'quantity' => 12,
                'hours_mode' => HoursMode::PickupReturn,
                'description' => 'Laptops for trainings and data collection workshops. (Demonstration.)',
                'location' => 'ICT store, Block B', 'details' => ['model' => '14-inch, Windows'],
                'contact_name' => 'Samuel Taban', 'contact_phone' => '+211 900 000 006',
            ]),
        ];

        foreach ($r as $key => $resource) {
            for ($day = 1; $day <= 5; $day++) {
                $resource->schedules()->create(['weekday' => $day, 'opens_at' => '07:30', 'closes_at' => '18:00']);
            }
            $manager = match ($key) {
                'projector', 'laptop' => 'it',
                'cruiser', 'hilux' => 'ops',
                default => 'manager',
            };
            $resource->managers()->sync([$this->users[$manager]->id]);
        }
        $r['main']->schedules()->create(['weekday' => 6, 'opens_at' => '09:00', 'closes_at' => '13:00']);

        // Grace (staff) and Daniel are authorized for automatic approval here.
        $r['exec']->autoApprovers()->sync([$this->users['staff']->id, $this->users['lead']->id]);

        return array_map(fn (Resource $x) => $x->fresh(['type', 'schedules']) ?? $x, $r);
    }

    /**
     * @param  array<string, \App\Models\Resource>  $r
     */
    private function bookings(array $r): void
    {
        $today = Clock::today();
        $u = $this->users;
        $main = $r['main'];
        $exec = $r['exec'];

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
        $trips = [
            ['Field monitoring visit, Yei', 'Monitoring of distribution sites.', 'PRG', 'lead', 4],
            ['Airport pick-up of visiting team', 'Collecting the (fictional) donor mission.', 'ADM', 'admin', 3],
            ['Supplies run to the warehouse', 'Moving stationery and hygiene kits.', 'OPS', 'ops', 2],
            ['Community meeting, Gumbo', 'Consultation with community leaders.', 'PRG', 'staff', 4],
        ];

        // Past six weeks: completed bookings, a few cancelled and rejected.
        $slots = [['09:00', '10:30'], ['11:00', '12:30'], ['14:00', '15:30'], ['10:00', '11:00'], ['15:00', '16:30']];
        for ($daysAgo = 42; $daysAgo >= 1; $daysAgo--) {
            $date = $today->subDays($daysAgo);
            if ($date->isoWeekday() > 5) {
                continue;
            }
            foreach ([$main, $exec] as $h => $room) {
                $n = ($daysAgo + $h) % 3; // 0-2 meetings per room per day
                for ($i = 0; $i < $n; $i++) {
                    $m = $meetings[($daysAgo * 3 + $i + $h) % count($meetings)];
                    $m[4] = min($m[4], (int) $room->seats - 2);
                    [$start, $end] = $slots[($daysAgo + $i * 2 + $h) % count($slots)];
                    $roll = ($daysAgo * 7 + $i + $h) % 11;
                    $status = match (true) {
                        $roll === 3 => BookingStatus::Cancelled,
                        $roll === 7 => BookingStatus::Rejected,
                        default => BookingStatus::Completed,
                    };
                    // Some meetings borrow a projector too.
                    $lines = [[$room, 1]];
                    if ($room->id === $main->id && $i === 0 && $daysAgo % 4 === 0) {
                        $lines[] = [$r['projector'], 1];
                    }
                    $this->make($lines, $m, $date, $start, $date, $end, $status, [
                        'cancellation_reason' => ['Facilitator travelling', 'Merged with another meeting', 'Security situation in town'][$daysAgo % 3],
                        'decision_reason' => 'The room is reserved for a priority event at that time.',
                        'confidential' => str_contains($m[0], 'Procurement'),
                    ]);
                }
            }
            // A vehicle trip every other day.
            if ($daysAgo % 2 === 0) {
                $trip = $trips[$daysAgo % count($trips)];
                $this->make([[$daysAgo % 4 === 0 ? $r['cruiser'] : $r['hilux'], 1]], $trip, $date, '08:00', $date, '16:00', BookingStatus::Completed);
            }
        }

        // Today: something on now (if within hours), earlier and later.
        $this->make([[$main, 1]], $meetings[0], $today, '08:00', $today, '09:30', Clock::now()->format('H:i') > '09:30' ? BookingStatus::Completed : BookingStatus::Approved);
        $this->make([[$main, 1], [$r['projector'], 1], [$r['laptop'], 8]], $meetings[4], $today, '13:00', $today, '15:00', BookingStatus::Approved);
        $this->make([[$exec, 1]], $meetings[2], $today, '10:00', $today, '11:30', BookingStatus::Approved);
        $this->make([[$exec, 1]], $meetings[7], $today, '15:30', $today, '17:00', BookingStatus::Approved, ['confidential' => true]);
        $this->make([[$r['cruiser'], 1]], $trips[0], $today, '07:30', $this->workday($today, 2), '17:00', BookingStatus::Approved);

        // Next weeks: approved, pending (two compete for one slot), cancelled.
        $future = [
            [1, [[$main, 1]], 1, '09:00', '12:00', BookingStatus::Approved],
            [1, [[$exec, 1]], 5, '14:00', '15:00', BookingStatus::Approved],
            [2, [[$main, 1], [$r['projector'], 2]], 3, '10:00', '12:00', BookingStatus::Pending],
            [2, [[$main, 1]], 9, '10:30', '11:30', BookingStatus::Pending],
            [3, [[$exec, 1]], 2, '09:00', '10:00', BookingStatus::Approved],
            [3, [[$main, 1], [$r['laptop'], 10]], 4, '14:00', '16:00', BookingStatus::Approved],
            [4, [[$main, 1]], 8, '09:00', '13:00', BookingStatus::Pending],
            [5, [[$exec, 1]], 7, '11:00', '12:30', BookingStatus::Approved],
            [6, [[$main, 1]], 5, '13:30', '15:00', BookingStatus::Cancelled],
            [8, [[$main, 1], [$r['projector'], 1]], 6, '09:00', '16:00', BookingStatus::Pending],
            [9, [[$exec, 1]], 0, '10:00', '11:00', BookingStatus::Approved],
            [10, [[$main, 1]], 9, '14:00', '17:00', BookingStatus::Approved],
        ];
        foreach ($future as [$workdays, $lines, $m, $start, $end, $status]) {
            $meeting = $meetings[$m];
            $meeting[4] = min($meeting[4], (int) $lines[0][0]->seats);
            $date = $this->workday($today, $workdays);
            $this->make($lines, $meeting, $date, $start, $date, $end, $status, [
                'cancellation_reason' => 'Rescheduled by the organizer',
                'confidential' => str_contains($meeting[0], 'Procurement'),
            ]);
        }

        // Vehicles: a two-day field trip waiting for approval, a town run approved.
        $tripDay = $this->workday($today, 4);
        $this->make([[$r['cruiser'], 1]], $trips[3], $tripDay, '07:30', $this->workday($tripDay, 1), '17:30', BookingStatus::Pending);
        $this->make([[$r['hilux'], 1]], $trips[2], $this->workday($today, 1), '09:00', $this->workday($today, 1), '12:00', BookingStatus::Approved);
        // Laptops lent for a week-long workshop.
        $workshop = $this->workday($today, 6);
        $this->make([[$r['laptop'], 6]], ['Data collection workshop', 'Enumerator training with tablets and laptops.', 'PRG', 'staff', 25], $workshop, '08:00', $this->workday($workshop, 4), '17:00', BookingStatus::Approved);

        // A weekly recurring meeting: Mondays 10:00-11:00, 8 weeks, half held.
        $this->series($main, $u['lead'], 'Weekly programme coordination', $today->startOfWeek()->subWeeks(3), 8);

        // Unavailability: one cleaning last month, a vehicle service and a
        // projector repair coming up (no approved booking in them).
        $past = $this->workday($today->subDays(20), 0);
        $block = ResourceBlock::query()->create([
            'resource_id' => $exec->id, 'reason' => BlockReason::Cleaning, 'title' => 'Deep cleaning and carpet care',
            'starts_at' => Clock::at($past->toDateString(), '07:30'), 'ends_at' => Clock::at($past->toDateString(), '09:00'),
            'created_by' => $u['manager']->id,
        ]);
        Audit::record('block.created', $block, null, ['title' => $block->title], 'Executive Meeting Room: '.$block->title, $u['manager']);

        foreach ([7, 11, 13] as $ahead) {
            $day = $this->workday($today, $ahead);
            $start = Clock::at($day->toDateString(), '07:30');
            $end = Clock::at($day->toDateString(), '12:00');
            if ($this->isFree($r['hilux'], 1, $start, $end)) {
                ResourceBlock::query()->create([
                    'resource_id' => $r['hilux']->id, 'reason' => BlockReason::Maintenance, 'title' => 'Scheduled service (10,000 km)',
                    'notes' => 'At the (fictional) dealer garage.', 'starts_at' => $start, 'ends_at' => $end, 'created_by' => $u['ops']->id,
                ]);
                break;
            }
        }
        $repair = $this->workday($today, 3);
        ResourceBlock::query()->create([
            'resource_id' => $r['projector']->id, 'quantity' => 1, 'reason' => BlockReason::Repair, 'title' => 'Lamp replacement (1 unit)',
            'starts_at' => Clock::at($repair->toDateString(), '07:30'), 'ends_at' => Clock::at($this->workday($repair, 5)->toDateString(), '18:00'),
            'created_by' => $u['it']->id,
        ]);
    }

    /**
     * Whether $units of the resource are free over [from, to) by approved
     * bookings and blocks: seeded data obeys the same rules as real data.
     */
    private function isFree(Resource $resource, int $units, CarbonImmutable $from, CarbonImmutable $to): bool
    {
        if ($resource->isPooled()) {
            return app(Availability::class)->freeUnits($resource, $from, $to) >= $units;
        }

        return ! BookingLine::query()->where('resource_id', $resource->id)->holding()->overlapping($from, $to)->exists()
            && ! ResourceBlock::query()->where('resource_id', $resource->id)->active()->overlapping($from, $to)->exists();
    }

    /**
     * @param  list<array{0: \App\Models\Resource, 1: int}>  $lines
     * @param  array{0: string, 1: string, 2: string, 3: string, 4: int}  $meeting
     * @param  array<string, mixed>  $extra
     */
    private function make(array $lines, array $meeting, CarbonImmutable $date, string $start, CarbonImmutable $endDate, string $end, BookingStatus $status, array $extra = [], ?int $seriesId = null): ?Booking
    {
        [$title, $purpose, $dept, $who, $participants] = $meeting;
        $organizer = $this->users[$who];
        $startsAt = Clock::at($date->toDateString(), $start);
        $endsAt = Clock::at($endDate->toDateString(), $end);
        $first = $lines[0][0];

        // Seeded data obeys the same rule as real data: no overlaps.
        if ($status->holdsResources()) {
            foreach ($lines as [$resource, $units]) {
                if (! $this->isFree($resource, $units, $startsAt, $endsAt)) {
                    return null;
                }
            }
        }

        $created = $startsAt->subDays(3 + ($this->seq % 9))->subHours($this->seq % 7);
        if ($created->isFuture()) {
            $created = CarbonImmutable::now()->subHours(2 + $this->seq % 20);
        }
        $this->seq++;

        $booking = new Booking([
            'reference' => References::booking(Clock::local($startsAt)->format('Y')),
            'series_id' => $seriesId,
            'organizer_id' => $organizer->id,
            'department_id' => $this->departments[$dept]->id,
            'created_by' => $organizer->id,
            'title' => $title,
            'purpose' => $purpose,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'participants' => $first->seats !== null ? min($participants, $first->seats) : $participants,
            'is_confidential' => (bool) ($extra['confidential'] ?? false),
            'status' => BookingStatus::Pending,
        ]);
        $booking->created_at = $created;
        $booking->updated_at = $created;
        $booking->save();

        $manager = $first->managers()->first() ?? $this->users['manager'];
        $decided = $created->addHours(2 + $this->seq % 30);
        if ($decided->greaterThan($startsAt)) {
            $decided = $created->addMinutes(30);
        }
        $autoFor = fn (Resource $x) => $x->approval_policy === ApprovalPolicy::Automatic
            || ($x->approval_policy === ApprovalPolicy::Authorized && in_array($organizer->id, [$this->users['staff']->id, $this->users['lead']->id], true));
        $auto = collect($lines)->every(fn ($line) => $autoFor($line[0]));

        foreach ($lines as [$resource, $units]) {
            $lineApproval = match (true) {
                $autoFor($resource) => LineApproval::NotRequired,
                $status === BookingStatus::Pending || ($status === BookingStatus::Cancelled && $this->seq % 2) => LineApproval::Pending,
                $status === BookingStatus::Rejected => LineApproval::Rejected,
                default => LineApproval::Approved,
            };
            $decidedLine = in_array($lineApproval, [LineApproval::Approved, LineApproval::Rejected], true);
            $booking->lines()->create([
                'resource_id' => $resource->id,
                'quantity' => $resource->isPooled() ? $units : 1,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'blocked_until' => $endsAt,
                'exclusive' => ! $resource->isPooled(),
                'approval' => $lineApproval,
                'decided_by' => $decidedLine ? $manager->id : null,
                'decided_at' => $decidedLine ? $decided : null,
            ]);
        }

        $history = [[null, BookingStatus::Pending, $organizer->id, null, null, $created]];
        $fill = [];
        $decision = null;
        if (in_array($status, [BookingStatus::Approved, BookingStatus::Completed, BookingStatus::Cancelled], true) && ! ($status === BookingStatus::Cancelled && $this->seq % 2)) {
            $fill += ['approval_method' => $auto ? 'automatic' : 'manual', 'decided_by' => $auto ? null : $manager->id, 'decided_at' => $auto ? $created : $decided];
            $decision = 'approved';
            $history[] = [BookingStatus::Pending, BookingStatus::Approved, $auto ? null : $manager->id, $auto ? 'automatic' : 'manual', $auto ? 'Approved automatically: '.$first->approval_policy->label() : null, $auto ? $created : $decided];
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
            'new_values' => json_encode(['title' => $title, 'resources' => implode(' + ', array_map(fn ($l) => $l[0]->describeQuantity($l[1]), $lines)), 'starts_at' => Clock::iso($startsAt), 'status' => 'pending']),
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

    private function series(Resource $room, User $organizer, string $title, CarbonImmutable $firstMonday, int $weeks): void
    {
        $series = BookingSeries::query()->create([
            'reference' => References::series($firstMonday->format('Y')),
            'lines' => [['resource_id' => $room->id, 'quantity' => 1]], 'organizer_id' => $organizer->id, 'created_by' => $organizer->id, 'title' => $title,
            'frequency' => RecurrenceFrequency::Weekly, 'interval' => 1, 'weekdays' => [1],
            'starts_on' => $firstMonday->toDateString(), 'max_occurrences' => $weeks, 'start_time' => '10:00', 'end_time' => '11:00',
        ]);

        for ($i = 0; $i < $weeks; $i++) {
            $date = $firstMonday->addWeeks($i);
            $status = Clock::at($date->toDateString(), '11:00')->isPast() ? BookingStatus::Completed : BookingStatus::Approved;
            $this->make([[$room, 1]], [$title, 'Weekly coordination of programme teams (recurring).', 'PRG', 'lead', 20], $date, '10:00', $date, '11:00', $status, [], $series->id);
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
