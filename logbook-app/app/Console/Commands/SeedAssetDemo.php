<?php

namespace App\Console\Commands;

use App\Http\Controllers\ResourceController;
use App\Logbook\AllocationPolicy;
use App\Logbook\Assignments;
use App\Logbook\Classification;
use App\Logbook\Handovers;
use App\Logbook\MaintenanceWork;
use App\Logbook\Models\AssetHandover;
use App\Logbook\Models\Branch;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Person;
use App\Logbook\Models\ResourceAssignment;
use App\Logbook\Models\ResourceSubcategory;
use App\Logbook\Organization;
use App\Logbook\Transfers;
use App\Logbook\Verifications;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Miles\PlatformClient\Api\Organization as PlatformOrganization;
use Miles\PlatformClient\Tenancy\CurrentTenant;
use RuntimeException;
use Throwable;

/**
 * A sales demonstration of Miles Assets Management System (ADR-0039/0040) in one
 * workspace: three branches with offices and stores, departments, staff,
 * the ICT category set, about forty assets with their specifications,
 * office, staff and store assignments with handover forms, allocation
 * rules, transfers in every stage, a repair, a return and a verification
 * count. Fictional people and places only.
 *
 * Everything goes through the app's own services, so the movements,
 * handovers and audit trail are what real use leaves. Demo staff are
 * records without logins; three demo users (emails at
 * demo.miles.invalid, unknown to Central, unable to sign in) play the
 * asset officer, the approver and a branch storekeeper so that separation
 * of duties is respected. The workspace must have no assets yet; the audit
 * trail is append-only, so the data stays once seeded. Use a workspace kept
 * for demonstrations.
 */
