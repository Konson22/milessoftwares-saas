<?php

namespace App\Finance;

use App\Models\Attachment;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * A complete copy of one organization's books for customer exit or portability:
 * a zip with one CSV per table (every table that carries organization_id, plus
 * bill_payments through its bill), the private supporting documents, and a
 * manifest with counts and SHA-256 checksums. Credentials and platform
 * internals are never included.
 *
 * shortcut: built in the request, not queued, and the zip is staged in a temp file;
 * move to a queued job with an expiring link when an organization's export takes
 * longer than the web timeout.
 */
class DataExport
{
    public const FORMAT_VERSION = 1;

    /** Platform bookkeeping, not the organization's data. */
    private const SKIP = ['platform_provisioned_tenants', 'export_jobs'];

    /**
     * @param  bool  $withPayroll  include the payroll tables (the caller has checked finance.payroll.pay.view)
     * @return string path of a temporary zip file; the caller deletes it
     */
    public function build(string $organizationId, bool $withPayroll = false): string
    {
        $path = tempnam(sys_get_temp_dir(), 'finexp');
        $zip = new ZipArchive;
        if ($path === false || $zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The export file could not be created.');
        }

        $staged = [];
        $tables = [];
        foreach (array_column(Schema::getTables(), 'name') as $table) {
            // Pay is confidential: the payroll tables come only when the person asking may see everyone's pay.
            if (in_array($table, self::SKIP, true) || (! $withPayroll && str_starts_with($table, 'payroll_'))) {
                continue;
            }
            $query = $this->query($table, $organizationId);
            if ($query === null) {
                continue;
            }

            $file = tempnam(sys_get_temp_dir(), 'fintbl');
            $handle = fopen((string) $file, 'w') ?: throw new RuntimeException('The export could not be staged.');
            $columns = Schema::getColumnListing($table);
            fputcsv($handle, $columns, escape: '\\');
            $count = 0;
            foreach ($query->select("{$table}.*")->cursor() as $row) {
                $line = [];
                foreach ($columns as $column) {
                    $value = ((array) $row)[$column] ?? null;
                    $line[] = is_bool($value) ? (int) $value : $value;
                }
                fputcsv($handle, $line, escape: '\\');
                $count++;
            }
            fclose($handle);
            $zip->addFile((string) $file, "data/{$table}.csv");
            $staged[] = $file;
            $tables[$table] = ['file' => "data/{$table}.csv", 'rows' => $count, 'sha256' => hash_file('sha256', (string) $file)];
        }

        $documents = [];
        foreach (Attachment::query()->when(! $withPayroll, fn ($query) => $query->where('subject_type', '!=', 'payroll_run'))->get() as $attachment) {
            if (! Storage::disk(Attachments::DISK)->exists($attachment->path)) {
                $documents[] = ['id' => $attachment->id, 'name' => $attachment->name, 'missing' => true];

                continue;
            }
            $entry = "documents/{$attachment->id}-".preg_replace('/[^A-Za-z0-9._-]/', '_', $attachment->name);
            $zip->addFromString($entry, (string) Storage::disk(Attachments::DISK)->get($attachment->path));
            $documents[] = ['id' => $attachment->id, 'file' => $entry, 'sha256' => $attachment->sha256, 'size' => $attachment->size];
        }

        $zip->addFromString('README.txt', self::readme($organizationId));
        $zip->addFromString('manifest.json', json_encode([
            'format_version' => self::FORMAT_VERSION,
            'product' => 'finance',
            'organization_id' => $organizationId,
            'generated_at' => now()->toIso8601String(),
            'note' => 'Amounts are integers in minor units. Credentials and platform internals are excluded.',
            'tables' => $tables,
            'documents' => $documents,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $zip->close();
        foreach ($staged as $file) {
            @unlink((string) $file);
        }

        return $path;
    }

    /** What a person opening the zip needs to know (the full guide is docs/exit-data-handover.md). */
    private static function readme(string $organizationId): string
    {
        return implode("\n", [
            'Miles Finance: complete export of the books of organization '.$organizationId,
            'Generated '.now()->toIso8601String().', format version '.self::FORMAT_VERSION.'.',
            '',
            'data/*.csv      one file per record type; the first row names the columns. Amounts are whole minor units',
            '                (cents, or the currency\'s smallest unit): 12345 is 123.45 in a currency with two decimals.',
            'documents/      the supporting documents, named <attachment id>-<original name>.',
            'manifest.json   row counts and SHA-256 checksums of every file, to verify the copy is complete and unaltered.',
            '',
            'Not included: passwords and platform credentials. Payroll files (payroll_*.csv) are present only when the export was requested by someone allowed to see all pay.',
            'Journals are append-only: a correction is a reversing journal, so the files hold the full history.',
        ])."\n";
    }

    /**
     * @return Builder|null null when the table is not the organization's data
     */
    private function query(string $table, string $organizationId): ?Builder
    {
        if ($table === 'bill_payments') {
            return DB::table($table)->whereIn('bill_id', DB::table('bills')->where('organization_id', $organizationId)->select('id'));
        }

        return Schema::hasColumn($table, 'organization_id') ? DB::table($table)->where("{$table}.organization_id", $organizationId) : null;
    }
}
