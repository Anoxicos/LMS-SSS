<?php

namespace App\Exports\Sheets;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class KpiSheet extends DefaultValueBinder implements
    FromArray,
    ShouldAutoSize,
    WithCustomValueBinder,
    WithStrictNullComparison,
    WithStyles,
    WithTitle
{
    public function __construct(private string $title, private array $rows, private int $headingRow)
    {
    }

    public function title(): string
    {
        return $this->title;
    }

    public function array(): array
    {
        return $this->rows;
    }

    /** Names come from users: keep them as text so that one starting with "=" never becomes a formula. */
    public function bindValue(Cell $cell, $value): bool
    {
        if (!is_string($value)) {
            return parent::bindValue($cell, $value);
        }

        $cell->setValueExplicit($value, DataType::TYPE_STRING);
        // Excel would otherwise read the text as a formula once someone edits the cell.
        if (preg_match('/^[=+\-@\t\r]/', $value)) {
            $cell->getStyle()->setQuotePrefix(true);
        }

        return true;
    }

    public function styles(Worksheet $sheet): array
    {
        return [$this->headingRow => ['font' => ['bold' => true]]];
    }
}
