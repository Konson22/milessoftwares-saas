<?php

namespace App\Console\Commands;

use App\Models\Attendant;
use App\Models\CashTransfer;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\ExpensePolicy;
use App\Models\FuelPrice;
use App\Models\FuelProduct;
use App\Models\Nozzle;
use App\Models\PaymentMethod;
use App\Models\Safe;
use App\Models\SaleReversal;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\ShiftSchedule;
use App\Models\Station;
use App\Models\Supplier;
use App\Models\Tank;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\Workspace;
use App\Petrol\Accountability;
use App\Petrol\Cashbook;
use App\Petrol\CashCarries;
use App\Petrol\CashierSessions;
use App\Petrol\Credit;
use App\Petrol\Currencies;
use App\Petrol\Custody;
use App\Petrol\Deliveries;
use App\Petrol\Purchasing;
use App\Petrol\Rates;
use App\Petrol\SaleReversals;
use App\Petrol\Sales;
use App\Petrol\Shifts;
use App\Petrol\Staff;
use App\Petrol\StationSetup;
use App\Petrol\TankLedger;
use App\Support\Money;
use App\Support\Volume;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Miles\PlatformClient\Api\Organization;
use Miles\PlatformClient\Tenancy\CurrentTenant;

/**
 * Demo days for existing stations, entered through the app's services with
 * the clock set back, the way a South Sudan bills-only station works since
 * the 2026-12-07 audit:
 *
 * - attendants bill only credit customers; the meter gives the cash, which
 *   they hand to the cashier (recorded by the cashier: no phones);
 * - each attendant ends dispensing with a reading, so the bag is known and
 *   the metered sales post; the last hand-in empties the bag;
 * - expenses follow the spending limits (cashier alone, manager, paid from
 *   the drawer only once approved), the desk changes hands by a count, the
 *   closing count is carried to the next float;
 * - the evening cashier sends cash to the safe, Monday's deposit goes to the
 *   bank (one refused and counted back), a price changes mid-shift once and
 *   one attendant settles shillings with dollars.
 *
 * Today's evening shift is left open with things waiting. Finance events
 * the demo would send are dropped. Used for Miles Global Link's Juba
 * stations on 2026-12-07; safe to run again for later days.
 */
final class DemoStationDays extends Command
{
    protected $signature = 'petrol:demo-days
        {organization : The organization id}
        {--stations= : Comma-separated station codes}
        {--owner= : Email of the approving member (business owner)}
        {--cashier= : Email of the cashier who opens the morning shift}
        {--from= : First day (YYYY-MM-DD), default the day after the last closed shift}
        {--dry-run : Run everything, then roll it all back}';

    protected $description = 'Add demo trading days to existing stations (bills-only, spending limits, cashier sessions)';

    private const TZ = 'Africa/Juba';

    private const MAIL = '@demo.miles.invalid';

    private User $owner;

    private User $morning;

    private string $organization;

    /** @var list<array<string, mixed>> */
    private array $net = [];

    /** @var array<string, ExpenseCategory> */
    private array $categories = [];

    /** @var list<Customer> */
    private array $customers = [];

    private CarbonImmutable $now;

    private int $bills = 0;

