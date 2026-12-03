<?php

use App\Logbook\Models\ImportBatch;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Person;
use App\Logbook\Models\ResourceAssignment;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\Organization;
use App\Logbook\ResourceCategories;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/*
 * ADR-0039 E1 (RFP brief §26): staged imports. Checking is a dry run that
 * keeps nothing; errors are per row with an error file; existing records
 * are never overwritten; the same file is not imported twice; custody
 * imports go through the custody engine and its allocation rules.
 */

beforeEach(function () {
    Storage::fake('local');
    $this->team = team();
    as_($this->team['manager'], 'logbook_manager');
    [$this->it, $this->main] = inTenant(function () {
        ResourceCategories::ensure();

        return [ResourceCategory::query()->where('key', 'it')->sole(), Organization::ensure()];
    });
});

function csvFile(string $name, array $rows): UploadedFile
{
    $out = fopen('php://temp', 'w+');
    foreach ($rows as $r) {
        fputcsv($out, $r, escape: '');
    }
    rewind($out);

    return UploadedFile::fake()->createWithContent($name, stream_get_contents($out));
}

function uploadImport(string $kind, UploadedFile $file): ImportBatch
{
    test()->post(p('imports'), ['kind' => $kind, 'file' => $file])->assertSessionHasNoErrors()->assertRedirect();

    return inTenant(fn () => ImportBatch::query()->latest('created_at')->latest('reference')->firstOrFail());
}

it('checks asset rows without saving anything, imports only the good ones, and never overwrites', function () {
    $this->post(p('resources'), ['code' => 'IMP-EXIST', 'name' => 'Already here', 'type' => 'Laptop', 'category_id' => $this->it->id])->assertSessionHasNoErrors()->assertRedirect();
    $file = csvFile('assets.csv', [
        ['Asset ID', 'Name', 'Category', 'Subcategory', 'Serial number', 'Acquired on', 'Purchase cost', 'Currency', 'Branch'],
        ['LT-100', 'Finance laptop', 'IT equipment', 'Laptop', 'SN-1', '15/03/2025', '1,200', 'usd', $this->main->code],
        ['LT-101', 'Spare laptop', 'IT', 'Laptop', 'SN-1', '2025-03-15', '', '', ''],
        ['LT-102', 'Mystery', 'Spaceships', 'Rocket', '', '', '', '', ''],
        ['LT-100', 'Same code twice', 'IT equipment', 'Laptop', '', '', '', '', ''],
        ['IMP-EXIST', 'Overwrite attempt', 'IT equipment', 'Laptop', '', '', '', '', ''],
        ['LT-103', 'Bad date', 'IT equipment', 'Laptop', '', '31/31/2025', 'lots', '', ''],
    ]);
    $batch = uploadImport('assets', $file);
    expect($batch->total_rows)->toBe(6)->and($batch->mapping)->toMatchArray(['code' => 'Asset ID', 'name' => 'Name', 'category' => 'Category', 'serial_number' => 'Serial number']);

    $this->post(p("imports/{$batch->id}/check"), ['mapping' => $batch->mapping])->assertSessionHasNoErrors()->assertRedirect();
    $batch = inTenant(fn () => $batch->fresh());
    // A dry run: nothing registered yet.
    expect(inTenant(fn () => LogResource::query()->where('code', 'like', 'LT-%')->count()))->toBe(0)
        ->and($batch->status)->toBe('validated')->and($batch->valid_rows)->toBe(2)->and($batch->error_rows)->toBe(4);
    $rows = inTenant(fn () => $batch->rows()->get()->keyBy('line'));
    expect($rows[3]->warnings)->toBe(['Serial number SN-1 also on line 2.'])
        ->and($rows[4]->errors)->toHaveKey('category')
        ->and($rows[5]->errors)->toHaveKey('code')
        ->and($rows[6]->errors)->toHaveKey('code')
        ->and($rows[7]->errors)->toHaveKeys(['acquired_on', 'purchase_cost']);

    $this->post(p("imports/{$batch->id}/execute"))->assertSessionHasNoErrors()->assertRedirect();
    $batch = inTenant(fn () => $batch->fresh());
    $laptop = inTenant(fn () => LogResource::query()->where('code', 'LT-100')->sole());
    expect($batch->status)->toBe('executed')->and($batch->imported_rows)->toBe(2)
        ->and($laptop->acquired_on->toDateString())->toBe('2025-03-15')->and($laptop->purchase_currency)->toBe('USD')
        ->and((float) $laptop->purchase_cost)->toBe(1200.0)->and($laptop->branch_id)->toBe($this->main->id)->and($laptop->subcategory_id)->not->toBeNull()
        ->and(inTenant(fn () => LogResource::query()->where('code', 'IMP-EXIST')->value('name')))->toBe('Already here');
    $this->post(p("imports/{$batch->id}/execute"))->assertSessionHasErrors('batch');

    $errors = $this->get(p("imports/{$batch->id}/errors"))->assertOk()->getContent();
    expect($errors)->toContain('Spaceships')->toContain('Overwrite attempt')->not->toContain('Finance laptop');

    // The same file again: refused.
    $this->post(p('imports'), ['kind' => 'assets', 'file' => $file])->assertSessionHasErrors(['file' => "This file was already imported as {$batch->reference}."]);
    $this->get(p('imports/templates/assets'))->assertOk()->assertSee('Asset ID');
});

