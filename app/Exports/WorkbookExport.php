<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class WorkbookExport implements Export, WithMultipleSheets
{
    /** @param array<string, array<int, array<int, mixed>>> $sheets */
    public function __construct(private readonly array $sheets) {}

    public function sheets(): array
    {
        return array_map(fn ($title, $rows) => new SheetExport($title, $rows), array_keys($this->sheets), $this->sheets);
    }
}