    public function handle(CurrentTenant $tenant): int
    {
        $this->organization = (string) $this->argument('organization');
        $workspace = Workspace::acrossTenants()->where('organization_id', $this->organization)->first();
        if ($workspace === null) {
            $this->components->error('No petrol workspace for that organization.');

            return self::FAILURE;
        }
        $codes = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('stations')))));
        if ($codes === []) {
            $this->components->error('Give --stations=CODE,CODE.');

            return self::INVALID;
        }

        mt_srand(20261207);

        try {
            $tenant->run(Organization::fromArray([
                'id' => $workspace->organization_id,
                'slug' => (string) $workspace->organization_id,
                'display_name' => $workspace->display_name,
                'status' => 'active',
                'default_currency' => $workspace->currency,
                'timezone' => $workspace->timezone,
            ]), fn () => $this->option('dry-run') ? $this->rehearse(fn () => $this->seed($codes)) : $this->seed($codes));
        } catch (\RuntimeException|ValidationException $e) {
            $where = collect($e->getTrace())->first(fn ($frame) => ($frame['file'] ?? '') === __FILE__);
            $this->components->error($e->getMessage().' at '.Carbon::now()->toDateTimeString().' (line '.($where['line'] ?? '?').')'
                .($e instanceof ValidationException ? ' '.json_encode($e->errors()) : ''));

            return self::FAILURE;
        } finally {
            $this->clock(null);
        }

        $this->components->info(count($this->net).' stations, '.$this->bills.' bills'.($this->option('dry-run') ? ' (dry run: rolled back).' : '.'));

        return self::SUCCESS;
    }

    private function rehearse(callable $work): void
    {
        DB::beginTransaction();
        try {
            $work();
        } finally {
            DB::rollBack();
        }
    }

    /**
     * @param  list<string>  $codes
     */
    private function seed(array $codes): void
    {
        (function () use ($codes) {
            $this->owner = User::query()->where('email', (string) $this->option('owner'))->first()
                ?? throw new \RuntimeException('No petrol user '.$this->option('owner'));
            $this->morning = User::query()->where('email', (string) $this->option('cashier'))->first()
                ?? throw new \RuntimeException('No petrol user '.$this->option('cashier'));
            $this->now = CarbonImmutable::now(self::TZ);

            $this->step(fn () => $this->shared());
            foreach ($codes as $i => $code) {
                $this->step(fn () => $this->net[] = $this->load($code, $i));
            }
            $start = $this->option('from')
                ? CarbonImmutable::parse((string) $this->option('from'), self::TZ)->startOfDay()
                : $this->firstDay();
            foreach ($this->net as $c) {
                $this->step(fn () => $this->closeLeftover($c, $start));
            }
            for ($day = $start; $day->lt($this->now->startOfDay()); $day = $day->addDay()) {
                foreach ($this->net as $c) {
                    $this->step(fn () => $this->day($c, $day, false));
                }
                $this->components->twoColumnDetail($day->toDateString(), $this->bills.' bills');
            }
            foreach ($this->net as $c) {
                $this->step(fn () => $this->day($c, $this->now->startOfDay(), true));
            }
        })();
    }

    /* ------------------------------------------------------------ setup */

    private function shared(): void
    {
        $this->clock($this->now->subDays(3)->setTime(4, 0));
        foreach (ExpenseCategory::query()->where('active', true)->get() as $category) {
            $this->categories[(string) $category->code] = $category;
        }
        // Repairs always go to a manager, whatever the amount.
        if (isset($this->categories['REP'])) {
            $this->categories['REP']->forceFill(['always_approve' => true])->save();
        }
        // Spending limits for every station: cashier alone 20,000 SSP an
        // expense and 60,000 a day; branch manager to 500,000; above, the owner.
        foreach ([['SSP', 2000000, 6000000, 50000000], ['USD', 2000, 5000, 50000]] as [$currency, $cashier, $daily, $manager]) {
            if (! ExpensePolicy::query()->whereNull('branch_id')->where('currency', $currency)->whereNull('effective_to')->exists()) {
                ExpensePolicy::query()->create([
                    'branch_id' => null, 'currency' => $currency, 'cashier_limit_minor' => $cashier, 'cashier_daily_minor' => $daily,
                    'manager_limit_minor' => $manager, 'receipt_required' => false, 'effective_from' => now(), 'created_by' => $this->owner->id,
                ]);
            }
        }
        $this->customers = Customer::query()->where('active', true)->where('credit_limit_minor', '>', 0)->get()->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function load(string $code, int $index): array
    {
        $station = Station::query()->where('code', $code)->first() ?? throw new \RuntimeException("No station {$code}.");
        // Attendants keep the cash and hand it to the cashier; bills only.
        $station->forceFill(['collection_mode' => Station::ATTENDANT, 'sales_entry' => Station::BILLS_ONLY])->save();
        $branch = $station->branch_id;
        $nozzles = Nozzle::query()->where('branch_id', $branch)->where('status', Nozzle::ACTIVE)->whereHas('currentConnection')->orderBy('code')->get();
        $crew = Attendant::query()
            ->whereIn('id', DB::table('attendant_stations')->where('branch_id', $branch)->select('attendant_id'))
            ->where('active', true)
            ->where(fn ($q) => $q->whereNull('position')->orWhere('position', 'attendant'))
            ->orderBy('employee_code')->get()->all();
        if (count($crew) < 2 || $nozzles->isEmpty()) {
            throw new \RuntimeException("{$code} needs pumps and at least two attendants.");
        }
        $evening = $this->person($code, $index);
        $methods = PaymentMethod::query()->where('branch_id', $branch)->get()->keyBy('kind');

        return [
            'code' => $code,
            'branch' => $branch,
            'station' => $station,
            'nozzles' => $nozzles,
            'tanks' => Tank::query()->where('branch_id', $branch)->where('status', Tank::ACTIVE)->get()->keyBy('fuel_product_id'),
            'crew' => $crew,
            'support' => Attendant::query()->whereIn('id', DB::table('attendant_stations')->where('branch_id', $branch)->select('attendant_id'))
                ->where('active', true)->whereIn('position', ['guard', 'cleaner'])->get()->all(),
            'safe' => Safe::query()->where('branch_id', $branch)->where('status', Safe::OPEN)->first(),
            'credit' => $methods[PaymentMethod::CREDIT] ?? throw new \RuntimeException("{$code} has no credit method."),
            'evening' => $evening,
            'meter' => [],
            'pending' => [],
        ];
    }

    /** A second cashier for the evening, petrol-only, unknown to Central. */
    private function person(string $code, int $index): User
    {
        $names = ['Achol Deng', 'Lado Wani', 'Rebecca Akuol', 'Peter Lokuji', 'Nyandeng Garang', 'James Taban'];
        $name = $names[$index % count($names)];
        $email = Str::slug($name, '.').'.'.Str::slug($code, '').self::MAIL;

        return User::query()->where('email', $email)->first()
            ?? tap(new User, fn (User $user) => $user->forceFill(['id' => (string) Str::uuid7(), 'name' => $name, 'email' => $email])->save());
    }

    private function firstDay(): CarbonImmutable
    {
        $last = Shift::query()->whereIn('branch_id', array_column($this->net, 'branch'))->where('status', Shift::APPROVED)->max('opened_at');

        return $last === null
            ? $this->now->startOfDay()->subDays(2)
            : CarbonImmutable::parse($last)->setTimezone(self::TZ)->startOfDay()->addDay();
    }

    /** The shift left open by an earlier run: closed at the start of the first new day. */
    private function closeLeftover(array &$c, CarbonImmutable $start): void
    {
        $shift = Shift::query()->where('branch_id', $c['branch'])->where('status', Shift::OPEN)->first();
        if ($shift === null) {
            return;
        }
        $this->clock(max(CarbonImmutable::parse($shift->opened_at)->setTimezone(self::TZ)->addMinutes(5), $start->setTime(5, 30)));
        $this->closeShift($c, $shift, false);
    }

    /* ------------------------------------------------------------- days */

    private function day(array &$c, CarbonImmutable $day, bool $today): void
    {
        $this->clock($day->setTime(5, 40));
        $this->deliveries($c, $day);
        $this->dip($c);
        $this->attendance($c, $day);
        if ($day->dayOfWeek === 1 && ! $today) {
            $this->deposit($c, $day);
        }
        $this->shift($c, $day, 'Morning', 6, 14, null);
        if ($day->dayOfWeek === 1 && $today && $this->now->hour >= 15) {
            $this->deposit($c, $day->setTime(14, 30));
        }
        $this->shift($c, $day, 'Evening', 14, 22, $today ? max(15, min(21, $this->now->hour - 1)) : null);
    }

    /**
     * One shift, hour by hour. With $until the shift stays open at that hour.
     */
    private function shift(array &$c, CarbonImmutable $day, string $schedule, int $from, int $to, ?int $until): void
    {
        $morning = $schedule === 'Morning';
        $opener = $morning ? $this->morning : $c['evening'];
        $this->clock($day->setTime($from, 0));
        $waiting = app(CashCarries::class)->waiting($c['branch']);
        $books = Money::currency();
        $float = $waiting[$books] ?? 5000000;
        $foreign = [];
        foreach ($waiting as $currency => $minor) {
            if ($currency !== $books && $minor > 0) {
                $foreign[] = ['currency' => $currency, 'amount' => Money::toMajor($minor, $currency)];
            }
        }
        $scheduleId = ShiftSchedule::query()->where('branch_id', $c['branch'])->where('name', $schedule)->value('id');
        $shift = app(Shifts::class)->open($c['station']->fresh(), $opener, $float, $scheduleId, null, [], $foreign);

        // Half the crew per shift, one attendant per pump.
        $half = max(1, intdiv(count($c['crew']), 2));
        $crew = array_slice($c['crew'], $morning ? 0 : $half, $half) ?: $c['crew'];
        $byPump = [];
        $this->clock($day->setTime($from, 5));
        foreach ($c['nozzles'] as $nozzle) {
            $byPump[$nozzle->pump_id] ??= $crew[count($byPump) % count($crew)];
            app(Shifts::class)->assign($shift, $byPump[$nozzle->pump_id]->id, $nozzle->id, $opener);
            $c['meter'][$nozzle->id] = (int) $shift->readings()->where('nozzle_id', $nozzle->id)->where('kind', 'opening')->value('reading_milli');
        }

        $busy = $day->isWeekend() ? 0.8 : 1.0;
        $end = $until ?? $to;
        $taker = mt_rand(1, 2) === 1 && $morning;
        for ($hour = $from; $hour < $end; $hour++) {
            $this->clock($day->setTime($hour, 10));
            $this->pumpHour($c, $shift, $day, $hour, $busy);
            if ($hour === $from + 3 || $hour === $from + 6) {
                $this->handIns($c, $shift, $day->setTime($hour, 40), 0.8);
            }
            if ($morning && $hour === 10 && $taker) {
                $this->takeDesk($c, $shift, $day->setTime(10, 50));
            }
            if ($morning && $hour === 12 && $c['code'] === 'JUB-03' && $day->dayOfWeek === 0) {
                $this->priceChange($c, $shift, $day->setTime(12, 55));
            }
            $this->expenses($c, $shift, $day, $hour, $schedule, $until !== null);
        }

        if ($until !== null) {
            $this->waitingToday($c, $shift, $day->setTime($until, 20));

            return;
        }

        // End of dispensing: the bag is emptied, then each pump is read (the
        // metered cash posts) and whatever is left over is handed in too.
        $this->handIns($c, $shift, $day->setTime($to - 1, 25), 1.0, true);
        $this->clock($day->setTime($to - 1, 30));
        foreach (ShiftAssignment::query()->where('shift_id', $shift->id)->where('status', ShiftAssignment::ACTIVE)->get() as $assignment) {
            app(Accountability::class)->depart($assignment, $c['meter'][$assignment->nozzle_id], $this->onDuty($shift));
        }
        $c['pending'] = [];
        $this->handIns($c, $shift, $day->setTime($to - 1, 40), 1.0);

        if (! $morning) {
            $this->toSafe($c, $shift, $day->setTime($to - 1, 50));
        }
        $this->clock($day->setTime($to, 0));
        $this->closeShift($c, $shift, true);
    }

    private function pumpHour(array &$c, Shift $shift, CarbonImmutable $day, int $hour, float $busy): void
    {
        $rush = in_array($hour, [7, 8, 17, 18], true) ? 1.4 : 1.0;
        foreach ($c['nozzles'] as $nozzle) {
            $grade = (string) FuelProduct::query()->whereKey($nozzle->fuel_product_id)->value('code');
            [$low, $high] = match ($grade) {
                'AGO' => [90, 220],
                'DPK' => [15, 50],
                default => [120, 260],
            };
            $tank = $c['tanks'][$nozzle->fuel_product_id] ?? null;
            if ($tank === null) {
                continue;
            }
            $room = (int) Tank::query()->whereKey($tank->id)->value('quantity_milli') - ($c['pending'][$tank->id] ?? 0) - 800000;
            $milli = min(max(0, $room), (int) (mt_rand($low, $high) * $busy * $rush) * 1000);
            if ($milli < 5000) {
                continue;
            }
            // Credit customers are billed; the rest of the litres were paid in cash.
            $billed = 0;
            if ($grade !== 'DPK' && mt_rand(1, 100) <= 35) {
                $billed = $this->bill($c, $shift, $nozzle, $day->setTime($hour, mt_rand(12, 55)), min($milli, mt_rand(2, 12) * 10000));
            }
            $c['meter'][$nozzle->id] += $milli;
            $c['pending'][$tank->id] = ($c['pending'][$tank->id] ?? 0) + $milli - $billed;
        }
    }

    private function bill(array $c, Shift $shift, Nozzle $nozzle, CarbonImmutable $at, int $milli): int
    {
        if ($this->customers === []) {
            return 0;
        }
        $customer = $this->customers[mt_rand(0, count($this->customers) - 1)];
        $price = (int) FuelPrice::current($c['branch'], $nozzle->fuel_product_id)->selling_price_minor;
        $total = Volume::amount($milli, $price);
        if ($total > $customer->credit_limit_minor - app(Credit::class)->balance($customer->id)) {
            return 0;
        }
        $assignment = ShiftAssignment::query()->where('shift_id', $shift->id)->where('nozzle_id', $nozzle->id)->where('status', ShiftAssignment::ACTIVE)->first();
        if ($assignment === null) {
            return 0;
        }
        $vehicle = Vehicle::query()->where('customer_id', $customer->id)->inRandomOrder()->first();
        $this->clock($at);
        app(Sales::class)->record($c['station']->fresh(), $this->onDuty($shift), [
            'nozzle_id' => $nozzle->id,
            'litres' => Volume::toLitres($milli),
            'amount' => null,
            'attendant_id' => $assignment->attendant_id,
            'collected_by' => 'attendant',
            'idempotency_key' => null,
            'vehicle_plate' => $vehicle?->registration,
            'driver_name' => ['Abraham Malual', 'Samuel Lokuji', 'Moses Taban', 'John Gatkuoth', 'Daniel Ajak'][mt_rand(0, 4)],
            'payments' => [['method_id' => $c['credit']->id, 'amount' => Money::toMajor($total), 'customer_id' => $customer->id]],
        ], true);
        $this->bills++;

        return $milli;
    }

    /**
     * Attendants hand their cash to the cashier on duty, who records it
     * (no phones). $share of what they owe so far, rounded down to 10,000
     * SSP; 1.0 at the end of dispensing empties the bag exactly.
     */
    private function handIns(array &$c, Shift $shift, CarbonImmutable $at, float $share, bool $exact = false): void
    {
        $this->clock($at);
        $books = Money::currency();
        $custody = app(Custody::class);
        $cashier = $this->onDuty($shift);
        $attendants = ShiftAssignment::query()->where('shift_id', $shift->id)->pluck('attendant_id')->unique();
        foreach ($attendants as $attendantId) {
            $attendant = Attendant::query()->findOrFail($attendantId);
            $owed = $share >= 1.0 && ! $exact
                ? $custody->attendantHeld($shift->id, $attendantId, $books)
                : $this->owedSoFar($c, $shift, $attendantId) - $this->handedIn($shift, $attendantId);
            $amount = $share >= 1.0 ? $owed : (int) (floor($owed * $share / 1000000) * 1000000);
            if ($amount < ($share >= 1.0 ? 1 : 100)) {
                continue;
            }
            // Once a day at JUB-04 a driver paid in dollars: 20 USD settle shillings.
            if ($share < 1.0 && $c['code'] === 'JUB-04' && $at->hour < 12
                && app(Rates::class)->optionalSnapshot($c['branch'], 'USD', 2000)['reporting_minor'] !== null) {
                $credit = (int) app(Rates::class)->optionalSnapshot($c['branch'], 'USD', 2000)['reporting_minor'];
                if ($credit < $amount) {
                    $custody->receiveForAttendant($shift->fresh(), $attendant, 2000, 'USD', $cashier, (string) Str::uuid(), 'Driver paid in dollars', true);
                    $amount = (int) (floor(($amount - $credit) / 1000000) * 1000000);
                    if ($amount < 1) {
                        continue;
                    }
                }
            }
            $custody->receiveForAttendant($shift->fresh(), $attendant, $amount, null, $cashier, (string) Str::uuid(), $share >= 1.0 ? 'End of dispensing' : 'Bag full');
        }
    }

    private function owedSoFar(array $c, Shift $shift, string $attendantId): int
    {
        $owed = 0;
        foreach (ShiftAssignment::query()->where('shift_id', $shift->id)->where('attendant_id', $attendantId)->get() as $assignment) {
            $nozzle = Nozzle::query()->findOrFail($assignment->nozzle_id);
            $billed = (int) $shift->sales()->where('nozzle_id', $nozzle->id)->where('status', 'posted')->sum('quantity_milli');
            $cash = $c['meter'][$nozzle->id] - (int) $assignment->opening_milli - $billed;
            $owed += Volume::amount(max(0, $cash), (int) FuelPrice::current($c['branch'], $nozzle->fuel_product_id)->selling_price_minor);
        }

        return $owed;
    }

    private function handedIn(Shift $shift, string $attendantId): int
    {
        $books = Money::currency();

        return (int) $shift->hasMany(CashTransfer::class)->getQuery()
            ->where('source_type', CashTransfer::ATTENDANT)->where('source_id', $attendantId)
            ->whereIn('status', [CashTransfer::CONFIRMED, CashTransfer::DISPUTED])->get()
            ->sum(fn ($row) => $row->countsToward($books) === $books ? $row->countsFor() : 0);
    }

    /** The evening cashier takes the desk mid-morning, counting the drawer; now and then it is short. */
    private function takeDesk(array $c, Shift $shift, CarbonImmutable $at): void
    {
        $this->clock($at);
        DB::transaction(function () use ($c, $shift) {
            $locked = Shift::query()->whereKey($shift->id)->lockForUpdate()->firstOrFail();
            if ($locked->cashier_user_id === $c['evening']->id) {
                return;
            }
            $counts = [];
            foreach (collect(app(Currencies::class)->acceptedCodes($c['branch']))->push(Money::currency())->unique() as $currency) {
                $counts[$currency] = app(Cashbook::class)->drawer($shift->id, $currency);
            }
            if (mt_rand(1, 6) === 1) {
                $counts[Money::currency()] -= 500000;
            }
            app(CashierSessions::class)->handOver($locked, $c['evening'], $counts);
            $locked->forceFill(['cashier_user_id' => $c['evening']->id, 'cashier_since' => now()])->save();
        });
    }

    /** Sunday noon at JUB-03: petrol goes up, the pumps are read at the change. */
    private function priceChange(array $c, Shift $shift, CarbonImmutable $at): void
    {
        $this->clock($at);
        $product = FuelProduct::query()->where('code', 'PMS')->first();
        if ($product === null) {
            return;
        }
        $price = (int) FuelPrice::current($c['branch'], $product->id)->selling_price_minor;
        $readings = [];
        foreach ($c['nozzles'] as $nozzle) {
            if ($nozzle->fuel_product_id === $product->id) {
                $readings[$nozzle->id] = $c['meter'][$nozzle->id];
            }
        }
        app(StationSetup::class)->setPrice($c['branch'], $product, (int) (round($price * 1.04 / 10000) * 10000), $this->owner, null, $readings);
    }

    private function expenses(array $c, Shift $shift, CarbonImmutable $day, int $hour, string $schedule, bool $today): void
    {
        $cashbook = app(Cashbook::class);
        $cashier = fn () => $this->onDuty($shift);
        $spend = function (string $category, string $description, int $amount, ?string $payee = null) use ($c, $shift, $cashbook, $cashier): ?Expense {
            $row = $this->categories[$category] ?? null;
            if ($row === null) {
                return null;
            }

            return $cashbook->expense($c['branch'], $shift->fresh(), $row->name, $description, $amount, Expense::CASH, $cashier(), null, [
                'category_id' => $row->id, 'currency' => Money::currency(), 'payee' => $payee,
            ]);
        };
        // Approved by the owner 20 minutes later, then paid by the cashier.
        $decide = function (?Expense $expense, int $minute) use ($day, $hour, $cashbook, $cashier) {
            if ($expense === null || $expense->approval_status !== Expense::PENDING) {
                return;
            }
            $this->clock($day->setTime($hour, $minute));
            $cashbook->approveExpense($expense, $this->owner, 'Checked with the station');
            $this->clock($day->setTime($hour, $minute + 10));
            $cashbook->payExpense($expense, $cashier());
        };

        if ($schedule === 'Morning' && $hour === 10 && mt_rand(1, 2) === 1) {
            $this->clock($day->setTime(10, 15));
            $spend('WELF', 'Tea and mandazi for the crew', mt_rand(8, 15) * 100000, 'Mama Grace canteen');
        }
        if ($schedule === 'Morning' && $hour === 9 && $day->dayOfWeek === 1) {
            $this->clock($day->setTime(9, 5));
            $decide($spend('CLEAN', 'Detergent, rags and forecourt brooms', 2800000, 'Konyo Konyo market'), 30);
        }
        if ($schedule === 'Morning' && $hour === 11 && $c['code'] === 'JUB-05' && $day->dayOfWeek === 0) {
            // Two bulbs bought separately: each under the limit, together above it.
            foreach (['Bulbs for the canopy', 'Bulbs for the canopy (second lot)'] as $i => $description) {
                $this->clock($day->setTime(11, 10 + $i * 25));
                $spend('CLEAN', $description, 1200000, 'Juba Electricals');
            }
        }
        if ($schedule === 'Morning' && $hour === 12 && mt_rand(1, 5) === 1) {
            $this->clock($day->setTime(12, 5));
            $decide($spend('REP', 'Replaced a nozzle hose seal', 1800000, 'Pump Masters Ltd'), 25);
        }
        if ($schedule === 'Evening' && $hour === 19 && mt_rand(1, 3) === 1 && ! $today) {
            $this->clock($day->setTime(19, 5));
            $decide($spend('GEN', 'Diesel for the generator (60 L)', mt_rand(25, 30) * 1000000, 'Station AGO tank'), 25);
        }
        if ($schedule === 'Evening' && $hour === 16 && $c['code'] === 'JUB-02' && $day->dayOfWeek === 6) {
            // A tea receipt entered twice: paid, then reversed by the owner.
            $this->clock($day->setTime(16, 10));
            $double = $spend('WELF', 'Tea for the crew (entered twice)', 900000, 'Mama Grace canteen');
            if ($double !== null && $double->payment_status === Expense::PAID) {
                $this->clock($day->setTime(16, 40));
                $cashbook->reverseExpense($double, $this->owner, 'Same receipt entered twice');
            }
        }
    }

    /** Today: the evening shift stays open with things for the manager. */
    private function waitingToday(array $c, Shift $shift, CarbonImmutable $at): void
    {
        $this->clock($at);
        $this->handIns($c, $shift, $at, 0.6);
        $this->clock($at->addMinutes(10));
        if (isset($this->categories['GEN'])) {
            app(Cashbook::class)->expense($c['branch'], $shift->fresh(), $this->categories['GEN']->name, 'Diesel for the generator tonight', 2700000, Expense::CASH, $this->onDuty($shift), null, [
                'category_id' => $this->categories['GEN']->id, 'currency' => Money::currency(), 'payee' => 'Station AGO tank',
            ]);
        }
        if (mt_rand(1, 2) === 1) {
            $sale = $shift->sales()->where('status', 'posted')->where('source', '!=', 'metered')->inRandomOrder()->first();
            if ($sale !== null) {
                $this->clock($at->addMinutes(20));
                app(SaleReversals::class)->request($sale, SaleReversal::DUPLICATE, 'Bill keyed twice on the handheld', $this->onDuty($shift));
            }
        }
    }

    private function toSafe(array $c, Shift $shift, CarbonImmutable $at): void
    {
        if ($c['safe'] === null) {
            return;
        }
        $this->clock($at);
        $drawer = app(Cashbook::class)->drawer($shift->id);
        $amount = (int) (floor($drawer * 0.75 / 1000000) * 1000000);
        if ($amount < 1) {
            return;
        }
        $from = $this->onDuty($shift);
        if ($c['safe']->custodian_user_id === $from->id) {
            return;
        }
        $transfer = app(Custody::class)->submitToSafe($shift->fresh(), $c['safe'], $amount, null, $from, (string) Str::uuid(), 'Evening cash to the safe');
        $custodian = $c['safe']->custodian_user_id === null ? $this->owner : User::query()->findOrFail($c['safe']->custodian_user_id);
        $this->clock($at->addMinutes(4));
        app(Custody::class)->confirm($transfer, $amount, $custodian);
    }

    private function closeShift(array $c, Shift $shift, bool $live): void
    {
        $shifts = app(Shifts::class);
        $books = Money::currency();
        $closings = [];
        foreach ($shift->readings()->where('kind', 'opening')->get() as $opening) {
            $closings[] = ['nozzle_id' => $opening->nozzle_id, 'reading' => Volume::toLitres($c['meter'][$opening->nozzle_id] ?? $opening->reading_milli)];
        }
        foreach (ShiftAssignment::query()->where('shift_id', $shift->id)->where('status', ShiftAssignment::ACTIVE)->get() as $assignment) {
            app(Accountability::class)->depart($assignment, $c['meter'][$assignment->nozzle_id] ?? (int) $assignment->opening_milli, $this->onDuty($shift));
        }
        $short = $live && mt_rand(1, 10) === 1 ? mt_rand(1, 3) * 500000 : 0;
        $foreign = [];
        foreach (app(Currencies::class)->acceptedCodes($c['branch']) as $currency) {
            if ($currency !== $books) {
                $foreign[] = ['currency' => $currency, 'amount' => Money::toMajor(app(Cashbook::class)->drawer($shift->id, $currency), $currency)];
            }
        }
        $shifts->submit($shift->fresh(), $this->onDuty($shift), Money::toMajor(app(Cashbook::class)->drawer($shift->id) - $short), $closings, [],
            $short > 0 ? 'Drawer short: change given in error at the rush' : null, $foreign);
        $this->clock(CarbonImmutable::now(self::TZ)->addMinutes(40));
        $shifts->review($shift->fresh(), $this->owner);
        $shifts->approve($shift->fresh(), $this->owner, 'Checked against the meters and the drawer count.');
    }

    /* ----------------------------------------------------- around the day */

    private function deliveries(array &$c, CarbonImmutable $day): void
    {
        foreach ($c['tanks'] as $tank) {
            $tank = $tank->fresh();
            if ($tank->quantity_milli >= $tank->reorder_milli) {
                continue;
            }
            $litres = (int) (floor(($tank->safe_fill_milli - $tank->quantity_milli) / 1000000) * 1000) - 1000;
            if ($litres < 2000) {
                continue;
            }
            $product = FuelProduct::query()->findOrFail($tank->fuel_product_id);
            $cost = (int) (round((int) FuelPrice::current($c['branch'], $product->id)->selling_price_minor * 0.87 / 10000) * 10000);
            $supplier = Supplier::query()->where('active', true)->inRandomOrder()->first() ?? throw new \RuntimeException('No supplier.');
            $this->clock($day->setTime(5, 10));
            $order = app(Purchasing::class)->order($c['branch'], $supplier, [[
                'fuel_product_id' => $product->id, 'litres' => (string) $litres, 'unit_cost' => Money::toMajor($cost),
            ]], $day->toDateString(), 'Tank below reorder level', $this->owner)->load('lines');
            $declared = $litres * 1000;
            $measured = $declared - mt_rand(0, 60) * 1000;
            $deliveries = app(Deliveries::class);
            $this->clock($day->setTime(5, 20));
            $receipt = $deliveries->start($c['branch'], $supplier, [
                'tank_id' => $tank->id,
                'declared' => Volume::toLitres($declared),
                'before' => Volume::toLitres($tank->quantity_milli),
                'unit_cost' => Money::toMajor($cost),
                'tanker' => 'SSD '.mt_rand(100, 999).' '.chr(mt_rand(65, 90)).chr(mt_rand(65, 90)),
                'driver' => ['Abraham Malual', 'Samuel Lokuji', 'Moses Taban'][mt_rand(0, 2)],
                'supplier_reference' => 'WB-'.mt_rand(40000, 49999),
                'idempotency_key' => null,
                'purchase_line_id' => $order->lines->first()->id,
            ], $this->morning);
            $deliveries->complete($receipt, Volume::toLitres($tank->quantity_milli + $measured), null, $this->morning);
            $deliveries->approve($receipt, $this->owner, 'Waybill checked against the dips.');
        }
    }

    private function dip(array $c): void
    {
        foreach ($c['tanks'] as $tank) {
            $book = (int) $tank->fresh()->quantity_milli;
            $variance = (int) ($book * mt_rand(-20, 5) / 10000);
            app(TankLedger::class)->measure($tank, max(0, intdiv($book + $variance, 1000) * 1000), $this->morning, null, 'Morning dip');
        }
    }

    private function attendance(array $c, CarbonImmutable $day): void
    {
        foreach (array_merge($c['crew'], $c['support']) as $person) {
            $roll = mt_rand(1, 100);
            $status = $roll <= 4 ? 'absent' : ($roll <= 12 ? 'late' : 'present');
            app(Staff::class)->mark($c['branch'], $person, $day->toDateString(), $status, $status === 'late' ? 'Transport' : null, $this->morning);
        }
    }

    /** Monday: the safe goes to the bank. At JUB-02 the bank refuses the slip and the cash comes back. */
    private function deposit(array $c, CarbonImmutable $at): void
    {
        if ($c['safe'] === null) {
            return;
        }
        $custody = app(Custody::class);
        $held = $custody->safeBalance($c['safe'], null);
        $amount = (int) (floor($held * 0.9 / 10000000) * 10000000);
        if ($amount < 1) {
            return;
        }
        $at = $at->hour < 6 ? $at->setTime(5, 50) : $at;
        $this->clock($at);
        $deposit = $custody->prepareDeposit($c['safe'], 'DEP-'.mt_rand(100000, 999999), $amount, null, $at->toDateString(), null, $this->owner, (string) Str::uuid(), 'Equity Bank');
        $custody->submitDeposit($deposit, $this->owner);
        $this->clock($at->addMinutes(5));
        if ($c['code'] === 'JUB-02') {
            $custody->rejectDeposit($deposit, $this->morning, 'Slip total did not match the bank count; cash brought back');
            $this->clock($at->addMinutes(8));
            $custodian = $c['safe']->custodian_user_id === null ? $this->owner : User::query()->findOrFail($c['safe']->custodian_user_id);
            if ($custodian->id !== $this->morning->id) {
                $custody->confirmReturn($deposit->fresh(), $amount, $custodian);
            }

            return;
        }
        $custody->confirmDeposit($deposit, $this->morning);
    }

    /* ------------------------------------------------------------ helpers */

    private function onDuty(Shift $shift): User
    {
        return User::query()->findOrFail(Shift::query()->whereKey($shift->id)->value('cashier_user_id') ?? $shift->opened_by);
    }

    /** One transaction per step; the demo's events never reach Finance. */
    private function step(callable $work): void
    {
        DB::transaction(function () use ($work) {
            $work();
            DB::table('platform_outbox')->where('organization_id', $this->organization)->where('status', 'pending')
                ->where('created_at', '<=', Carbon::now())->delete();
        });
    }

    private function clock(?CarbonImmutable $at): void
    {
        Carbon::setTestNow($at);
        CarbonImmutable::setTestNow($at);
    }
}
