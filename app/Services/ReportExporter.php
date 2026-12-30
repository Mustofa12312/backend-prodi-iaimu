<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Exports\WorkbookExport;
use App\Models\Institution;
use App\Models\Report;
use Barryvdh\DomPDF\Facade\Pdf;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;

class ReportExporter
{
    public function pdf(Report $report): string
    {
        $this->ensureGenerated($report);
        $report->loadMissing(['sections', 'creator', 'approver']);

        return Pdf::loadView('reports.document', [
            'report' => $report, 'snapshot' => $report->snapshot, 'institution' => Institution::find($report->institution_id),
            'period' => $this->period($report),
        ])->setPaper('a4')->output();
    }

    public function excel(Report $report): string
    {
        $this->ensureGenerated($report);
        $report->loadMissing(['sections', 'creator']);
        $s = $report->snapshot;
        $sheets = ['Ringkasan' => [
            ['Judul', $report->title], ['Nomor', $report->number], ['Unit', $s['unit']], ['Periode', $this->period($report)],
            ['Tanggal pembuatan', $report->generated_at->format('d/m/Y H:i')], ['Penyusun', $report->creator->name], [],
            ...collect($s['summary'])->map(fn ($v, $k) => [$k, $v ?? '-'])->values(), [],
            ...$report->sections->map(fn ($x) => [$x->title, $x->content]),
        ]];
        foreach ($s['tables'] as $table) {
            $sheets[$table['title']] = [$table['columns'], ...$table['rows']];
        }

        return Excel::raw(new WorkbookExport($sheets), ExcelFormat::XLSX);
    }

    public function period(Report $report): string
    {
        return ['odd' => 'Semester Ganjil ', 'even' => 'Semester Genap ', 'annual' => 'Tahun '][$report->semester].$report->year;
    }

    private function ensureGenerated(Report $report): void
    {
        if (! $report->snapshot) {
            throw new BusinessRuleException('Data laporan belum dibuat. Jalankan "Ambil data" terlebih dahulu.');
        }
    }
}
