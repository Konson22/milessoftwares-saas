<?php

namespace App\Reports;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * A report as an .xlsx workbook: title, organization, filters and
 * generation time on top, then the table with its totals row.
 */
final class XlsxExport
{
    /**
     * @param  array<string, mixed>  $report
     * @param  list<string>  $filters
     */
    public function download(string $filename, string $organization, array $report, array $filters, string $generated, string $by): BinaryFileResponse
    {
        $path = tempnam(sys_get_temp_dir(), 'report').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);

        $bold = (new Style)->setFontBold();
        $title = (new Style)->setFontBold()->setFontSize(14);
        $header = (new Style)->setFontBold()->setBackgroundColor('DCE6F2');

        $writer->addRow(Row::fromValues([$organization], $title));
        $writer->addRow(Row::fromValues([$report['title']], $bold));
        foreach ($filters as $line) {
            $writer->addRow(Row::fromValues([$line]));
        }
        $writer->addRow(Row::fromValues(['Generated: '.$generated.' by '.$by]));
        $writer->addRow(Row::fromValues(['']));

        $this->table($writer, $report['columns'], $report['rows'], $report['totals'] ?? null, $header, $bold);

        if (! empty($report['extra'])) {
            $writer->addRow(Row::fromValues(['']));
            $writer->addRow(Row::fromValues([$report['extra']['title']], $bold));
            $this->table($writer, $report['extra']['columns'], $report['extra']['rows'], null, $header, $bold);
        }

        foreach ($report['notes'] ?? [] as $note) {
            $writer->addRow(Row::fromValues(['']));
            $writer->addRow(Row::fromValues([$note]));
        }
        $writer->addRow(Row::fromValues(['']));
        $writer->addRow(Row::fromValues(['Miles Booking — Meeting Hall Booking System (Miles Softwares)']));

        $writer->close();

        return response()->download($path, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    /**
     * @param  list<array{key: string, label: string}>  $columns
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>|null  $totals
     */
    private function table(Writer $writer, array $columns, array $rows, ?array $totals, Style $header, Style $bold): void
    {
        $writer->addRow(Row::fromValues(array_column($columns, 'label'), $header));
        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues(array_map(fn ($c) => $this->cell($row[$c['key']] ?? ''), $columns)));
        }
        if ($totals) {
            $writer->addRow(Row::fromValues(array_map(fn ($c) => $this->cell($totals[$c['key']] ?? ''), $columns), $bold));
        }
    }

    private function cell(mixed $value): string|int|float
    {
        return is_int($value) || is_float($value) ? $value : (string) $value;
    }
}
