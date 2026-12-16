<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\MasterData\Models\Supplier;
use App\Modules\Procurement\Actions\Purchasing;
use App\Modules\Procurement\Actions\ReceiveGoods;
use App\Modules\Retail\Models\Product;
use App\Modules\Sales\Actions\Sell;
use App\Modules\Sales\Actions\Tills;
use App\Modules\Sales\Enums\PaymentMethod;
use App\Modules\Sales\Models\Customer;
use App\Platform\SetUpWorkspace;
use App\Support\DocumentNumbers;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Miles\PlatformClient\Api\Organization;
use Miles\PlatformClient\Tenancy\CurrentTenant;
use RuntimeException;

/**
 * Retail for the demo business central's DemoBusinessSeeder made
 * (DEMO_BUSINESS_FILE), a water utility: the store selling meters and
 * fittings. Entered through the app's services with the clock set back, so
 * purchases and sales carry their own dates. Amounts are in cents.
 */
class DemoBusinessSeeder extends Seeder
{
    /** @var array<string, User> */
    private array $team = [];

    private string $branch = '';

    public function run(): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('DemoBusinessSeeder only runs with APP_ENV=local.');
        }

        $data = json_decode((string) file_get_contents((string) getenv('DEMO_BUSINESS_FILE')), true, flags: JSON_THROW_ON_ERROR);
        $organization = Organization::fromArray($data['organization']);
        $this->branch = $data['branch_id'];

        app(CurrentTenant::class)->run($organization, function () use ($data, $organization) {
            try {
                DB::transaction(function () use ($data, $organization) {
                    app(SetUpWorkspace::class)->provision($organization);

                    foreach ($data['users'] as $key => $user) {
                        $member = new User;
                        $member->forceFill($user)->save();
                        $this->team[$key] = $member;
                    }

                    $this->seedStore();
                    $this->holdBackEvents();
                });
            } finally {
                $this->clock(null);
            }
        });
    }

    /**
     * The store: meters, pipe and fittings, for contractors and walk-ins.
     */
    private function seedStore(): void
    {
        $this->clock('2026-08-03 08:30');

        $products = [];
        foreach ([
            ['15 mm water meter', 'each', 'Meters', 4500, 20, 'MTR-015', 2900, 120],
            ['20 mm water meter', 'each', 'Meters', 6500, 15, 'MTR-020', 4200, 80],
            ['Prepaid meter token card', 'each', 'Meters', 300, 50, 'MTR-TKN', 120, 400],
            ['HDPE pipe 25 mm, per metre', 'metre', 'Pipe', 180, 200, 'PIP-025', 95, 2000],
            ['HDPE pipe 32 mm, per metre', 'metre', 'Pipe', 260, 150, 'PIP-032', 150, 1500],
            ['Gate valve 25 mm', 'each', 'Fittings', 1400, 15, 'FIT-G25', 820, 100],
            ['Compression elbow 25 mm', 'each', 'Fittings', 350, 40, 'FIT-E25', 190, 300],
            ['Tee connector 25 mm', 'each', 'Fittings', 420, 40, 'FIT-T25', 240, 260],
            ['Stopcock 15 mm', 'each', 'Fittings', 900, 20, 'FIT-S15', 520, 120],
            ['1,000 litre storage tank', 'each', 'Storage', 18500, 4, 'TNK-100', 13200, 20],
            ['Thread seal tape', 'roll', 'Sundries', 80, 30, 'SUN-TPE', 35, 500],
        ] as [$name, $unit, $category, $price, $reorder, $barcode, $cost, $quantity]) {
            $product = Product::query()->create(['name' => $name, 'unit' => $unit, 'category' => $category, 'sell_price_minor' => $price, 'reorder_level' => $reorder, 'barcode' => $barcode, 'restricted' => false, 'controlled' => false, 'active' => true, 'tracks_serials' => false]);
            $products[] = ['item' => $product, 'cost' => $cost, 'quantity' => $quantity];
        }

        $pipes = Supplier::query()->create(['name' => 'Nile Pipe Supplies', 'phone' => '+211 927 000 501', 'email' => 'sales@nile-pipe.test', 'address' => 'Custom Market, Juba', 'active' => true]);
        $meters = Supplier::query()->create(['name' => 'Aqua Meter Trading', 'phone' => '+211 927 000 502', 'email' => 'orders@aqua-meter.test', 'address' => 'Nairobi Road, Juba', 'active' => true]);

        $store = $this->team['storekeeper'];
        $receive = app(ReceiveGoods::class);
        $receive->handle($store, $this->branch, $meters, null, 'AMT-3301', CarbonImmutable::parse('2026-08-03'), $this->receiptLines(array_slice($products, 0, 3), 'AUG26-M'));
        $receive->handle($store, $this->branch, $pipes, null, 'NPS-8812', CarbonImmutable::parse('2026-08-03'), $this->receiptLines(array_slice($products, 3), 'AUG26-P'));

        $numbers = app(DocumentNumbers::class);
        $accounts = [];
        foreach ([
            ['Sherikat Construction', '+211 922 000 305', 'site@sherikat-build.test', 'Sherikat, Juba', 500000, 30],
            ['Lasu Plumbing Works', '+211 922 000 306', 'lasu@lasu-plumbing.test', 'Munuki, Juba', 200000, 14],
        ] as [$name, $phone, $email, $address, $limit, $terms]) {
            $accounts[] = Customer::query()->create(['application' => 'retail', 'number' => $numbers->next('customer', 'C'), 'name' => $name, 'phone' => $phone, 'email' => $email, 'address' => $address, 'credit_limit_minor' => $limit, 'payment_terms_days' => $terms, 'active' => true]);
        }

        // Sales each Monday, Wednesday and Friday from mid-August.
        $tills = app(Tills::class);
        $sell = app(Sell::class);
        $cashier = $this->team['shop_cashier'];
        for ($n = 0, $day = CarbonImmutable::parse('2026-08-17'); $day->lt('2026-11-04'); $day = $day->addDay()) {
            if (! in_array($day->dayOfWeek, [1, 3, 5], true)) {
                continue;
            }

            $this->clock($day->setTime(8, 0)->toDateTimeString());
            $till = $tills->open($cashier, $this->branch, 10000);

            for ($s = 0; $s < 3; $s++, $n++) {
                $this->clock($day->setTime(9 + $s * 2, 15)->toDateTimeString());
                $basket = [
                    ['item_id' => $products[6 + $n % 3]['item']->id, 'quantity' => 1 + $n % 3],
                    ['item_id' => $products[10]['item']->id, 'quantity' => 1 + $n % 2],
                ];
                if ($n % 4 === 0) {
                    $basket[] = ['item_id' => $products[3]['item']->id, 'quantity' => 5 + $n % 10];
                }
                if ($n % 5 === 0) {
                    $basket[] = ['item_id' => $products[$n % 2]['item']->id, 'quantity' => 1];
                }

                if ($n % 11 === 0) {
                    $sell->handle($cashier, $this->branch, $basket, PaymentMethod::Account, 'LPO-'.$n, customerId: $accounts[$n % 2]->id);
                } elseif ($n % 3 === 0) {
                    $sell->handle($cashier, $this->branch, $basket, PaymentMethod::MobileMoney, 'MM-'.$n);
                } else {
                    $sell->handle($cashier, $this->branch, $basket, PaymentMethod::Cash, null, 500000);
                }
            }

            $this->clock($day->setTime(16, 30)->toDateTimeString());
            $tills->close($till->fresh(), $cashier, $tills->summary($till->fresh())['expectedCashMinor'], null);
        }

        // On order: a shop running low on stopcocks.
        $this->clock('2026-11-02 10:00');
        $order = app(Purchasing::class)->createOrder($store, $this->branch, $pipes, [
            ['item_id' => $products[8]['item']->id, 'quantity' => 50, 'unit_cost_minor' => 520],
            ['item_id' => $products[5]['item']->id, 'quantity' => 40, 'unit_cost_minor' => 820],
        ], CarbonImmutable::parse('2026-11-16'), 'For the Munuki connections');
        app(Purchasing::class)->markOrdered($order);
    }

    /**
     * @param  array<array{item: Product, cost: int, quantity: int}>  $rows
     * @return list<array{item_id: string, batch_number: string, quantity: int, unit_cost_minor: int}>
     */
    private function receiptLines(array $rows, string $batch): array
    {
        return array_values(array_map(fn (array $row) => [
            'item_id' => (string) $row['item']->getKey(),
            'batch_number' => $batch,
            'quantity' => $row['quantity'],
            'unit_cost_minor' => $row['cost'],
        ], $rows));
    }

    /**
     * Finance has its own demo books: what these entries would tell it (and
     * HR) is not sent, or it would all land in Finance's first open month.
     */
    private function holdBackEvents(): void
    {
        DB::table('platform_outbox')->where('status', 'pending')->delete();
    }

    private function clock(?string $at): void
    {
        Carbon::setTestNow($at);
        CarbonImmutable::setTestNow($at);
    }
}
