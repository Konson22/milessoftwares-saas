<?php

namespace App\Logbook;

use App\Http\Controllers\ResourceController;
use App\Logbook\Models\Branch;
use App\Logbook\Models\ImportBatch;
use App\Logbook\Models\ImportRow;
use App\Logbook\Models\Location;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\Person;
use App\Logbook\Models\ResourceCategory;
use App\Logbook\Models\ResourceSubcategory;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Miles\PlatformClient\Tenancy\CurrentTenant;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Staged imports (ADR-0039 E1, RFP brief §26): upload → map columns →
 * check → preview → confirm → import → results, for assets, staff, offices
 * and stores, and initial custody.
 *
 * Every row goes through the services the screens use (registration,
 * Personnel, Organization, Assignments::makeCustodian), so an import never
 * bypasses custody controls or allocation rules. Checking is a dry run of
 * the whole batch in one transaction that is rolled back: what the preview
 * says is what the import does, rows that refer to earlier rows included.
 * Existing records are never overwritten (a taken code is an error), and
 * the same file is not imported twice for the same kind.
 */
final class Imports
{
    public const MAX_ROWS = 5000;

    /**
     * Fields per kind: key => [label, required, hint].
     *
     * @var array<string, array<string, array{0: string, 1: bool, 2: string}>>
     */
    public const FIELDS = [
        'assets' => [
            'code' => ['Asset ID', false, 'Empty: the next code for its category'],
            'name' => ['Name', true, ''],
            'category' => ['Category', true, 'Name or code of an existing category'],
            'subcategory' => ['Subcategory', true, 'An existing subcategory of that category'],
            'branch' => ['Branch', false, 'Code or name; empty: the department\'s or the main branch'],
            'location' => ['Location', false, 'Code or name of an office, store or place'],
            'department' => ['Department', false, 'Name'],
            'manufacturer' => ['Manufacturer', false, ''],
            'model' => ['Model', false, ''],
            'serial_number' => ['Serial number', false, ''],
            'barcode' => ['Barcode', false, ''],
            'asset_tag' => ['Asset tag', false, ''],
            'acquired_on' => ['Acquired on', false, 'YYYY-MM-DD or DD/MM/YYYY'],
            'purchase_cost' => ['Purchase cost', false, 'A number'],
            'purchase_currency' => ['Currency', false, 'ISO code: USD, SSP…'],
            'supplier' => ['Supplier', false, ''],
            'purchase_reference' => ['Purchase reference', false, ''],
            'warranty_expires_on' => ['Warranty until', false, 'YYYY-MM-DD'],
            'ownership_type' => ['Ownership', false, 'owned, leased, rented, donated, borrowed'],
            'condition' => ['Condition', false, 'new, good, fair, poor…'],
            'useful_life_months' => ['Useful life (months)', false, ''],
            'description' => ['Description', false, ''],
        ],
        'staff' => [
            'name' => ['Name', true, ''],
            'employee_id' => ['Employee ID', false, 'Unique'],
            'email' => ['Email', false, ''],
            'phone' => ['Phone', false, ''],
            'job_title' => ['Job title', false, ''],
            'branch' => ['Branch', false, 'Code or name'],
            'department' => ['Department', false, 'Name'],
            'office' => ['Office', false, 'Code or name'],
            'employment_status' => ['Status', false, 'active (default), on leave, suspended…'],
            'started_on' => ['Started on', false, 'YYYY-MM-DD'],
        ],
        'places' => [
            'kind' => ['Kind', true, 'office or store'],
            'name' => ['Name', true, ''],
            'code' => ['Code', false, 'Unique'],
            'branch' => ['Branch', true, 'Code or name'],
            'department' => ['Department', false, 'Name'],
            'office_type' => ['Office type', false, ''],
            'building' => ['Building', false, ''],
            'floor' => ['Floor', false, ''],
            'room' => ['Room', false, ''],
            'responsible' => ['Responsible person', false, 'Employee ID, email or name of active staff'],
            'description' => ['Description', false, ''],
        ],
        'custody' => [
            'asset' => ['Asset ID', true, 'Code of a registered asset'],
            'assign_to' => ['Assign to', true, 'staff, office, store or department'],
            'target' => ['Staff member, office, store or department', true, 'Employee ID, email or name; place code or name; department name'],
            'accountable' => ['Accountable custodian', false, 'For an office: employee ID, email or name'],
            'starts_on' => ['From', false, 'YYYY-MM-DD; empty: today'],
            'allocation_type' => ['Allocation type', false, 'individual, shared, temporary, replacement'],
            'expected_return_on' => ['Due back', false, 'YYYY-MM-DD'],
            'condition' => ['Condition', false, ''],
            'note' => ['Remarks', false, ''],
        ],
    ];

