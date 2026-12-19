<?php

namespace App\Support;

use App\Finance\Money;
use App\Models\Workspace;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The same table an Excel export holds, as a PDF (?export=<table>&format=pdf):
 * organization, title, period and filters from the request, currency, repeated
 * column headings, page numbers, who generated it and when, and a signature
 * line. XlsxExport::download hands over to this, so every report that exports
 * to Excel exports to PDF with the same authorization, with no per-report code.
 *
 * shortcut: capped at ROW_LIMIT rows (dompdf holds the document in memory);
 * the PDF says so and the Excel file has every row.
 */
final class PdfExport
{
    public const ROW_LIMIT = 3000;

    /**
     * @param  array<string, string>  $columns  heading => row key; keys ending in "Minor" are amounts
     * @param  iterable<array<string, mixed>>  $rows
     */
    public static function download(string $name, array $columns, iterable $rows, int $decimals): StreamedResponse
    {
        $body = [];
        $truncated = false;
        foreach ($rows as $row) {
            if (count($body) >= self::ROW_LIMIT) {
                $truncated = true;
                break;
            }
            $body[] = array_map(fn (string $key) => self::text($key, $row[$key] ?? null, $decimals), array_values($columns));
        }

        $filters = collect(request()->query())->except(['export', 'format', 'page'])->filter(fn ($v) => is_scalar($v) && $v !== '')
            ->map(fn ($v, $k) => Str::headline((string) $k).': '.$v)->implode('  ·  ');

        $pdf = Pdf::loadView('pdf.table', [
            'organization' => (string) Workspace::query()->value('display_name'),
            'title' => Str::headline(preg_replace('/-\d{4}-\d{2}-\d{2}.*$/', '', $name) ?? $name),
            'filters' => $filters,
            'currency' => Money::currency(),
            'headings' => array_keys($columns),
            'numeric' => array_map(fn (string $key) => str_ends_with($key, 'Minor'), array_values($columns)),
            'rows' => $body,
            'truncated' => $truncated,
            'limit' => self::ROW_LIMIT,
            'by' => (string) Auth::user()?->name,
            'at' => now()->format('Y-m-d H:i'),
        ])->setPaper('a4', count($columns) > 6 ? 'landscape' : 'portrait');
        $content = $pdf->output();

        return response()->streamDownload(function () use ($content) {
            echo $content;
        }, "{$name}.pdf", ['Content-Type' => 'application/pdf']);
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
