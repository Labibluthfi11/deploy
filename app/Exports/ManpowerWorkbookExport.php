<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class ManpowerWorkbookExport implements WithMultipleSheets
{
    public function __construct(
        private readonly array $summaryRows,
        private readonly array $employeeRows,
        private readonly string $reportDate,
        private readonly string $scopeTitle = 'SELURUH DEPARTEMEN',
        private readonly string $scopeDescription = 'Seluruh departemen dan ruangan aktif',
    ) {}

    public function sheets(): array
    {
        return [
            new ManpowerSheetExport(
                rows: $this->summaryRows,
                columnHeadings: ['Departemen', 'Leader Departemen', 'Ruangan / Tim', 'Leader Ruangan', 'Jumlah Karyawan', 'Hadir Hari Ini', 'Daftar Anggota'],
                widths: ['A' => 24, 'B' => 28, 'C' => 24, 'D' => 28, 'E' => 20, 'F' => 18, 'G' => 52],
                reportTitle: 'RINGKASAN MANPOWER DEPARTEMEN & RUANGAN',
                reportSubtitle: "{$this->scopeDescription} · Kehadiran {$this->reportDate}",
                sheetTitle: 'Ringkasan',
                highlightLastRow: true,
                wrapTextColumn: 'G',
            ),
            new ManpowerSheetExport(
                rows: $this->employeeRows,
                columnHeadings: ['No', 'ID Karyawan', 'Nama Karyawan', 'Tipe Karyawan', 'Departemen', 'Leader Departemen', 'Ruangan / Tim', 'Leader Ruangan', 'Status Kehadiran'],
                widths: ['A' => 7, 'B' => 18, 'C' => 28, 'D' => 18, 'E' => 24, 'F' => 28, 'G' => 24, 'H' => 28, 'I' => 24],
                reportTitle: "DATA MANPOWER {$this->scopeTitle}",
                reportSubtitle: "Karyawan dengan penempatan aktif · Status kehadiran {$this->reportDate}",
                sheetTitle: 'Data Gabungan',
                statusColumn: 'I',
            ),
        ];
    }
}