    public static function may(string $kind, ?Member $member = null): bool
    {
        $member ??= Member::current();

        return match ($kind) {
            'staff' => Personnel::manages($member),
            'places' => Organization::manages($member),
            default => Handovers::officer($member),
        };
    }

    /** The template: the field labels as headers, one example row's hints. */
    public static function template(string $kind): string
    {
        $out = fopen('php://temp', 'w+');
        assert($out !== false);
        fputcsv($out, array_map(fn ($f) => $f[0], self::FIELDS[$kind]), escape: '');
        fputcsv($out, array_map(fn ($f) => ($f[1] ? 'Required. ' : '').$f[2], self::FIELDS[$kind]), escape: '');
        rewind($out);

        return "\u{FEFF}".stream_get_contents($out);
    }

    public static function upload(string $kind, UploadedFile $file, User $by): ImportBatch
    {
        abort_unless(array_key_exists($kind, self::FIELDS) && self::may($kind), 403, 'You do not import these records.');
        $sha = (string) hash_file('sha256', (string) $file->getRealPath());
        $done = ImportBatch::query()->where('kind', $kind)->where('sha256', $sha)->where('status', 'executed')->first();
        if ($done !== null) {
            throw ValidationException::withMessages(['file' => "This file was already imported as {$done->reference}."]);
        }
        [$headers, $rows] = self::read($file);
        if ($headers === []) {
            throw ValidationException::withMessages(['file' => 'The file has no header row.']);
        }
        if ($rows === []) {
            throw ValidationException::withMessages(['file' => 'The file has no rows under its headers.']);
        }
        if (count($rows) > self::MAX_ROWS) {
            throw ValidationException::withMessages(['file' => 'At most '.self::MAX_ROWS.' rows per file: split it.']);
        }
        $organization = app(CurrentTenant::class)->require()->id;
        $path = $file->storeAs("logbook/{$organization}/imports", Str::uuid7()->toString().'.'.strtolower($file->getClientOriginalExtension() ?: 'csv'), Attachments::DISK);
        if ($path === false) {
            throw ValidationException::withMessages(['file' => 'The file could not be stored. Try again.']);
        }

        return DB::transaction(function () use ($kind, $file, $by, $sha, $headers, $rows, $path) {
            $batch = ImportBatch::query()->create([
                'reference' => References::next(References::IMPORTS['sequence'], References::IMPORTS['prefix']),
                'kind' => $kind, 'file_name' => mb_substr($file->getClientOriginalName(), 0, 200), 'file_path' => $path, 'sha256' => $sha,
                'headers' => $headers, 'mapping' => self::guess($kind, $headers), 'total_rows' => count($rows), 'created_by' => $by->id,
            ]);
            foreach ($rows as $line => $values) {
                ImportRow::query()->create(['batch_id' => $batch->id, 'line' => $line, 'values' => $values]);
            }
            AuditTrail::record('import.uploaded', $batch, $by, ['kind' => $kind, 'file' => $batch->file_name, 'rows' => count($rows)]);

            return $batch;
        });
    }

