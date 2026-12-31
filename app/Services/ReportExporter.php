<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Exports\WorkbookExport;
use App\Models\Audit;
use App\Models\Institution;
use App\Models\Instruction;
use App\Models\Report;
use App\Support\Roles;
use Barryvdh\DomPDF\Facade\Pdf;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;

class ReportExporter
{
    public function __construct(private readonly LetterheadService $letterhead) {}

    public function pdf(Report $report): string
    {
        $this->ensureGenerated($report);
        $report->loadMissing(['sections', 'creator.roles', 'approver']);
        $institution = Institution::find($report->institution_id);
        $role = match ($report->type) {
            'executive' => Roles::REKTOR,
            'field' => Roles::WAKIL_REKTOR,
            'faculty' => Roles::DEKAN,
            'study_program' => Roles::KAPRODI,
            default => $report->creator?->roles?->first()?->name,
        };
        $unit = $report->snapshot['unit'] ?? null;

        return Pdf::loadView('reports.document', [
            'report' => $report, 'snapshot' => $report->snapshot, 'institution' => $institution,
            'letterhead' => $this->letterhead->resolve($institution, $role, $unit),
            'period' => $this->period($report),
        ])->setPaper('a4')->output();
    }

    public function auditPdf(Audit $audit): string
    {
        $audit->loadMissing(['plan', 'faculty', 'studyProgram', 'leadAuditor:id,name', 'auditors:id,name', 'findings.followUps.pic:id,name']);
        $unit = $audit->studyProgram?->name ?? $audit->faculty?->name ?? 'Institusi';
        $stageLabels = [
            'planning' => 'Perencanaan', 'execution' => 'Pelaksanaan', 'findings' => 'Temuan',
            'recommendation' => 'Rekomendasi', 'follow_up' => 'Tindak lanjut', 'verification' => 'Verifikasi', 'closed' => 'Ditutup',
        ];

        return Pdf::loadView('audits.document', [
            'audit' => $audit,
            'unit' => $unit,
            'stageLabel' => $stageLabels[$audit->stage] ?? $audit->stage,
            'letterhead' => $this->letterhead->resolve(null, Roles::AUDITOR, $unit),
        ])->setPaper('a4')->output();
    }

    public function instructionPdf(Instruction $instruction): string
    {
        $instruction->loadMissing([
            'issuer.roles', 'issuer.assignments.faculty', 'issuer.assignments.studyProgram',
            'issuer.assignments.organizationalUnit', 'issuer.assignments.field',
            'recipients.user:id,name', 'dispositions.from:id,name',
        ]);

        return Pdf::loadView('instructions.document', [
            'instruction' => $instruction,
            'letterhead' => $this->letterhead->resolve(user: $instruction->issuer),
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
