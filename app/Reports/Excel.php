<?php

declare(strict_types=1);

namespace App\Reports;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options;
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
    /** The widest a column gets, in characters. */
    private const WIDEST = 60;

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
        $options = new Options;
        $writer = new Writer($options);
        $widths = array_map(mb_strlen(...), $report->headings());
        $writer->openToFile($path);
        $writer->addRow(self::row($report->headings(), []));
        $areAmounts = array_map(fn (string $heading): bool => in_array($heading, $amounts, true), $report->headings());

        foreach ($report->rows() as $row) {
            $writer->addRow(self::row($row, $areAmounts));
            $widths = array_map(fn (int $width, string $cell): int => max($width, mb_strlen($cell)), $widths, $row);
        }

        // Known only now, and written with the rest of the sheet on closing.
        foreach ($widths as $column => $width) {
            $options->setColumnWidth(min($width, self::WIDEST) + 2, $column + 1);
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
