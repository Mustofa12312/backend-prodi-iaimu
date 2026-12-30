<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithTitle;

class SheetExport implements Export, FromArray, ShouldAutoSize, WithTitle
{
    public function __construct(private readonly string $title, private readonly array $rows) {}

    public function array(): array
    {
        // Cegah formula injection: teks dari pengguna tidak boleh dieksekusi Excel.
        return array_map(fn ($row) => array_map(
            fn ($cell) => is_string($cell) && preg_match('/^[=+\-@\t\r]/', $cell) && $cell !== '-' ? "'".$cell : $cell, $row
        ), $this->rows);
    }

    public function title(): string
    {
        return mb_substr(preg_replace('/[\\\\\/?*\[\]:]/', ' ', $this->title), 0, 31);
    }
}