it('imports staff and offices, then custody through the custody engine and its allocation rules', function () {
    $staff = uploadImport('staff', csvFile('staff.csv', [
        ['Name', 'Employee ID', 'Email', 'Job title', 'Branch', 'Status'],
        ['Amina Deng', 'E-001', 'amina@example.org', 'Finance Manager', $this->main->name, ''],
        ['Peter Lado', 'E-002', '', 'Driver', '', 'on leave'],
        ['Duplicate', 'E-001', '', '', '', ''],
    ]));
    $this->post(p("imports/{$staff->id}/check"), ['mapping' => $staff->mapping])->assertSessionHasNoErrors()->assertRedirect();
    $this->post(p("imports/{$staff->id}/execute"))->assertSessionHasNoErrors()->assertRedirect();
    expect(inTenant(fn () => Person::query()->where('employee_id', 'E-002')->value('employment_status')))->toBe('on_leave')
        ->and(inTenant(fn () => $staff->fresh()->imported_rows))->toBe(2);

    $places = uploadImport('places', csvFile('places.csv', [
        ['Kind', 'Name', 'Code', 'Branch', 'Responsible person'],
        ['office', 'Finance office', 'FIN', $this->main->code, 'E-001'],
        ['store', 'Main store', 'ST1', $this->main->code, ''],
        ['garage', 'Wrong kind', '', $this->main->code, ''],
    ]));
    $this->post(p("imports/{$places->id}/check"), ['mapping' => $places->mapping])->assertSessionHasNoErrors()->assertRedirect();
    $this->post(p("imports/{$places->id}/execute"))->assertSessionHasNoErrors()->assertRedirect();
    $office = inTenant(fn () => Location::query()->where('code', 'FIN')->sole());
    expect($office->kind)->toBe('office')->and($office->responsible_person_id)->not->toBeNull();

    foreach (['CU-1', 'CU-2', 'CU-3'] as $code) {
        $this->post(p('resources'), ['code' => $code, 'name' => $code, 'type' => 'Laptop', 'category_id' => $this->it->id])->assertSessionHasNoErrors()->assertRedirect();
    }
    $this->post(p('allocation-rules'), ['category_id' => $this->it->id, 'name' => 'One each', 'max_active' => 1])->assertSessionHasNoErrors()->assertRedirect();
    $custody = uploadImport('custody', csvFile('custody.csv', [
        ['Asset ID', 'Assign to', 'Staff member, office, store or department', 'Accountable custodian'],
        ['CU-1', 'staff', 'E-001', ''],
        ['CU-2', 'staff', 'amina@example.org', ''],
        ['CU-3', 'office', 'FIN', ''],
        ['CU-1', 'store', 'ST1', ''],
        ['NOPE', 'staff', 'E-001', ''],
    ]));
    $this->post(p("imports/{$custody->id}/check"), ['mapping' => $custody->mapping])->assertSessionHasNoErrors()->assertRedirect();
    $rows = inTenant(fn () => $custody->rows()->get()->keyBy('line'));
    // The second laptop for the same person breaks the allocation rule; CU-1 must be returned before going to the store.
    expect($rows[2]->status)->toBe('valid')->and($rows[3]->errors)->toHaveKey('target')
        ->and($rows[4]->status)->toBe('valid')->and($rows[5]->errors['target'])->toContain('record its return first')
        ->and($rows[6]->errors)->toHaveKey('asset');
    expect(inTenant(fn () => ResourceAssignment::query()->where('role', 'custodian')->count()))->toBe(0);

    $this->post(p("imports/{$custody->id}/execute"))->assertSessionHasNoErrors()->assertRedirect();
    $office = inTenant(fn () => ResourceAssignment::query()->whereHas('resource', fn ($q) => $q->where('code', 'CU-3'))->sole());
    expect($office->assignment_type)->toBe('office')->and($office->accountable_person_id)->not->toBeNull()
        ->and(inTenant(fn () => ResourceAssignment::query()->where('role', 'custodian')->count()))->toBe(2);
});

it('reads Excel files and keeps imports to those who may make them', function () {
    $path = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
    $writer = new Writer;
    $writer->openToFile($path);
    $writer->addRow(Row::fromValues(['Name', 'Category', 'Subcategory', 'Acquired on']));
    $writer->addRow(Row::fromValues(['Excel laptop', 'IT equipment', 'Laptop', new DateTimeImmutable('2024-07-01')]));
    $writer->close();
    $batch = uploadImport('assets', new UploadedFile($path, 'assets.xlsx', null, null, true));
    $this->post(p("imports/{$batch->id}/check"), ['mapping' => $batch->mapping])->assertSessionHasNoErrors()->assertRedirect();
    $this->post(p("imports/{$batch->id}/execute"))->assertSessionHasNoErrors()->assertRedirect();
    expect(inTenant(fn () => LogResource::query()->where('name', 'Excel laptop')->sole()->acquired_on->toDateString()))->toBe('2024-07-01');

    // A required field without a column is refused before checking.
    $other = uploadImport('assets', csvFile('partial.csv', [['Name'], ['Only a name']]));
    $this->post(p("imports/{$other->id}/check"), ['mapping' => ['name' => 'Name']])->assertSessionHasErrors('mapping');

    as_($this->team['writer'], 'logbook_contributor');
    $this->get(p('imports'))->assertForbidden();
    $this->get(p("imports/{$batch->id}"))->assertNotFound();
    $this->post(p('imports'), ['kind' => 'assets', 'file' => csvFile('x.csv', [['Name'], ['x']])])->assertForbidden();
});
