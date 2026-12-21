<?php

namespace App\Console\Commands;

use App\Enums\AccountType;
use App\Enums\BankKind;
use App\Finance\Budgets;
use App\Finance\ChartOfAccounts;
use App\Finance\Currencies;
use App\Finance\DonorLayouts;
use App\Finance\Grants;
use App\Finance\Ledger;
use App\Finance\Payables;
use App\Finance\Payroll\Allocations;
use App\Finance\Payroll\Runs;
use App\Finance\Payroll\Staff;
use App\Finance\Periods;
use App\Finance\Withholding;
use App\Models\Account;
use App\Models\Budget;
use App\Models\DimensionValue;
use App\Models\Donor;
use App\Models\FiscalYear;
use App\Models\Grant;
use App\Models\PayrollRun;
use App\Models\StatutoryRule;
use App\Models\Supplier;
use App\Models\TaxCode;
use App\Models\User;
use App\Models\WithholdingRate;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Miles\PlatformClient\Api\Organization;
use Miles\PlatformClient\Tenancy\CurrentTenant;

/**
 * Demo books for an NGO in South Sudan (RFQ 5.5.11, 5.9.06, 5.15.08): an NGO chart,
 * Juba HQ and two field offices, two donors with grants in EUR and USD, SSP and USD rates,
 * placeholder tax, withholding and payroll rates labelled "set by E-CASS", and one month of
 * transactions made through the application's own services, so the books balance.
 * Never run automatically; outside APP_ENV=local it needs --force.
 */
class SeedEcassDemo extends Command
{
    protected $signature = 'finance:demo-ecass
        {organization : The workspace display name or organization id}
        {--month= : The month to fill, as YYYY-MM (default: last month)}
        {--force : Run outside APP_ENV=local}';

    protected $description = 'Load demo books for an NGO in South Sudan (placeholder rates, labelled "set by E-CASS")';

    private const LABEL = 'set by E-CASS';

    public function handle(CurrentTenant $tenant): int
    {
        if (! app()->environment('local') && ! $this->option('force')) {
            $this->components->error('Outside APP_ENV=local, finance:demo-ecass needs --force. It writes demo transactions into the books.');

            return self::FAILURE;
        }
        $name = (string) $this->argument('organization');
        $workspace = Workspace::acrossTenants()
            ->where(fn ($query) => Str::isUuid($name) ? $query->where('organization_id', $name) : $query->where('display_name', $name))
            ->first();
        if ($workspace === null) {
            $this->components->error("No Finance workspace called {$name}. Open Finance in the workspace first.");

            return self::FAILURE;
        }
        $organization = Organization::fromArray([
            'id' => $workspace->organization_id, 'slug' => (string) $workspace->organization_id, 'display_name' => $workspace->display_name,
            'status' => 'active', 'default_currency' => $workspace->currency, 'timezone' => $workspace->timezone,
        ]);
        $month = $this->option('month') ? CarbonImmutable::parse($this->option('month').'-01') : CarbonImmutable::today()->subMonthNoOverflow()->startOfMonth();

        try {
            $tenant->run($organization, function () use ($month) {
                if (DimensionValue::query()->where('code', 'JUBA-HQ')->exists()) {
                    throw new \RuntimeException('This organization already has the demo data (cost centre JUBA-HQ).');
                }
                DB::transaction(fn () => $this->load($month));
            });
        } catch (\Throwable $error) {
            $this->components->error($error->getMessage());

            return self::FAILURE;
        }
        $this->components->info('Demo books loaded for '.$month->format('F Y').'. Rates are placeholders, '.self::LABEL.'.');

        return self::SUCCESS;
    }

