<?php

use App\Models\Attachment;
use App\Models\AuditEvent;
use App\Models\Employee;
use App\Models\Supplier;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    Storage::fake('local');
    $this->platform()->organization('acme');
    $this->setUpFinance('acme');
    $this->platform()->organization('other');
    $this->setUpFinance('other');
});

function exportZip(): ZipArchive
{
    $response = test()->post(test()->workspaceUrl('acme', 'data-export'))->assertOk();
    $zip = new ZipArchive;
    expect($zip->open($response->baseResponse->getFile()->getPathname()))->toBeTrue();

    return $zip;
}

it('exports only the organization\'s own records, its documents and a manifest, and audits the download', function () {
    $this->asTenant('acme', fn () => Supplier::query()->create(['name' => 'Acme Supplies Ltd']));
    $this->asTenant('other', fn () => Supplier::query()->create(['name' => 'Rival Traders']));
    $user = $this->actingAsMember('acme', ['finance.data.export']);
    $this->asTenant('acme', function () use ($user) {
        Storage::disk('local')->put('attachments/x/receipt.txt', 'proof');
        Attachment::query()->create([
            'subject_type' => 'journals', 'subject_id' => (string) Str::uuid(), 'name' => 'receipt.txt', 'path' => 'attachments/x/receipt.txt',
            'mime' => 'text/plain', 'size' => 5, 'sha256' => hash('sha256', 'proof'), 'uploaded_by' => $user->id,
        ]);
    });

    $zip = exportZip();
    $manifest = json_decode($zip->getFromName('manifest.json'), true);
    $suppliers = $zip->getFromName('data/suppliers.csv');

    expect($manifest['format_version'])->toBe(1)
        ->and($manifest['tables']['suppliers']['rows'])->toBe(1)
        ->and($manifest['tables']['suppliers']['sha256'])->toBe(hash('sha256', $suppliers))
        ->and($suppliers)->toContain('Acme Supplies Ltd')->not->toContain('Rival Traders')
        ->and($manifest['tables'])->not->toHaveKeys(['users', 'sessions', 'platform_provisioned_tenants'])
        ->and($manifest['documents'][0]['name'] ?? $manifest['documents'][0]['file'])->not->toBeEmpty()
        ->and($zip->getFromName($manifest['documents'][0]['file']))->toBe('proof');
    expect($this->asTenant('acme', fn () => AuditEvent::query()->where('action', 'data_export.downloaded')->count()))->toBe(1);
});

it('refuses anyone without the export permission', function () {
    $this->actingAsMember('acme', ['finance.reports.view', 'finance.audit.view']);
    $this->get($this->workspaceUrl('acme', 'data-export'))->assertForbidden();
    $this->post($this->workspaceUrl('acme', 'data-export'))->assertForbidden();
});

it('leaves the payroll out unless the person asking may see everyone\'s pay', function () {
    $this->asTenant('acme', fn () => Employee::query()->create([
        'employee_number' => 'E-1', 'first_name' => 'Akol', 'last_name' => 'Deng', 'hired_on' => '2025-01-01', 'pay_basis' => 'monthly', 'status' => 'active',
    ]));
    $user = $this->actingAsMember('acme', ['finance.data.export']);
    $this->asTenant('acme', fn () => Attachment::query()->create([
        'subject_type' => 'payroll_run', 'subject_id' => (string) Str::uuid(), 'name' => 'schedule.txt', 'path' => 'attachments/x/schedule.txt',
        'mime' => 'text/plain', 'size' => 1, 'sha256' => hash('sha256', 'x'), 'uploaded_by' => $user->id,
    ]));

    $zip = exportZip();
    $manifest = json_decode($zip->getFromName('manifest.json'), true);

    expect($manifest['documents'])->toBe([])->and(array_filter(array_keys($manifest['tables']), fn ($table) => str_starts_with($table, 'payroll_')))->toBe([])
        ->and($zip->locateName('data/payroll_employees.csv'))->toBeFalse();
});

it('includes the payroll, with its checksum, for someone who may see all pay', function () {
    $this->asTenant('acme', fn () => Employee::query()->create([
        'employee_number' => 'E-1', 'first_name' => 'Akol', 'last_name' => 'Deng', 'hired_on' => '2025-01-01', 'pay_basis' => 'monthly', 'status' => 'active',
    ]));
    $this->actingAsMember('acme', ['finance.data.export', 'finance.payroll.pay.view']);

    $zip = exportZip();
    $manifest = json_decode($zip->getFromName('manifest.json'), true);
    $csv = $zip->getFromName('data/payroll_employees.csv');

    expect($csv)->toContain('Akol')
        ->and($manifest['tables']['payroll_employees']['sha256'])->toBe(hash('sha256', $csv));
});