    /** @param  array<string, mixed>  $mapping  field => header */
    public static function map(ImportBatch $batch, array $mapping, User $by): ImportBatch
    {
        self::mustBeOpen($batch);
        $clean = [];
        foreach (self::FIELDS[$batch->kind] as $field => [$label]) {
            $header = $mapping[$field] ?? null;
            if (is_string($header) && $header !== '') {
                if (! in_array($header, $batch->headers, true)) {
                    throw ValidationException::withMessages(["mapping.{$field}" => "{$label}: choose one of the file's columns."]);
                }
                $clean[$field] = $header;
            }
        }
        $missing = [];
        foreach (self::FIELDS[$batch->kind] as $field => [$label, $required]) {
            if ($required && ! isset($clean[$field])) {
                $missing[] = $label;
            }
        }
        if ($missing !== []) {
            throw ValidationException::withMessages(['mapping' => 'Choose a column for: '.implode(', ', $missing).'.']);
        }
        $batch->forceFill(['mapping' => $clean, 'status' => 'uploaded', 'validated_at' => null])->save();

        return $batch;
    }

    /** The dry run: every row through the real services, then everything rolled back. */
    public static function check(ImportBatch $batch, User $by): ImportBatch
    {
        self::mustBeOpen($batch);
        $results = self::run($batch, $by, dry: true);
        DB::transaction(function () use ($batch, $results) {
            foreach ($results as $id => $r) {
                ImportRow::query()->whereKey($id)->update([
                    'status' => $r['errors'] === [] ? 'valid' : 'error',
                    'errors' => $r['errors'] === [] ? null : json_encode($r['errors']), 'warnings' => $r['warnings'] === [] ? null : json_encode($r['warnings']),
                    'result_label' => $r['label'],
                ]);
            }
            $batch->forceFill([
                'status' => 'validated', 'validated_at' => now(),
                'valid_rows' => count(array_filter($results, fn ($r) => $r['errors'] === [])),
                'error_rows' => count(array_filter($results, fn ($r) => $r['errors'] !== [])),
                'warning_rows' => count(array_filter($results, fn ($r) => $r['warnings'] !== [])),
            ])->save();
        });

        return $batch;
    }

