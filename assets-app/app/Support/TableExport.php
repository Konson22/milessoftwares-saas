<?php

namespace App\Support;

use Barryvdh\DomPDF\Facade\Pdf;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One table as CSV, Excel (.xlsx) or PDF (ADR-0039 D3, brief §25).
 */
final class TableExport
{
    /**
     * @param  array<string, string>  $columns  key => heading
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $applied  the filters, in words, printed on the PDF
     */
    public static function download(string $format, string $name, string $title, array $columns, array $rows, array $applied = [], ?string $organization = null): Response
    {
        $values = fn (array $row) => array_map(fn ($key) => is_scalar($row[$key] ?? null) ? $row[$key] : (($row[$key] ?? null) === null ? '' : json_encode($row[$key])), array_keys($columns));

        return match ($format) {
            'xlsx' => new StreamedResponse(function () use ($columns, $rows, $values) {
                $writer = new Writer;
                $writer->openToFile('php://output');
                $writer->addRow(Row::fromValues(array_values($columns)));
                foreach ($rows as $row) {
                    $writer->addRow(Row::fromValues($values($row)));
                }
                $writer->close();
            }, 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => "attachment; filename=\"{$name}.xlsx\"",
            ]),
            'pdf' => Pdf::loadView('logbook.table-pdf', [
                'title' => $title, 'columns' => $columns, 'rows' => $rows, 'applied' => $applied, 'organization' => $organization,
            ])->setPaper('a4', count($columns) > 6 ? 'landscape' : 'portrait')->download("{$name}.pdf"),
            default => response()->streamDownload(function () use ($columns, $rows, $values) {
                $out = fopen('php://output', 'w');
                if ($out === false) {
                    return;
                }
                fputcsv($out, array_values($columns), escape: '');
                foreach ($rows as $row) {
                    fputcsv($out, $values($row), escape: '');
                }
                fclose($out);
            }, "{$name}.csv", ['Content-Type' => 'text/csv']),
        };
    }
}
