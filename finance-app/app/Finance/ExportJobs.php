<?php

namespace App\Finance;

use App\Models\ExportJob;
use App\Models\User;
use App\Support\PdfExport;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Exports too big for a web request (RFQ 5.12.22, 6.4.06-08): a report of more rows than one PDF
 * holds, and the complete export of the books. They are built after the response is sent (no queue
 * worker is needed), kept for a week for the person who asked, and then removed. Asking for one and
 * downloading it are audited. A large PDF report comes as a zip of consecutive PDF parts, each with
 * the same header and the part number, so nothing is dropped.
 *
 * shortcut: runs in the web process after the response, so a very large export holds one worker for
 * its duration; move to a queue worker with the database queue when exports take more than a few
 * minutes. Reports are capped at MAX_ROWS rows; the last part says so and Excel has every row.
 */
class ExportJobs
{
    public const MAX_ROWS = 50000;

    public const KEEP_DAYS = 7;

    public const DISK = 'local';

    public function __construct(private readonly Audit $audit, private readonly DataExport $data) {}

    /**
     * @param  array<string, mixed>  $params  what PdfExport::render needs
     */
    public function queuePdf(string $name, array $params, string $sourcePath, int $rows, User $by): ExportJob
    {
        $job = ExportJob::query()->create([
            'kind' => 'pdf', 'name' => $name, 'status' => ExportJob::QUEUED, 'params' => $params,
            'source_path' => $sourcePath, 'rows_total' => $rows, 'requested_by' => $by->id,
            'expires_at' => now()->addDays(self::KEEP_DAYS),
        ]);
        $this->audit->record('export.requested', $job, null, ['kind' => 'pdf', 'name' => $name, 'rows' => $rows], $by);
        $this->dispatch($job);

        return $job;
    }

    public function queueFull(string $organizationId, User $by, bool $withPayroll = false): ExportJob
    {
        $job = ExportJob::query()->create([
            'kind' => 'full', 'name' => 'finance-export-'.now()->format('Ymd-His'), 'status' => ExportJob::QUEUED,
            'params' => ['organization_id' => $organizationId, 'payroll' => $withPayroll], 'requested_by' => $by->id, 'expires_at' => now()->addDays(self::KEEP_DAYS),
        ]);
        $this->audit->record('export.requested', $job, null, ['kind' => 'full', 'name' => $job->name, 'format_version' => DataExport::FORMAT_VERSION, 'payroll' => $withPayroll], $by);
        $this->dispatch($job);

        return $job;
    }

    /**
     * Builds it. Safe to call twice: only a queued export is built.
     */
    public function run(string $jobId): void
    {
        $job = ExportJob::query()->find($jobId);
        if ($job === null || $job->status !== ExportJob::QUEUED) {
            return;
        }
        $job->forceFill(['status' => ExportJob::RUNNING, 'started_at' => now()])->save();
        @set_time_limit(0);
        @ini_set('memory_limit', '1024M');

        try {
            $relative = $job->kind === 'pdf' ? $this->buildPdf($job) : $this->buildFull($job);
            $disk = Storage::disk(self::DISK);
            $job->forceFill([
                'status' => ExportJob::READY, 'result_path' => $relative, 'size' => $disk->size($relative),
                'sha256' => hash_file('sha256', $disk->path($relative)), 'completed_at' => now(),
            ])->save();
            $this->audit->record('export.ready', $job, null, ['kind' => $job->kind, 'size' => $job->size, 'sha256' => $job->sha256], $job->requester);
        } catch (Throwable $e) {
            report($e);
            $job->forceFill(['status' => ExportJob::FAILED, 'error' => Str::limit($e->getMessage(), 500), 'completed_at' => now()])->save();
            $this->audit->record('export.failed', $job, null, ['kind' => $job->kind], $job->requester);
        } finally {
            if ($job->source_path !== null) {
                Storage::disk(self::DISK)->delete($job->source_path);
            }
        }
    }

    /**
     * Removes files past their week and marks them expired.
     *
     * @return int how many were removed
     */
    public function purgeExpired(): int
    {
        $count = 0;
        foreach (ExportJob::acrossTenants()->whereIn('status', [ExportJob::READY, ExportJob::FAILED])->whereNotNull('expires_at')->where('expires_at', '<', now())->get() as $job) {
            if ($job->result_path !== null) {
                Storage::disk(self::DISK)->delete($job->result_path);
            }
            $job->forceFill(['status' => ExportJob::EXPIRED, 'result_path' => null])->save();
            $count++;
        }

        return $count;
    }

    /** Where a new export's files go, per organization. */
    public static function directory(string $organizationId): string
    {
        return "exports/{$organizationId}";
    }

    private function dispatch(ExportJob $job): void
    {
        $id = $job->id;
        if (config('finance.exports.inline')) {
            $this->run($id);

            return;
        }
        // After the response is sent, in this process, so no queue worker is needed.
        defer(fn () => app(self::class)->run($id));
    }

    private function buildPdf(ExportJob $job): string
    {
        $disk = Storage::disk(self::DISK);
        $source = $job->source_path !== null && $disk->exists($job->source_path) ? $disk->path($job->source_path) : throw new RuntimeException('The rows of this report are gone.');
        $params = (array) $job->params;
        $partRows = max(1, (int) config('finance.exports.pdf_part_rows'));
        $parts = (int) max(1, ceil(((int) $job->rows_total) / $partRows));
        $target = self::directory($job->organization_id).'/'.$job->id.'.zip';
        $disk->makeDirectory(dirname($target));

        $zip = new ZipArchive;
        if ($zip->open($disk->path($target), ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The export file could not be created.');
        }
        $handle = fopen($source, 'r') ?: throw new RuntimeException('The rows could not be read.');
        $part = 0;
        $body = [];
        $flush = function () use (&$body, &$part, $parts, $params, $zip, $job) {
            if ($body === []) {
                return;
            }
            $part++;
            $label = $parts > 1 ? "Part {$part} of {$parts}" : null;
            $zip->addFromString(sprintf('%s-part-%02d.pdf', $job->name, $part), PdfExport::render($params, $body, $part === $parts && ((int) ($params['truncatedAt'] ?? 0)) > 0, $label));
            $body = [];
        };
        while (($line = fgets($handle)) !== false) {
            $body[] = (array) json_decode($line, true);
            if (count($body) >= $partRows) {
                $flush();
            }
        }
        fclose($handle);
        $flush();
        $zip->close();

        return $target;
    }

    private function buildFull(ExportJob $job): string
    {
        $disk = Storage::disk(self::DISK);
        $built = $this->data->build((string) ($job->params['organization_id'] ?? $job->organization_id), (bool) ($job->params['payroll'] ?? false));
        $target = self::directory($job->organization_id).'/'.$job->id.'.zip';
        $disk->makeDirectory(dirname($target));
        if (! @rename($built, $disk->path($target))) {
            copy($built, $disk->path($target));
            @unlink($built);
        }

        return $target;
    }
}