    /** Imports the rows that passed the check; failures are kept with their reasons. */
    public static function execute(ImportBatch $batch, User $by): ImportBatch
    {
        abort_unless(self::may($batch->kind), 403);
        if ($batch->status !== 'validated') {
            throw ValidationException::withMessages(['batch' => $batch->status === 'executed' ? 'This batch was already imported.' : 'Check the file before importing it.']);
        }
        if ($batch->valid_rows === 0) {
            throw ValidationException::withMessages(['batch' => 'No row passed the check: correct the file and upload it again.']);
        }

        return DB::transaction(function () use ($batch, $by) {
            $locked = ImportBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'validated') {
                throw ValidationException::withMessages(['batch' => 'This batch was already imported.']);
            }
            $results = self::run($locked, $by, dry: false);
            $imported = 0;
            foreach ($results as $id => $r) {
                $ok = $r['errors'] === [] && $r['id'] !== null;
                $imported += $ok ? 1 : 0;
                ImportRow::query()->whereKey($id)->update([
                    'status' => $r['skipped'] ? 'error' : ($ok ? 'imported' : 'failed'),
                    'errors' => $r['errors'] === [] ? null : json_encode($r['errors']), 'warnings' => $r['warnings'] === [] ? null : json_encode($r['warnings']),
                    'result_label' => $r['label'], 'result_id' => $r['id'],
                ]);
            }
            $locked->forceFill(['status' => 'executed', 'executed_by' => $by->id, 'executed_at' => now(), 'imported_rows' => $imported])->save();
            AuditTrail::record('import.executed', $locked, $by, ['kind' => $locked->kind, 'imported' => $imported, 'rows' => $locked->total_rows]);

            return $locked;
        });
    }

    public static function cancel(ImportBatch $batch, User $by): void
    {
        self::mustBeOpen($batch);
        $batch->forceFill(['status' => 'cancelled'])->save();
        AuditTrail::record('import.cancelled', $batch, $by, []);
    }

    /** The rows that did not import, with their reasons, as CSV. */
    public static function errorFile(ImportBatch $batch): string
    {
        $out = fopen('php://temp', 'w+');
        assert($out !== false);
        fputcsv($out, ['Line', ...$batch->headers, 'Errors', 'Warnings'], escape: '');
        foreach ($batch->rows()->whereIn('status', ['error', 'failed'])->get() as $row) {
            fputcsv($out, [$row->line, ...array_map(fn ($h) => $row->values[$h] ?? '', $batch->headers),
                implode('; ', array_map(fn ($k, $v) => "{$k}: {$v}", array_keys($row->errors ?? []), $row->errors ?? [])), implode('; ', $row->warnings ?? [])], escape: '');
        }
        rewind($out);

        return "\u{FEFF}".stream_get_contents($out);
    }

    /**
     * Every pending/valid row through the services; in a dry run all of it is rolled back.
     *
     * @return array<string, array{errors: array<string, string>, warnings: list<string>, label: string|null, id: string|null, skipped: bool}>
     */
    private static function run(ImportBatch $batch, User $by, bool $dry): array
    {
        $rows = $batch->rows()->get();
        $results = [];
        $seenSerials = [];
        $level = DB::transactionLevel();
        DB::beginTransaction();
        try {
            foreach ($rows as $row) {
                // Rows that failed the check are not tried on import.
                if (! $dry && $row->status === 'error') {
                    $results[$row->id] = ['errors' => $row->errors ?? [], 'warnings' => $row->warnings ?? [], 'label' => $row->result_label, 'id' => null, 'skipped' => true];

                    continue;
                }
                $values = self::mapped($batch, $row);
                $warnings = [];
                $serial = trim((string) ($values['serial_number'] ?? ''));
                if ($batch->kind === 'assets' && $serial !== '') {
                    if (isset($seenSerials[mb_strtolower($serial)])) {
                        $warnings[] = "Serial number {$serial} also on line {$seenSerials[mb_strtolower($serial)]}.";
                    } elseif (LogResource::query()->whereRaw('lower(serial_number) = ?', [mb_strtolower($serial)])->exists()) {
                        $warnings[] = "Serial number {$serial} is already registered: it will be flagged for review.";
                    }
                    $seenSerials[mb_strtolower($serial)] = $row->line;
                }
                try {
                    [$label, $id] = DB::transaction(fn () => self::apply($batch, $values, $by));
                    $results[$row->id] = ['errors' => [], 'warnings' => $warnings, 'label' => $label, 'id' => $dry ? null : $id, 'skipped' => false];
                } catch (ValidationException $e) {
                    $results[$row->id] = ['errors' => self::messages($batch->kind, $e), 'warnings' => $warnings, 'label' => null, 'id' => null, 'skipped' => false];
                } catch (HttpException $e) {
                    $results[$row->id] = ['errors' => ['row' => $e->getMessage() !== '' ? $e->getMessage() : 'Not allowed.'], 'warnings' => $warnings, 'label' => null, 'id' => null, 'skipped' => false];
                }
            }
        } catch (Throwable $e) {
            while (DB::transactionLevel() > $level) {
                DB::rollBack();
            }

            throw $e;
        }
        if ($dry) {
            DB::rollBack();
        } else {
            DB::commit();
        }

        return $results;
    }

    /**
     * One row: [label, id].
     *
     * @param  array<string, string>  $v
     * @return array{0: string, 1: string}
     */
    private static function apply(ImportBatch $batch, array $v, User $by): array
    {
        return match ($batch->kind) {
            'assets' => self::asset($batch, $v, $by),
            'staff' => self::staff($v, $by),
            'places' => self::place($v, $by),
            default => self::custody($batch, $v, $by),
        };
    }

    /**
     * @param  array<string, string>  $v
     * @return array{0: string, 1: string}
     */
    private static function asset(ImportBatch $batch, array $v, User $by): array
    {
        $errors = [];
        $category = self::category($v['category'] ?? '');
        if ($category === null) {
            $errors['category'] = 'No category of this name or code.';
        }
        $sub = $category !== null ? ResourceSubcategory::query()->where('category_id', $category->id)->whereRaw('lower(name) = ?', [mb_strtolower(trim($v['subcategory'] ?? ''))])->first() : null;
        if ($category !== null && $sub === null) {
            $errors['subcategory'] = "No subcategory of this name in {$category->name}: add it under Categories and subcategories first.";
        }
        $branch = self::ref($v, 'branch', fn ($t) => self::branch($t), 'No branch of this code or name.', $errors);
        $location = self::ref($v, 'location', fn ($t) => self::placeId($t), 'No place of this code or name.', $errors);
        $department = self::ref($v, 'department', fn ($t) => self::department($t), 'No department of this name.', $errors);
        $dates = self::dates($v, ['acquired_on', 'warranty_expires_on'], $errors);
        $cost = self::number($v, 'purchase_cost', $errors);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        /** @var ResourceSubcategory $sub */
        $input = [
            'code' => $v['code'] ?? '', 'name' => $v['name'] ?? '', 'type' => $sub->name, 'category_id' => $category?->id, 'subcategory_id' => $sub->id,
            'kind' => 'asset', 'branch_id' => $branch, 'location_id' => $location, 'department_id' => $department, 'acquired_on' => $dates['acquired_on'],
            'warranty_expires_on' => $dates['warranty_expires_on'], 'purchase_cost' => $cost,
            'purchase_currency' => ($v['purchase_currency'] ?? '') !== '' ? $v['purchase_currency'] : null,
            'ownership_type' => ($v['ownership_type'] ?? '') !== '' ? mb_strtolower($v['ownership_type']) : null,
            'condition' => ($v['condition'] ?? '') !== '' ? mb_strtolower($v['condition']) : null,
            'useful_life_months' => ($v['useful_life_months'] ?? '') !== '' ? $v['useful_life_months'] : null,
        ];
        foreach (['manufacturer', 'model', 'serial_number', 'barcode', 'asset_tag', 'supplier', 'purchase_reference', 'description'] as $field) {
            $input[$field] = ($v[$field] ?? '') !== '' ? $v[$field] : null;
        }
        $resource = app(ResourceController::class)->registerImported(array_filter($input, fn ($x) => $x !== null), $by, $batch->reference);

        return [$resource->label(), $resource->id];
    }

    /**
     * @param  array<string, string>  $v
     * @return array{0: string, 1: string}
     */
    private static function staff(array $v, User $by): array
    {
        abort_unless(Personnel::manages(), 403, 'You do not manage staff.');
        $errors = [];
        $data = [
            'name' => $v['name'] ?? '', 'employee_id' => self::nullable($v, 'employee_id'), 'email' => self::nullable($v, 'email'),
            'phone' => self::nullable($v, 'phone'), 'job_title' => self::nullable($v, 'job_title'),
            'branch_id' => self::ref($v, 'branch', fn ($t) => self::branch($t), 'No branch of this code or name.', $errors),
            'department_id' => self::ref($v, 'department', fn ($t) => self::department($t), 'No department of this name.', $errors),
            'office_id' => self::ref($v, 'office', fn ($t) => self::placeId($t), 'No office of this code or name.', $errors),
            'employment_status' => self::status($v['employment_status'] ?? ''),
            'started_on' => self::dates($v, ['started_on'], $errors)['started_on'],
        ];
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $data = Validator::make($data, Personnel::rules())->validate();
        $person = Personnel::add($data, $by);

        return [$person->name, $person->id];
    }

    /**
     * @param  array<string, string>  $v
     * @return array{0: string, 1: string}
     */
    private static function place(array $v, User $by): array
    {
        $errors = [];
        $kind = mb_strtolower(trim($v['kind'] ?? ''));
        if (! in_array($kind, ['office', 'store'], true)) {
            $errors['kind'] = 'Say office or store.';
        }
        $data = [
            'name' => $v['name'] ?? '', 'code' => self::nullable($v, 'code'),
            'branch_id' => self::ref($v, 'branch', fn ($t) => self::branch($t), 'No branch of this code or name.', $errors),
            'department_id' => self::ref($v, 'department', fn ($t) => self::department($t), 'No department of this name.', $errors),
            'office_type' => self::nullable($v, 'office_type'), 'building' => self::nullable($v, 'building'), 'floor' => self::nullable($v, 'floor'),
            'room' => self::nullable($v, 'room'), 'description' => self::nullable($v, 'description'),
            'responsible_person_id' => self::ref($v, 'responsible', fn ($t) => self::person($t)?->id, 'No active staff member with this employee ID, email or name.', $errors),
        ];
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $place = Organization::savePlace(null, $kind, $data, $by);

        return [$place->name, $place->id];
    }

    /**
     * @param  array<string, string>  $v
     * @return array{0: string, 1: string}
     */
    private static function custody(ImportBatch $batch, array $v, User $by): array
    {
        $errors = [];
        $asset = Assets::visible()->where('kind', 'asset')->whereRaw('upper(code) = ?', [mb_strtoupper(trim($v['asset'] ?? ''))])->first();
        if ($asset === null) {
            $errors['asset'] = 'No registered asset with this ID.';
        }
        $to = mb_strtolower(trim($v['assign_to'] ?? ''));
        $target = trim($v['target'] ?? '');
        [$type, $id] = match ($to) {
            'staff' => ($p = self::person($target)) !== null ? ($p->user_id !== null ? ['user', $p->user_id] : ['person', $p->id]) : [null, null],
            'office', 'store' => ($l = self::placeId($target)) !== null ? ['location', $l] : [null, null],
            'department' => ($d = self::department($target)) !== null ? ['department', $d] : [null, null],
            default => [null, null],
        };
        if (! in_array($to, ['staff', 'office', 'store', 'department'], true)) {
            $errors['assign_to'] = 'Say staff, office, store or department.';
        } elseif ($id === null) {
            $errors['target'] = match ($to) {
                'staff' => 'No active staff member with this employee ID, email or name.',
                'department' => 'No department of this name.',
                default => "No {$to} of this code or name.",
            };
        }
        $accountable = self::ref($v, 'accountable', fn ($t) => self::person($t)?->id, 'No active staff member with this employee ID, email or name.', $errors);
        $dates = self::dates($v, ['starts_on', 'expected_return_on'], $errors);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        /** @var LogResource $asset */
        $custody = Assignments::makeCustodian($asset, [
            'target_type' => $type, 'target_id' => $id, 'accountable_person_id' => $accountable, 'starts_on' => $dates['starts_on'],
            'expected_return_on' => $dates['expected_return_on'], 'allocation_type' => self::nullable($v, 'allocation_type'),
            'condition' => ($c = self::nullable($v, 'condition')) !== null ? mb_strtolower($c) : null,
            'note' => trim(($v['note'] ?? '').' (import '.$batch->reference.')'),
        ], $by);

        return ["{$asset->label()} → {$custody->holder()}", $custody->id];
    }

    // ---- reading, mapping and references ----

    /** @return array{0: list<string>, 1: array<int, array<string, string>>} headers, line => header => value */
    private static function read(UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $lines = [];
        if ($extension === 'xlsx') {
            $reader = new XlsxReader;
            $reader->open((string) $file->getRealPath());
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $lines[] = array_map(fn ($cell) => self::cell($cell->getValue()), $row->getCells());
                }
                break;
            }
            $reader->close();
        } elseif (in_array($extension, ['csv', 'txt'], true)) {
            $handle = fopen((string) $file->getRealPath(), 'r');
            if ($handle === false) {
                throw ValidationException::withMessages(['file' => 'The file could not be read.']);
            }
            while (($row = fgetcsv($handle, escape: '')) !== false) {
                $lines[] = array_map(fn ($c) => (string) $c, $row);
            }
            fclose($handle);
        } else {
            throw ValidationException::withMessages(['file' => 'Upload a CSV or Excel (.xlsx) file.']);
        }
        if ($lines === []) {
            return [[], []];
        }
        $headers = array_map(fn ($h) => trim(str_replace("\u{FEFF}", '', $h)), array_shift($lines));
        $rows = [];
        foreach ($lines as $i => $cells) {
            if (implode('', array_map('trim', $cells)) === '') {
                continue;
            }
            $row = [];
            foreach ($headers as $c => $h) {
                if ($h !== '') {
                    $row[$h] = trim($cells[$c] ?? '');
                }
            }
            $rows[$i + 2] = $row;
        }

        return [array_values(array_filter($headers, fn ($h) => $h !== '')), $rows];
    }

    private static function cell(mixed $value): string
    {
        return match (true) {
            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
            is_bool($value) => $value ? 'yes' : 'no',
            is_float($value) && floor($value) === $value => (string) (int) $value,
            is_scalar($value) => (string) $value,
            default => '',
        };
    }

    /**
     * Header → field by key or label, case and spacing ignored.
     *
     * @param  list<string>  $headers
     * @return array<string, string>
     */
    private static function guess(string $kind, array $headers): array
    {
        $norm = fn (string $s) => preg_replace('/[^a-z0-9]/', '', mb_strtolower($s));
        $out = [];
        foreach (self::FIELDS[$kind] as $field => [$label]) {
            foreach ($headers as $h) {
                if (in_array($norm($h), [$norm($field), $norm($label)], true)) {
                    $out[$field] = $h;
                    break;
                }
            }
        }

        return $out;
    }

    /** @return array<string, string> field => value */
    private static function mapped(ImportBatch $batch, ImportRow $row): array
    {
        $out = [];
        foreach ($batch->mapping ?? [] as $field => $header) {
            $out[$field] = trim((string) ($row->values[$header] ?? ''));
        }

        return $out;
    }

    /** @return array<string, string> import field => message */
    private static function messages(string $kind, ValidationException $e): array
    {
        // The services' field names, read back as the import's columns.
        $alias = ['category_id' => 'category', 'subcategory_id' => 'subcategory', 'branch_id' => 'branch', 'location_id' => 'location',
            'department_id' => 'department', 'office_id' => 'office', 'responsible_person_id' => 'responsible', 'target_id' => 'target',
            'accountable_person_id' => 'accountable', 'type' => 'subcategory'];
        $out = [];
        foreach ($e->errors() as $field => $messages) {
            $key = $alias[$field] ?? (array_key_exists(explode('.', $field)[0], self::FIELDS[$kind]) ? explode('.', $field)[0] : $field);
            $out[$key] = (string) ($messages[0] ?? 'Invalid.');
        }

        return $out;
    }

    private static function mustBeOpen(ImportBatch $batch): void
    {
        abort_unless(self::may($batch->kind), 403);
        if (in_array($batch->status, ['executed', 'cancelled'], true)) {
            throw ValidationException::withMessages(['batch' => 'This batch is '.mb_strtolower(ImportBatch::STATUSES[$batch->status]).'.']);
        }
    }

    /**
     * @param  array<string, string>  $v
     * @param  array<string, string>  $errors
     */
    private static function ref(array $v, string $field, \Closure $find, string $message, array &$errors): ?string
    {
        $text = trim($v[$field] ?? '');
        if ($text === '') {
            return null;
        }
        $id = $find($text);
        if ($id === null) {
            $errors[$field] = $message;
        }

        return $id;
    }

    /**
     * @param  array<string, string>  $v
     * @param  list<string>  $fields
     * @param  array<string, string>  $errors
     * @return array<string, string|null>
     */
    private static function dates(array $v, array $fields, array &$errors): array
    {
        $out = [];
        foreach ($fields as $field) {
            $text = trim($v[$field] ?? '');
            $out[$field] = null;
            if ($text === '') {
                continue;
            }
            foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y'] as $format) {
                $date = \DateTimeImmutable::createFromFormat('!'.$format, $text);
                if ($date !== false && $date->format($format) === $text) {
                    $out[$field] = $date->format('Y-m-d');
                    break;
                }
            }
            if ($out[$field] === null && is_numeric($text) && (int) $text > 20000 && (int) $text < 80000) {
                // An Excel serial date kept as a number.
                $out[$field] = CarbonImmutable::create(1899, 12, 30)->addDays((int) $text)->toDateString();
            }
            if ($out[$field] === null) {
                $errors[$field] = 'Not a date: use YYYY-MM-DD or DD/MM/YYYY.';
            }
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $v
     * @param  array<string, string>  $errors
     */
    private static function number(array $v, string $field, array &$errors): ?string
    {
        $text = str_replace([',', ' '], '', trim($v[$field] ?? ''));
        if ($text === '') {
            return null;
        }
        if (! is_numeric($text) || (float) $text < 0) {
            $errors[$field] = 'Not a number.';

            return null;
        }

        return $text;
    }

    /** @param  array<string, string>  $v */
    private static function nullable(array $v, string $field): ?string
    {
        $text = trim($v[$field] ?? '');

        return $text !== '' ? $text : null;
    }

    private static function status(string $text): string
    {
        $key = str_replace([' ', '-'], '_', mb_strtolower(trim($text)));

        return $key === '' ? 'active' : (in_array($key, Person::STATUSES, true) ? $key : $text);
    }

    private static function category(string $text): ?ResourceCategory
    {
        $t = mb_strtolower(trim($text));

        return $t === '' ? null : ResourceCategory::query()->where(fn ($q) => $q->whereRaw('lower(name) = ?', [$t])->orWhereRaw('lower(code) = ?', [$t])->orWhereRaw('lower(key) = ?', [$t]))->first();
    }

    private static function branch(string $text): ?string
    {
        $t = mb_strtolower($text);
        $id = Branch::query()->where(fn ($q) => $q->whereRaw('lower(code) = ?', [$t])->orWhereRaw('lower(name) = ?', [$t]))->value('id');

        return $id !== null ? (string) $id : null;
    }

    private static function placeId(string $text): ?string
    {
        $t = mb_strtolower($text);
        $id = Location::query()->where('active', true)->where(fn ($q) => $q->whereRaw('lower(code) = ?', [$t])->orWhereRaw('lower(name) = ?', [$t]))->value('id');

        return $id !== null ? (string) $id : null;
    }

    private static function department(string $text): ?string
    {
        foreach (Departments::names() as $id => $name) {
            if (mb_strtolower($name) === mb_strtolower($text)) {
                return (string) $id;
            }
        }

        return null;
    }

    private static function person(string $text): ?Person
    {
        $t = mb_strtolower($text);

        return Person::query()->whereNotIn('employment_status', Person::INACTIVE)
            ->where(fn ($q) => $q->whereRaw('lower(employee_id) = ?', [$t])->orWhereRaw('lower(email) = ?', [$t])->orWhereRaw('lower(name) = ?', [$t]))->first();
    }

    /** The stored upload, for the record. */
    public static function file(ImportBatch $batch): ?string
    {
        return Storage::disk(Attachments::DISK)->exists($batch->file_path) ? $batch->file_path : null;
    }
}
