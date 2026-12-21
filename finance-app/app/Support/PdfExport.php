<?php

namespace App\Support;

use App\Finance\ExportJobs;
use App\Finance\Money;
use App\Models\Workspace;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Miles\PlatformClient\Tenancy\CurrentTenant;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The same table an Excel export holds, as a PDF (?export=<table>&format=pdf):
 * logo and organization, title, period and filters from the request, currency,
 * repeated column headings, page numbers, who generated it and when, and a
 * signature line. XlsxExport::download hands over to this, so every report that
 * exports to Excel exports to PDF with the same authorization, with no
 * per-report code.
 *
 * Up to finance.exports.pdf_row_limit rows (3,000) come straight back. A longer report is not cut: its rows
 * are set aside and built after the response as a zip of PDF parts
 * (App\Finance\ExportJobs), which the person finds under Exports. Only above
 * ExportJobs::MAX_ROWS is it cut, and the last part says so.
 */
final class PdfExport
{
    /**
     * @param  array<string, string>  $columns  heading => row key; keys ending in "Minor" are amounts
     * @param  iterable<array<string, mixed>>  $rows
     */
    public static function download(string $name, array $columns, iterable $rows, int $decimals): StreamedResponse
    {
        $keys = array_values($columns);
        $body = [];
        $overflow = null;
        $path = null;
        $count = 0;
        $truncatedAt = 0;
        foreach ($rows as $row) {
            $line = array_map(fn (string $key) => self::text($key, $row[$key] ?? null, $decimals), $keys);
            if ($overflow === null && count($body) >= (int) config('finance.exports.pdf_row_limit')) {
                $organizationId = (string) Workspace::query()->value('organization_id');
                $path = ExportJobs::directory($organizationId).'/'.Str::uuid7().'.rows';
                Storage::disk(ExportJobs::DISK)->makeDirectory(dirname($path));
                $overflow = fopen(Storage::disk(ExportJobs::DISK)->path($path), 'w') ?: throw new \RuntimeException('The report could not be set aside.');
                foreach ($body as $buffered) {
                    fwrite($overflow, json_encode($buffered, JSON_UNESCAPED_UNICODE)."\n");
                }
                $body = [];
            }
            if ($overflow !== null) {
                if ($count >= ExportJobs::MAX_ROWS) {
                    $truncatedAt = $count;
                    break;
                }
                fwrite($overflow, json_encode($line, JSON_UNESCAPED_UNICODE)."\n");
            } else {
                $body[] = $line;
            }
            $count++;
        }

        $params = self::params($name, $columns);
        if ($overflow === null) {
            $content = self::render($params, $body, false, null);

            return response()->streamDownload(function () use ($content) {
                echo $content;
            }, "{$name}.pdf", ['Content-Type' => 'application/pdf']);
        }

        fclose($overflow);
        app(ExportJobs::class)->queuePdf($name, $params + ['truncatedAt' => $truncatedAt], (string) $path, $count, Auth::user());

        throw new HttpResponseException(back()->with('success', 'This report has '.number_format($count).' rows: its PDF is being prepared in parts. Find it under Exports in a few minutes.'));
    }

    /**
     * The PDF's bytes.
     *
     * @param  array<string, mixed>  $params  from params()
     * @param  list<list<string>>  $rows  already formatted
     */
    public static function render(array $params, array $rows, bool $truncated, ?string $part): string
    {
        return Pdf::loadView('pdf.table', $params + [
            'rows' => $rows,
            'truncated' => $truncated,
            'limit' => (int) ($params['truncatedAt'] ?? 0),
            'part' => $part,
            'logo' => self::logo(),
        ])->setPaper('a4', count($params['headings']) > 6 ? 'landscape' : 'portrait')->output();
    }

    /**
     * What every part of a report shares.
     *
     * @param  array<string, string>  $columns
     * @return array<string, mixed>
     */
    private static function params(string $name, array $columns): array
    {
        $filters = collect(request()->query())->except(['export', 'format', 'page'])->filter(fn ($v) => is_scalar($v) && $v !== '')
            ->map(fn ($v, $k) => Str::headline((string) $k).': '.$v)->implode('  ·  ');

        return [
            'organization' => (string) Workspace::query()->value('display_name'),
            'title' => Str::headline(preg_replace('/-\d{4}-\d{2}-\d{2}.*$/', '', $name) ?? $name),
            'filters' => $filters,
            'currency' => Money::currency(),
            'headings' => array_keys($columns),
            'numeric' => array_map(fn (string $key) => str_ends_with($key, 'Minor'), array_values($columns)),
            'by' => (string) Auth::user()?->name,
            'at' => now()->format('Y-m-d H:i'),
        ];
    }

    /**
     * The business logo the owner set on the platform, as a data URI, kept a month by its URL
     * (a new logo has a new URL). None if there is no logo or it cannot be fetched.
     */
    private static function logo(): ?string
    {
        $url = app(CurrentTenant::class)->get()?->logoUrl;
        if ($url === null) {
            return null;
        }
        $key = 'finance:pdf-logo:'.sha1($url);
        if (is_string($cached = Cache::get($key))) {
            return $cached;
        }

        try {
            $response = Http::timeout(5)->get($url);
        } catch (Throwable) {
            return null;
        }
        $mime = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));
        if (! $response->successful() || ! in_array($mime, ['image/png', 'image/jpeg'], true)) {
            return null;
        }
        $data = 'data:'.$mime.';base64,'.base64_encode($response->body());
        Cache::put($key, $data, now()->addDays(30));

        return $data;
    }

    private static function text(string $key, mixed $value, int $decimals): string
    {
        if (is_int($value) && str_ends_with($key, 'Minor')) {
            return number_format($value / (10 ** $decimals), $decimals);
        }

        return match (true) {
            is_bool($value) => $value ? 'yes' : 'no',
            is_scalar($value) => (string) $value,
            default => '',
        };
    }
}
