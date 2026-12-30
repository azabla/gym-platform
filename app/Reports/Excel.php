<?php

declare(strict_types=1);

namespace App\Reports;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Writes a report to an Excel download with its cells as text (ADR 0086), so
 * Excel neither shortens a long account number nor drops the zeros it starts
 * with, as it does when it opens a CSV file, and runs nothing as a formula.
 * Only the columns named as amounts are numbers, to add up.
 */
final class Excel
{
    /**
     * @param  list<string>  $amounts  the headings of the columns that are amounts
     */
    public static function download(Report $report, array $amounts = []): StreamedResponse
    {
        return response()->streamDownload(function () use ($report, $amounts): void {
            $path = (string) tempnam(sys_get_temp_dir(), 'excel');

            try {
                self::write($report, $path, $amounts);
                readfile($path);
            } finally {
                unlink($path);
            }
        }, preg_replace('/\.csv$/', '.xlsx', $report->filename()), ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /**
     * @param  list<string>  $amounts  the headings of the columns that are amounts
     */
    public static function write(Report $report, string $path, array $amounts = []): void
    {
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->addRow(self::row($report->headings(), []));
        $areAmounts = array_map(fn (string $heading): bool => in_array($heading, $amounts, true), $report->headings());

        foreach ($report->rows() as $row) {
            $writer->addRow(self::row($row, $areAmounts));
        }

        $writer->close();
    }

    /**
     * @param  list<string>  $cells
     * @param  list<bool>  $areAmounts
     */
    private static function row(array $cells, array $areAmounts): Row
    {
        // Not Row::fromValues(), which makes a formula of text starting with "=".
        return new Row(array_map(
            fn (string $cell, int $column): Cell => ($areAmounts[$column] ?? false) ? new NumericCell((float) $cell, (new Style)->setFormat('0.00')) : new StringCell($cell, null),
            $cells,
            array_keys($cells),
        ));
    }
}
