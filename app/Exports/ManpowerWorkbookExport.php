<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class ManpowerWorkbookExport implements WithMultipleSheets
{
    public function __construct(
        private readonly array $summaryRows,
        private readonly array $employeeRows,
        private readonly string $reportDate,
    ) {
    }

    public function sheets(): array
    {
        return [
            new ManpowerSheetExport(
                rows: $this->summaryRows,
                columnHeadings: ['Departemen', 'Ruangan', 'Leader Ruangan', 'Jumlah Karyawan', 'Hadir Hari Ini'],
                widths: ['A' => 24, 'B' => 24, 'C' => 28, 'D' => 20, 'E' => 18],
                reportTitle: 'RINGKASAN MANPOWER PER RUANGAN',
                reportSubtitle: "Data seluruh ruangan aktif · Kehadiran {$this->reportDate}",
                sheetTitle: 'Ringkasan',
                highlightLastRow: true,
            ),
            new ManpowerSheetExport(
                rows: $this->employeeRows,
                columnHeadings: ['No', 'ID Karyawan', 'Nama Karyawan', 'Tipe Karyawan', 'Departemen', 'Ruangan', 'Leader Ruangan', 'Status Kehadiran'],
                widths: ['A' => 7, 'B' => 18, 'C' => 28, 'D' => 18, 'E' => 24, 'F' => 24, 'G' => 28, 'H' => 24],
                reportTitle: 'DATA MANPOWER SELURUH RUANGAN',
                reportSubtitle: "Karyawan dengan penempatan aktif · Status kehadiran {$this->reportDate}",
                sheetTitle: 'Data Gabungan',
                statusColumn: 'H',
            ),
        ];
    }
}