    private function load(CarbonImmutable $month): void
    {
        $chart = app(ChartOfAccounts::class);
        $chart->ensure();
        $workspace = Workspace::current();
        $workspace->forceFill(['dimensions' => [DimensionValue::PROJECT, DimensionValue::GRANT], 'strict_segregation' => true, 'payroll_require_allocation' => true])->save();

        // Three people, because strict separation needs three: the one who prepares, who approves, who pays.
        [$preparer, $approver, $payer] = array_map(fn (string $who) => User::query()->where('email', "{$who}@demo.ecass.local")->first() ?? User::query()->forceCreate(['id' => (string) Str::uuid(), 'name' => ucfirst($who).' (demo)', 'email' => "{$who}@demo.ecass.local"]), ['preparer', 'approver', 'payer']);

        if (FiscalYear::query()->doesntExist()) {
            app(Periods::class)->addYear($month->startOfYear());
        }

        $accounts = $this->chart($chart);
        $centres = collect(['JUBA-HQ' => 'Juba HQ', 'WAU-FO' => 'Wau field office', 'TORIT-FO' => 'Torit field office'])
            ->map(fn (string $name, string $code) => DimensionValue::query()->create(['kind' => DimensionValue::COST_CENTRE, 'code' => $code, 'name' => $name, 'active' => true]));
        $project = DimensionValue::query()->create(['kind' => DimensionValue::PROJECT, 'code' => 'HEALTH-1', 'name' => 'Primary health care', 'active' => true]);

        $currencies = app(Currencies::class);
        foreach (['USD' => '1', 'EUR' => '1.08'] as $code => $perUsd) {
            // SSP per unit: placeholder rates, set by E-CASS.
            $currencies->setRate($code, $month->startOfMonth(), bcmul('1500', $perUsd, 6), $preparer);
        }

        $this->placeholderRates($preparer);

        $donors = ['EU' => Donor::query()->create(['name' => 'European Union (demo)']), 'USAID' => Donor::query()->create(['name' => 'USAID (demo)'])];
        $grants = app(Grants::class);
        $foreign = Currencies::enabled();
        $eu = $grants->create($donors['EU'], 'EU-HEALTH', 'EU health programme', 50_000_000, $month->startOfYear(), $month->endOfYear(), Grant::ON_SPENDING, $preparer, $foreign ? 'EUR' : null);
        $us = $grants->create($donors['USAID'], 'USAID-WASH', 'USAID water and sanitation', 80_000_000, $month->startOfYear(), $month->endOfYear(), Grant::ON_SPENDING, $preparer, $foreign ? 'USD' : null);
        if (! $foreign) {
            $this->components->warn('Foreign-currency grants need the plan feature: both grants were created in the books currency.');
        }
        $grantTag = fn (Grant $grant) => $grant->dimension;

        $bank = Account::query()->where('code', '1010')->firstOrFail();
        $ledger = app(Ledger::class);
        $on = fn (int $day) => $month->startOfMonth()->addDays($day - 1);

        // Money in, from both donors.
        $grants->receive($eu, $on(2), $bank, $foreign ? 20_000_000 : 30_000_000, 'EU-TRANCHE-1', $preparer, $foreign ? '1620' : null);
        $grants->receive($us, $on(3), $bank, $foreign ? 30_000_000 : 40_000_000, 'USAID-TRANCHE-1', $preparer, $foreign ? '1500' : null);

        // A monthly budget for Juba HQ.
        $year = FiscalYear::query()->whereDate('starts_on', '<=', $month)->whereDate('ends_on', '>=', $month)->firstOrFail();
        $budget = Budget::query()->where('cost_centre_id', $centres['JUBA-HQ']->id)->first() ?? app(Budgets::class)->create($year, 'Juba HQ budget', $centres['JUBA-HQ'], false, '0', $preparer);
        app(Budgets::class)->save($budget, [$accounts['6600']->id => [$month->month => 20_000_000], $accounts['6620']->id => [$month->month => 5_000_000]]);

        // Bills from suppliers, paid in part and in full, one with withholding tax.
        $payables = app(Payables::class);
        $supplier = Supplier::query()->create(['name' => 'Nile Logistics (demo)', 'payment_terms_days' => 30]);
        $training = Supplier::query()->create(['name' => 'Juba Training Centre (demo)', 'payment_terms_days' => 14]);
        $logistics = $payables->recordBill($supplier, $on(5), $on(25), 'NL-1001', [
            ['account' => $accounts['6620'], 'description' => 'Field travel and transport', 'amount_minor' => 2_400_000, 'cost_centre' => $centres['WAU-FO'], 'grant' => $grantTag($us)],
        ], 0, 'Transport for water points', $preparer);
        $workshop = $payables->recordBill($training, $on(8), $on(22), 'JTC-77', [
            ['account' => $accounts['6610'], 'description' => 'Community health workshop', 'amount_minor' => 1_800_000, 'cost_centre' => $centres['JUBA-HQ'], 'project' => $project, 'grant' => $grantTag($eu)],
        ], 0, 'Training', $preparer);
        $payables->pay($supplier, $bank, 1_000_000, $on(12), [$logistics->id => 1_000_000], 'PAY-DEMO-1', 'Part payment', $payer);
        $payables->pay($training, $bank, 1_800_000, $on(15), [$workshop->id => 1_800_000], 'PAY-DEMO-2', 'Paid in full', $payer, null, WithholdingRate::query()->where('code', 'WHT-DEMO')->first());

        // Rent and utilities by journal, for the head office.
        $ledger->post($on(10), 'Juba HQ rent', [
            ['account' => $accounts['6000'], 'debit' => 900_000, 'cost_centre' => $centres['JUBA-HQ']],
            ['account' => $bank, 'credit' => 900_000],
        ], [], $preparer);
        $ledger->post($on(18), 'Field office utilities', [
            ['account' => $accounts['6200'], 'debit' => 250_000, 'cost_centre' => $centres['TORIT-FO']],
            ['account' => $bank, 'credit' => 250_000],
        ], [], $preparer);

        $layouts = app(DonorLayouts::class);
        $layouts->fromTemplate($eu, 'eu', $preparer);
        $layouts->fromTemplate($us, 'usaid', $preparer);

        // Payroll, split between the two grants, prepared, approved and paid by three different people.
        $this->payroll($month, $preparer, $approver, $payer, $centres->all(), $grantTag($eu), $grantTag($us), $project);
    }

