<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ManpowerSheetExport extends DefaultValueBinder implements FromCollection, WithColumnWidths, WithCustomValueBinder, WithHeadings, WithStyles, WithTitle
{
    public function __construct(
        private readonly array $rows,
        private readonly array $columnHeadings,
        private readonly array $widths,
        private readonly string $reportTitle,
        private readonly string $reportSubtitle,
        private readonly string $sheetTitle,
        private readonly bool $highlightLastRow = false,
        private readonly ?string $statusColumn = null,
        private readonly ?string $wrapTextColumn = null,
    ) {}

    public function collection(): Collection
    {
        return collect($this->rows);
    }

    public function headings(): array
    {
        return $this->columnHeadings;
    }

    public function columnWidths(): array
    {
        return $this->widths;
    }

    public function title(): string
    {
        return substr(str_replace(['\\', '/', '?', '*', '[', ']', ':'], '-', $this->sheetTitle), 0, 31);
    }

    public function bindValue(Cell $cell, mixed $value): bool
    {
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function styles(Worksheet $sheet): array
    {
        $lastColumn = $sheet->getHighestColumn();
        $sheet->insertNewRowBefore(1, 2);
        $sheet->mergeCells("A1:{$lastColumn}1");
        $sheet->mergeCells("A2:{$lastColumn}2");
        $sheet->setCellValue('A1', $this->reportTitle);
        $sheet->setCellValue('A2', $this->reportSubtitle);
        $sheet->getRowDimension(1)->setRowHeight(26);
        $sheet->getRowDimension(2)->setRowHeight(21);
        $sheet->getRowDimension(3)->setRowHeight(28);

        $sheet->getStyle("A1:{$lastColumn}1")->applyFromArray([
            'font' => ['bold' => true, 'size' => 16, 'color' => ['rgb' => '172554']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getStyle("A2:{$lastColumn}2")->applyFromArray([
            'font' => ['size' => 10, 'color' => ['rgb' => '64748B']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getStyle("A3:{$lastColumn}3")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '4338CA']],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
                'wrapText' => true,
            ],
            'borders' => [
                'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']],
            ],
        ]);

        $lastRow = max(3, $sheet->getHighestRow());
        if ($lastRow > 3) {
            $sheet->getStyle("A4:{$lastColumn}{$lastRow}")->applyFromArray([
                'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
                'borders' => [
                    'bottom' => ['borderStyle' => Border::BORDER_HAIR, 'color' => ['rgb' => 'E2E8F0']],
                ],
            ]);
        }

        if ($this->highlightLastRow && $lastRow > 3) {
            $sheet->getStyle("A{$lastRow}:{$lastColumn}{$lastRow}")->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => '1E293B']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E0E7FF']],
            ]);
        }

        if ($this->statusColumn !== null && $lastRow > 3) {
            for ($row = 4; $row <= $lastRow; $row++) {
                $status = (string) $sheet->getCell("{$this->statusColumn}{$row}")->getValue();
                $color = match (true) {
                    $status === 'Hadir' => 'DCFCE7',
                    str_starts_with($status, 'Izin') => 'FEF3C7',
                    str_starts_with($status, 'Sakit') => 'E0E7FF',
                    default => null,
                };

                if ($color !== null) {
                    $sheet->getStyle("{$this->statusColumn}{$row}")->applyFromArray([
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $color]],
                    ]);
                }
            }
        }

        if ($this->wrapTextColumn !== null && $lastRow > 3) {
            $sheet->getStyle("{$this->wrapTextColumn}4:{$this->wrapTextColumn}{$lastRow}")
                ->getAlignment()
                ->setWrapText(true);
        }

        $sheet->setAutoFilter("A3:{$lastColumn}{$lastRow}");
        $sheet->freezePane('A4');

        return [];
    }
}