class SeedAssetDemo extends Command
{
    protected $signature = 'logbook:asset-demo
        {organization : The organization id of a demonstration workspace}
        {--name= : Its display name (default: the workspace\'s)}
        {--slug=demo : Its slug}
        {--timezone=Africa/Juba : Its time zone}
        {--currency=USD : Purchase cost currency}
        {--dry-run : Do everything, then roll it back}
        {--production : Allow running in production (a demonstration workspace only)}';

    protected $description = 'Seed a demonstration workspace with Asset Management data';

    private const DEMO_DOMAIN = 'demo.miles.invalid';

    private bool $seeding = false;

    private User $owner;

    /** @var array<string, User> */
    private array $users = [];

    /** @var array<string, Person> */
    private array $staff = [];

    /** @var array<string, Branch> */
    private array $branches = [];

    /** @var array<string, Location> */
    private array $places = [];

    /** @var array<string, LogResource> */
    private array $assets = [];

    public function handle(CurrentTenant $tenant): int
    {
        if (app()->environment('production') && ! $this->option('production')) {
            $this->error('In production, pass --production, and only for a workspace kept for demonstrations.');

            return self::FAILURE;
        }
        $organizationId = (string) $this->argument('organization');
        $workspace = Workspace::query()->withoutGlobalScopes()->where('organization_id', $organizationId)->first();
        $organization = new PlatformOrganization(
            id: $organizationId,
            slug: (string) $this->option('slug'),
            displayName: (string) ($this->option('name') ?: ($workspace->display_name ?? 'Demo workspace')),
            status: 'active',
            countryCode: null,
            defaultCurrency: (string) $this->option('currency'),
            timezone: (string) $this->option('timezone'),
        );

        // Every permission during the run (the demo plays each role in turn); no queued notices.
        $this->seeding = true;
        Gate::before(function () {
            return $this->seeding ? true : null;
        });
        $bus = Bus::getFacadeRoot();
        Bus::fake();
        $dry = (bool) $this->option('dry-run');
        try {
            DB::beginTransaction();
            $tenant->run($organization, fn () => $this->seed());
            $dry ? DB::rollBack() : DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            $this->error($e->getMessage().' ('.basename($e->getFile()).':'.$e->getLine().')');

            return self::FAILURE;
        } finally {
            $this->seeding = false;
            Bus::swap($bus);
            Auth::logout();
        }
        $this->info($dry ? 'Dry run: everything worked and was rolled back.' : 'Asset Management demo seeded.');

        return self::SUCCESS;
    }

    private function seed(): void
    {
        $owner = WorkspaceMember::query()->with('user')->get()->map(fn (WorkspaceMember $m) => $m->user)
            ->first(fn (?User $u) => $u !== null && ! str_ends_with($u->email, '@'.self::DEMO_DOMAIN));
        if (! $owner instanceof User) {
            throw new RuntimeException('Open the app in this workspace once first: the demo is made by its first member.');
        }
        if (LogResource::query()->where('kind', 'asset')->exists()) {
            throw new RuntimeException('This workspace already has assets: use a workspace kept for demonstrations.');
        }
        $this->owner = $owner;
        $this->as($owner);

        $this->line('Organization: branches, departments, offices, stores, staff…');
        $this->organization();
        $this->line('Categories, rules and assets…');
        Classification::applyPreset($owner);
        $this->rules();
        $this->register();
        $this->line('Assignments, handovers, transfers, repairs and a count…');
        $this->assign();
        $this->operations();
        $this->table(['What', 'How many'], [
            ['Branches', Branch::query()->count()], ['Offices and stores', Location::query()->whereIn('kind', ['office', 'store'])->count()],
            ['Staff', Person::query()->count()], ['Assets', LogResource::query()->where('kind', 'asset')->count()],
            ['Assignments', ResourceAssignment::query()->where('role', 'custodian')->count()],
        ]);
    }

    private function organization(): void
    {
        $main = Organization::ensure($this->owner);
        $this->branches['JUB'] = Organization::saveBranch($main, ['name' => 'Juba head office', 'code' => 'JUB', 'city' => 'Juba', 'country' => 'South Sudan'], $this->owner);
        foreach (['WAU' => 'Wau', 'MAL' => 'Malakal'] as $code => $city) {
            $this->branches[$code] = Organization::saveBranch(null, ['name' => "{$city} field office", 'code' => $code, 'city' => $city, 'country' => 'South Sudan'], $this->owner);
        }
        $departments = [];
        foreach (['ICT' => 'ICT', 'FIN' => 'Finance', 'PRG' => 'Programmes', 'ADM' => 'Administration', 'LOG' => 'Logistics'] as $code => $name) {
            $departments[$code] = Organization::saveDepartment(null, ['name' => $name, 'code' => $code, 'branch_id' => $this->branches['JUB']->id], $this->owner)->id;
        }

        // Three demo users play the asset officer, the approver and Wau's storekeeper.
        foreach (['officer' => 'Akol Mayen', 'approver' => 'Nyandeng Garang', 'storekeeper' => 'Lual Deng'] as $key => $name) {
            $user = new User;
            $user->forceFill(['id' => (string) Str::uuid7(), 'name' => $name, 'email' => Str::slug($name, '.').'@'.self::DEMO_DOMAIN])->save();
            WorkspaceMember::query()->create(['user_id' => $user->id, 'last_seen_at' => now()]);
            $this->users[$key] = $user;
        }

        $people = [
            // key => [name, employee id, job title, branch, department]
            'director' => ['Nyandeng Garang', 'E-1001', 'Country Director', 'JUB', 'ADM', 'approver'],
            'finmgr' => ['Rose Kiden', 'E-1002', 'Finance Manager', 'JUB', 'FIN', null],
            'accountant' => ['Daniel Ladu', 'E-1003', 'Accountant', 'JUB', 'FIN', null],
            'ictlead' => ['Akol Mayen', 'E-1004', 'ICT Officer', 'JUB', 'ICT', 'officer'],
            'ictassist' => ['Stella Achol', 'E-1005', 'ICT Assistant', 'JUB', 'ICT', null],
            'progmgr' => ['Peter Malual', 'E-1006', 'Programme Manager', 'JUB', 'PRG', null],
            'meofficer' => ['Agnes Nyibol', 'E-1007', 'M&E Officer', 'JUB', 'PRG', null],
            'admin' => ['Joseph Wani', 'E-1008', 'Administration Officer', 'JUB', 'ADM', null],
            'logistician' => ['Martha Ayen', 'E-1009', 'Logistics Officer', 'JUB', 'LOG', null],
            'driver' => ['Simon Lokuji', 'E-1010', 'Driver', 'JUB', 'LOG', null],
            'waulead' => ['Mary Akech', 'E-2001', 'Field Coordinator', 'WAU', 'PRG', null],
            'waustore' => ['Lual Deng', 'E-2002', 'Storekeeper', 'WAU', 'LOG', 'storekeeper'],
            'waufield' => ['Gabriel Ukwac', 'E-2003', 'Field Officer', 'WAU', 'PRG', null],
            'mallead' => ['James Gatluak', 'E-3001', 'Field Coordinator', 'MAL', 'PRG', null],
            'malfield' => ['Rebecca Nyakuoth', 'E-3002', 'Field Officer', 'MAL', 'PRG', null],
            'leaver' => ['Thomas Ochan', 'E-1011', 'Finance Assistant', 'JUB', 'FIN', null],
        ];
        foreach ($people as $key => [$name, $employee, $title, $branch, $department, $user]) {
            $this->staff[$key] = Person::query()->create([
                'name' => $name, 'employee_id' => $employee, 'job_title' => $title, 'branch_id' => $this->branches[$branch]->id,
                'department_id' => $departments[$department], 'employment_status' => $key === 'leaver' ? 'resigned' : 'active',
                'user_id' => $user !== null ? $this->users[$user]->id : null,
                'email' => Str::slug($name, '.').'@'.self::DEMO_DOMAIN, 'started_on' => CarbonImmutable::now()->subYears(2)->toDateString(),
            ]);
        }

        $place = fn (string $key, string $kind, string $name, string $branch, ?string $responsible, array $more = []) => $this->places[$key] = Organization::savePlace(null, $kind, [
            'name' => $name, 'code' => strtoupper($key), 'branch_id' => $this->branches[$branch]->id,
            'responsible_person_id' => $responsible !== null ? $this->staff[$responsible]->id : null, ...$more,
        ], $this->owner);
        $place('fin', 'office', 'Finance office', 'JUB', 'finmgr', ['office_type' => 'department', 'building' => 'Main building', 'floor' => '1']);
        $place('ict', 'office', 'ICT office', 'JUB', 'ictlead', ['office_type' => 'department', 'building' => 'Main building', 'floor' => 'Ground']);
        $place('cd', 'office', "Country Director's office", 'JUB', 'director', ['building' => 'Main building', 'floor' => '1']);
        $place('meet', 'office', 'Meeting room', 'JUB', 'admin', ['building' => 'Main building', 'floor' => 'Ground']);
        $place('srv', 'office', 'Server room', 'JUB', 'ictlead', ['building' => 'Main building', 'room' => 'G04']);
        $place('jst', 'store', 'Juba central store', 'JUB', 'logistician');
        $place('wau', 'office', 'Wau field office', 'WAU', 'waulead');
        $place('wst', 'store', 'Wau store', 'WAU', 'waustore');
        $place('mal', 'office', 'Malakal field office', 'MAL', 'mallead');
        $place('mst', 'store', 'Malakal store', 'MAL', 'mallead');
        foreach (['finmgr' => 'fin', 'accountant' => 'fin', 'ictlead' => 'ict', 'ictassist' => 'ict', 'director' => 'cd', 'waulead' => 'wau', 'waufield' => 'wau', 'mallead' => 'mal', 'malfield' => 'mal'] as $who => $office) {
            $this->staff[$who]->forceFill(['office_id' => $this->places[$office]->id])->save();
        }
    }

    private function rules(): void
    {
        foreach ([['Laptops', 'One laptop each'], ['Mobile Phones', 'One work phone each']] as [$sub, $name]) {
            $subcategory = ResourceSubcategory::query()->where('name', $sub)->firstOrFail();
            AllocationPolicy::create(['category_id' => $subcategory->category_id, 'subcategory_id' => $subcategory->id, 'name' => $name, 'max_active' => 1,
                'allow_exceptions' => true, 'notes' => 'Organization rule: more only with an approved exception.'], $this->owner);
        }
    }

    private function register(): void
    {
        $currency = (string) $this->option('currency');
        $add = function (string $code, string $name, string $sub, string $place, array $more = [], array $specs = []) use ($currency) {
            $subcategory = ResourceSubcategory::query()->with('category')->where('name', $sub)->firstOrFail();
            $location = $this->places[$place];
            $input = [
                'code' => $code, 'name' => $name, 'type' => $subcategory->name, 'category_id' => $subcategory->category_id, 'subcategory_id' => $subcategory->id,
                'kind' => 'asset', 'branch_id' => $location->branch_id, 'location_id' => $location->id, 'ownership_type' => 'owned', 'condition' => 'good',
                'purchase_currency' => isset($more['purchase_cost']) ? $currency : null,
                'metadata' => array_map(fn ($label, $value) => ['label' => $label, 'value' => (string) $value], array_keys($specs), $specs),
                ...$more,
            ];
            $this->assets[$code] = app(ResourceController::class)->registerImported(array_filter($input, fn ($v) => $v !== null), $this->owner, 'DEMO');
        };
        $laptop = ['Processor' => 'Intel Core i7-1365U', 'RAM' => 16, 'Storage capacity' => 512, 'Storage type' => 'SSD', 'Operating system' => 'Windows 11 Pro', 'Screen size' => 14];
        $n = 0;
        foreach ([['jst', 9], ['wst', 3], ['mst', 2]] as [$store, $count]) {
            for ($i = 0; $i < $count; $i++) {
                $n++;
                $model = $n % 2 === 0 ? ['Dell', 'Latitude 5440'] : ['HP', 'EliteBook 840 G10'];
                $add(sprintf('LAP-%03d', $n), "{$model[0]} {$model[1]}", 'Laptops', $store, [
                    'manufacturer' => $model[0], 'model' => $model[1], 'serial_number' => strtoupper(Str::random(10)),
                    'acquired_on' => CarbonImmutable::now()->subMonths(4 + $n)->toDateString(), 'purchase_cost' => $n % 2 === 0 ? '1180' : '1320',
                    'warranty_expires_on' => CarbonImmutable::now()->addMonths(30 - $n)->toDateString(), 'supplier' => 'Juba Computer Centre',
                ], $laptop);
            }
        }
        for ($i = 1; $i <= 6; $i++) {
            $add(sprintf('PHN-%03d', $i), 'Samsung Galaxy A35', 'Mobile Phones', $i <= 4 ? 'jst' : 'wst', ['manufacturer' => 'Samsung', 'model' => 'Galaxy A35',
                'serial_number' => strtoupper(Str::random(10)), 'purchase_cost' => '320'], ['IMEI' => '35'.random_int(1000000000000, 9999999999999)]);
        }
        $add('DSK-001', 'Dell OptiPlex 7010', 'Desktops', 'fin', ['manufacturer' => 'Dell', 'model' => 'OptiPlex 7010', 'purchase_cost' => '950'], ['Processor' => 'Intel Core i5-13500', 'RAM' => 16, 'Storage capacity' => 512]);
        $add('DSK-002', 'Dell OptiPlex 7010', 'Desktops', 'fin', ['manufacturer' => 'Dell', 'model' => 'OptiPlex 7010', 'purchase_cost' => '950'], ['Processor' => 'Intel Core i5-13500', 'RAM' => 16, 'Storage capacity' => 512]);
        $add('PRN-001', 'HP LaserJet Pro M404dn', 'Printers', 'fin', ['manufacturer' => 'HP', 'model' => 'LaserJet Pro M404dn', 'purchase_cost' => '420']);
        $add('PRN-002', 'Canon imageRUNNER 2425', 'Photocopiers', 'meet', ['manufacturer' => 'Canon', 'model' => 'imageRUNNER 2425', 'purchase_cost' => '2100']);
        $add('PRN-003', 'HP LaserJet Pro M404dn', 'Printers', 'wau', ['manufacturer' => 'HP', 'model' => 'LaserJet Pro M404dn', 'purchase_cost' => '420']);
        $add('SRV-001', 'Dell PowerEdge R450', 'Servers', 'srv', ['manufacturer' => 'Dell', 'model' => 'PowerEdge R450', 'purchase_cost' => '5400'], ['Processor' => 'Intel Xeon Silver 4310', 'RAM' => 64, 'Storage capacity' => 4000, 'Management IP address' => '10.10.0.5']);
        $add('NSW-001', 'Cisco Catalyst 1000-24P', 'Switches', 'srv', ['manufacturer' => 'Cisco', 'model' => 'C1000-24P', 'purchase_cost' => '1450'], ['Number of ports' => 24, 'Port speed' => '1 Gbps', 'PoE capability' => 'yes', 'Management IP address' => '10.10.0.2']);
        $add('NSW-002', 'Cisco Catalyst 1000-8P', 'Switches', 'wau', ['manufacturer' => 'Cisco', 'model' => 'C1000-8P', 'purchase_cost' => '640'], ['Number of ports' => 8, 'Port speed' => '1 Gbps', 'PoE capability' => 'yes']);
        $add('RTR-001', 'MikroTik RB4011', 'Routers', 'srv', ['manufacturer' => 'MikroTik', 'model' => 'RB4011', 'purchase_cost' => '230']);
        $add('UPS-001', 'APC Smart-UPS 3000', 'UPS', 'srv', ['manufacturer' => 'APC', 'model' => 'SMT3000I', 'purchase_cost' => '1650'], ['Power rating' => 3000, 'Battery capacity' => 9]);
        $add('UPS-002', 'APC Back-UPS 1500', 'UPS', 'jst', ['manufacturer' => 'APC', 'model' => 'BX1500', 'purchase_cost' => '240'], ['Power rating' => 1500]);
        $add('AC-001', 'LG Dual Inverter 18000 BTU', 'Air Conditioners', 'fin', ['manufacturer' => 'LG', 'purchase_cost' => '780'], ['Cooling capacity' => 18000, 'Power rating' => 1650, 'Refrigerant type' => 'R32']);
        $add('AC-002', 'LG Dual Inverter 24000 BTU', 'Air Conditioners', 'srv', ['manufacturer' => 'LG', 'purchase_cost' => '980'], ['Cooling capacity' => 24000, 'Power rating' => 2200, 'Refrigerant type' => 'R32']);
        $add('GEN-001', 'Perkins 60 kVA generator', 'Generators', 'jst', ['manufacturer' => 'Perkins', 'purchase_cost' => '18500'], ['Power capacity' => 60, 'Fuel type' => 'Diesel', 'Running hours' => 4120]);
        $add('VEH-001', 'Toyota Land Cruiser 79', 'Cars', 'jst', ['manufacturer' => 'Toyota', 'model' => 'Land Cruiser 79', 'purchase_cost' => '62000']);
        $add('DSKF-001', 'Office desk', 'Desks', 'cd', ['purchase_cost' => '260'], ['Material' => 'Wood', 'Color' => 'Walnut']);
        $add('CHR-001', 'Executive chair', 'Chairs', 'cd', ['purchase_cost' => '190'], ['Material' => 'Mesh']);
        $add('CHR-002', 'Meeting chair', 'Chairs', 'meet', ['purchase_cost' => '70'], ['Material' => 'Fabric']);
    }

    private function assign(): void
    {
        $days = fn (int $n) => CarbonImmutable::now()->subDays($n)->toDateString();
        $issue = function (string $code, string $type, string $target, int $daysAgo, array $more = []) use ($days): ResourceAssignment {
            return Assignments::makeCustodian($this->assets[$code], ['target_type' => $type, 'target_id' => $target, 'starts_on' => $days($daysAgo), 'condition' => 'good', ...$more], $this->owner);
        };
        $person = fn (string $key) => $this->staff[$key]->user_id !== null ? ['user', (string) $this->staff[$key]->user_id] : ['person', $this->staff[$key]->id];

        // Office assets: the office holds them, a named custodian answers for them.
        foreach (['DSK-001' => 'fin', 'DSK-002' => 'fin', 'PRN-001' => 'fin', 'PRN-002' => 'meet', 'SRV-001' => 'srv', 'NSW-001' => 'srv', 'RTR-001' => 'srv',
            'UPS-001' => 'srv', 'AC-001' => 'fin', 'AC-002' => 'srv', 'DSKF-001' => 'cd', 'CHR-001' => 'cd', 'CHR-002' => 'meet', 'PRN-003' => 'wau', 'NSW-002' => 'wau'] as $code => $office) {
            $issue($code, 'location', $this->places[$office]->id, 60);
        }
        // Spares in their stores: unallocated, held by the store.
        foreach (['UPS-002', 'GEN-001', 'VEH-001', 'PHN-005', 'PHN-006'] as $code) {
            $issue($code, 'location', (string) $this->assets[$code]->location_id, 90);
        }
        // Personal laptops and phones, one each.
        $laptops = ['LAP-001' => 'finmgr', 'LAP-002' => 'accountant', 'LAP-003' => 'ictlead', 'LAP-004' => 'ictassist', 'LAP-005' => 'progmgr',
            'LAP-006' => 'meofficer', 'LAP-007' => 'director', 'LAP-010' => 'waulead', 'LAP-011' => 'waufield', 'LAP-013' => 'mallead'];
        foreach ($laptops as $code => $who) {
            [$type, $id] = $person($who);
            $issue($code, $type, $id, 45, ['accessories' => 'Charger, Laptop bag']);
        }
        foreach (['PHN-001' => 'director', 'PHN-002' => 'finmgr', 'PHN-003' => 'logistician', 'PHN-004' => 'driver'] as $code => $who) {
            [$type, $id] = $person($who);
            $issue($code, $type, $id, 40, ['accessories' => 'Charger']);
        }
        // Signed paper forms recorded for most; two still waiting for their holder.
        $waiting = AssetHandover::query()->where('kind', 'issue')->whereNull('holder_acknowledged_at')->orderBy('reference')->get();
        foreach ($waiting->slice(2) as $handover) {
            Handovers::recordPaper($handover, $this->owner, 'Signed form filed in the ICT handover binder.');
        }
    }

    private function operations(): void
    {
        $officer = $this->users['officer'];
        $approver = $this->users['approver'];
        $storekeeper = $this->users['storekeeper'];

        // A laptop coming back damaged, received at the central store.
        $custody = ResourceAssignment::query()->where('log_resource_id', $this->assets['LAP-006']->id)->where('role', 'custodian')->whereNull('ends_on')->firstOrFail();
        $this->as($officer);
        $return = Handovers::startReturn($custody, ['return_location_id' => $this->places['jst']->id, 'condition' => 'poor', 'damaged' => true,
            'faults' => 'Cracked screen hinge', 'accessories' => 'Charger', 'missing_accessories' => 'Laptop bag', 'remarks' => 'Returned for repair'], $officer);
        $this->as($this->owner);
        Handovers::receive($return, $this->owner, 'Checked at the store: screen hinge cracked.');

        // Transfers: one received in Wau, one on the road to Malakal, one waiting for approval.
        $move = function (string $code, string $to, string $reason) use ($officer, $approver) {
            $this->as($officer);
            $transfer = Transfers::request($this->assets[$code], ['to_type' => 'location', 'to_id' => $this->places[$to]->id, 'to_location_id' => $this->places[$to]->id, 'reason' => $reason], $officer);
            $this->as($approver);

            return Transfers::approve($transfer, $approver, 'Approved by the Country Director.');
        };
        $toWau = $move('LAP-008', 'wst', 'Replacement stock for the Wau field team');
        $this->as($officer);
        Transfers::dispatch([$toWau->id], ['carrier' => 'Logistics truck, driver Simon Lokuji', 'expected_arrival_on' => CarbonImmutable::now()->addDay()->toDateString(), 'dispatch_condition' => 'good'], $officer);
        $this->as($storekeeper);
        Transfers::receive($toWau->fresh() ?? $toWau, $storekeeper, 'good', 'Received with charger.');

        $toMalakal = $move('LAP-009', 'mst', 'New field officer starting in Malakal');
        $this->as($officer);
        Transfers::dispatch([$toMalakal->id], ['carrier' => 'UNHAS cargo, waybill 44821', 'expected_arrival_on' => CarbonImmutable::now()->addDays(3)->toDateString(), 'dispatch_condition' => 'good'], $officer);
        Transfers::request($this->assets['UPS-002'], ['to_type' => 'location', 'to_id' => $this->places['wau']->id, 'to_location_id' => $this->places['wau']->id,
            'reason' => 'Power backup for the Wau office router'], $officer);

        // The server room air conditioner under repair.
        $this->as($officer);
        $repair = MaintenanceWork::request(['resource_id' => $this->assets['AC-002']->id, 'title' => 'Not cooling: gas leak suspected', 'priority' => 'high',
            'description' => 'Server room temperature at 31 °C since Monday.'], $officer);
        $this->as($this->owner);
        $repair = MaintenanceWork::approve($repair, $this->owner, 'Call the contracted technician today.');
        $repair = MaintenanceWork::assign($repair->fresh() ?? $repair, $this->owner, null, 'CoolTech Services Juba', CarbonImmutable::now()->addDays(2)->toDateString());
        MaintenanceWork::start($repair->fresh() ?? $repair, $this->owner);

        // A verification count in Wau: one asset found, one not found yet.
        $this->as($officer);
        $count = Verifications::start(['title' => 'Wau quarterly count', 'branch_id' => $this->branches['WAU']->id, 'due_on' => CarbonImmutable::now()->addDays(5)->toDateString()], $officer);
        $items = $count->items()->with('resource')->get()->keyBy(fn ($item) => $item->resource->code);
        if ($items->has('PRN-003')) {
            Verifications::check($count, $items['PRN-003'], ['result' => 'found', 'condition' => 'good'], $officer);
        }
        if ($items->has('LAP-011')) {
            Verifications::check($count, $items['LAP-011'], ['result' => 'missing', 'note' => 'Not in the office; the field officer is travelling to Kuajok.'], $officer);
        }
        $this->as($this->owner);
    }

    private function as(User $user): void
    {
        Auth::setUser($user);
    }
}