    /** @return array<string, Account> */
    private function chart(ChartOfAccounts $chart): array
    {
        $accounts = [];
        foreach ([
            ['6600', 'Programme costs', AccountType::Expense], ['6610', 'Training and workshops', AccountType::Expense],
            ['6620', 'Travel, transport and per diem', AccountType::Expense], ['6630', 'Vehicle running costs', AccountType::Expense],
            ['6640', 'Partner sub-grants', AccountType::Expense], ['6700', 'Audit and professional fees', AccountType::Expense],
        ] as [$code, $name, $type]) {
            Account::query()->firstOrCreate(['code' => $code], ['name' => $name, 'type' => $type, 'active' => true]);
        }
        Account::query()->firstOrCreate(['code' => '1010'], ['name' => 'Main bank account', 'type' => AccountType::Asset, 'bank_kind' => BankKind::Bank, 'active' => true]);
        foreach (Account::query()->get() as $account) {
            $accounts[$account->code] = $account;
        }

        return $accounts;
    }

    private function placeholderRates(User $by): void
    {
        TaxCode::query()->create(['code' => 'VAT-DEMO', 'name' => 'VAT: placeholder rate, '.self::LABEL, 'rate_bp' => 1800, 'sales' => true, 'purchases' => true, 'recoverable' => true, 'active' => true]);
        app(Withholding::class)->save(null, ['code' => 'WHT-DEMO', 'name' => 'Withholding tax: placeholder rate, '.self::LABEL, 'rate_bp' => 500, 'active' => true], $by);
        StatutoryRule::query()->create([
            'effective_from' => '2026-01-01', 'name' => 'Payroll tax and social security: placeholder bands, '.self::LABEL,
            'income_tax_bands' => [['up_to_minor' => 2_000_000, 'rate_bp' => 0], ['up_to_minor' => 4_000_000, 'rate_bp' => 500], ['up_to_minor' => null, 'rate_bp' => 1000]],
            'social_security_employee_bp' => 800, 'social_security_employer_bp' => 1700, 'social_security_cap_minor' => null, 'social_security_deductible' => true, 'created_by' => $by->id,
        ]);
    }

    /**
     * @param  array<string, DimensionValue>  $centres
     */
    private function payroll(CarbonImmutable $month, User $preparer, User $approver, User $payer, array $centres, DimensionValue $eu, DimensionValue $us, DimensionValue $project): void
    {
        $staff = app(Staff::class);
        $allocations = app(Allocations::class);
        $people = [
            ['Akol', 'Deng', 'JUBA-HQ', 800_000, [[$eu, 60], [$us, 40]]],
            ['Nyandeng', 'Mabior', 'WAU-FO', 600_000, [[$us, 100]]],
            ['Lado', 'Gore', 'TORIT-FO', 550_000, [[$eu, 50], [$us, 50]]],
        ];
        foreach ($people as [$first, $last, $centre, $salary, $split]) {
            $employee = $staff->add(['first_name' => $first, 'last_name' => $last, 'hired_on' => $month->startOfYear()], $preparer);
            $staff->setPay($employee, $month->startOfYear(), $salary, 'Demo salary', $preparer);
            $allocations->replace($employee, array_map(fn (array $share) => ['cost_centre_id' => $centres[$centre]->id, 'grant_id' => $share[0]->id, 'percent' => $share[1]], $split), $month->startOfYear(), $preparer);
        }

        $runs = app(Runs::class);
        $run = $runs->prepare($month, $month->endOfMonth()->startOfDay(), $preparer, 'Demo payroll');
        $runs->approve($run, $approver);
        $runs->pay($run->refresh(), $payer, 'bank', $month->endOfMonth()->startOfDay());
        unset($run);
        PayrollRun::query()->count();
    }
}
