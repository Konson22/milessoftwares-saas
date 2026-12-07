<?php

/*
| One competitor in a concurrency test (tests/Concurrency). Boots the app in
| its own PHP process and connection, waits for the shared start time, runs
| one action inside the tenant, and prints the outcome as JSON.
|
| It refuses to run against anything but a PostgreSQL database whose name
| ends in "_test": it must never touch a development or production database.
*/

use App\Models\BankDeposit;
use App\Models\CashTransfer;
use App\Models\Expense;
use App\Models\FuelReceipt;
use App\Models\SaleReversal;
use App\Models\Shift;
use App\Models\Station;
use App\Models\TankMeasurement;
use App\Models\User;
use App\Petrol\Cashbook;
use App\Petrol\Custody;
use App\Petrol\Deliveries;
use App\Petrol\Measurements;
use App\Petrol\SaleReversals;
use App\Petrol\Sales;
use App\Petrol\Shifts;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Validation\ValidationException;
use Miles\PlatformClient\Api\Organization;
use Miles\PlatformClient\Tenancy\CurrentTenant;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$connection = config('database.default');
$database = (string) config("database.connections.{$connection}.database");
if ($connection !== 'pgsql' || ! str_ends_with($database, '_test')) {
    fwrite(STDERR, "Refusing to run against {$connection}:{$database}.\n");
    exit(2);
}

$job = json_decode((string) base64_decode($argv[1] ?? '', true), true, flags: JSON_THROW_ON_ERROR);
while (microtime(true) < $job['start_at']) {
    usleep(1000);
}

$run = function (array $job): mixed {
    $by = User::query()->findOrFail($job['user']);
    $a = $job['args'];

    return match ($job['action']) {
        'sale' => app(Sales::class)->record(
            Station::query()->where('branch_id', $a['branch'])->firstOrFail(),
            $by,
            $a['input'] + ['amount' => null, 'occurred_at' => null],
            true,
        )->only(['id', 'shift_id', 'quantity_milli']),
        'adjust' => app(Measurements::class)->postAdjustment(TankMeasurement::query()->findOrFail($a['measurement']), $by, 'Concurrent post')->only(['id', 'status']),
        'confirm' => app(Custody::class)->confirm(CashTransfer::query()->findOrFail($a['transfer']), (int) $a['counted'], $by)->only(['id', 'status']),
        'deposit' => app(Custody::class)->submitDeposit(BankDeposit::query()->findOrFail($a['deposit']), $by)->only(['id', 'status']),
        'expense' => app(Cashbook::class)->approveExpense(Expense::query()->findOrFail($a['expense']), $by)->only(['id', 'approval_status']),
        'expense_record' => app(Cashbook::class)->expense($a['branch'], null, 'Operations', 'Raced '.uniqid(), (int) $a['amount'], Expense::CASH, $by, null, ['category_id' => $a['category']])->only(['id', 'approval_status', 'self_authorised']),
        'expense_pay' => app(Cashbook::class)->payExpense(Expense::query()->findOrFail($a['expense']), $by)->only(['id', 'payment_status']),
        'reversal' => app(SaleReversals::class)->approve(SaleReversal::query()->findOrFail($a['reversal']), $by)->only(['id', 'status']),
        'delivery' => app(Deliveries::class)->approve(FuelReceipt::query()->findOrFail($a['receipt']), $by)->only(['id', 'status']),
        'submit' => app(Shifts::class)->submit(Shift::query()->findOrFail($a['shift']), $by, $a['drawer'], $a['closings'], [], null)->only(['id', 'status']),
        default => throw new InvalidArgumentException('Unknown action '.$job['action']),
    };
};

try {
    $result = app(CurrentTenant::class)->run(Organization::fromArray($job['organization']), fn () => $run($job));
    echo json_encode(['ok' => true, 'result' => $result]);
} catch (ValidationException $e) {
    echo json_encode(['ok' => false, 'refused' => collect($e->errors())->flatten()->first()]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'exception' => $e::class, 'message' => $e->getMessage()]);
}
