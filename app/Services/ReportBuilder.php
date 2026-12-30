<?php

namespace App\Services;

use App\Models\AccreditationDocument;
use App\Models\Budget;
use App\Models\Evaluation;
use App\Models\Event;
use App\Models\Faculty;
use App\Models\FollowUp;
use App\Models\IndicatorTarget;
use App\Models\Program;
use App\Models\Report;
use App\Models\StudyProgram;
use App\Models\User;

/** Menyusun snapshot data laporan; isi laporan tidak berubah setelah disetujui. */
class ReportBuilder
{
    public const TYPES = [
        'study_program' => ['Laporan Kinerja Program Studi', ['programs', 'indicators', 'budgets', 'events', 'evaluations', 'accreditation', 'follow_ups']],
        'faculty' => ['Laporan Kinerja Fakultas', ['comparison', 'programs', 'indicators', 'budgets', 'events', 'evaluations', 'accreditation', 'follow_ups']],
        'executive' => ['Laporan Eksekutif Institusi', ['comparison', 'issues', 'programs', 'indicators', 'budgets', 'evaluations', 'accreditation', 'follow_ups']],
        'field' => ['Laporan Bidang', ['comparison', 'programs', 'indicators', 'budgets', 'evaluations', 'follow_ups']],
        'programs' => ['Laporan Program Kerja', ['programs']],
        'indicators' => ['Laporan Capaian Indikator', ['indicators']],
        'budgets' => ['Laporan Anggaran', ['budgets']],
        'events' => ['Laporan Kegiatan', ['events']],
        'evaluations' => ['Laporan Evaluasi', ['evaluations']],
        'accreditation' => ['Laporan Akreditasi', ['accreditation']],
        'follow_ups' => ['Laporan Tindak Lanjut', ['follow_ups']],
    ];

    public const SECTIONS = [
        'introduction' => 'Pengantar', 'executive_summary' => 'Ringkasan Eksekutif', 'evaluation' => 'Evaluasi',
        'obstacles' => 'Kendala', 'solutions' => 'Solusi', 'follow_up_plan' => 'Rencana Tindak Lanjut', 'closing' => 'Penutup',
    ];

    public const STATUS = [
        'draft' => 'Draft', 'pending' => 'Menunggu persetujuan', 'revision' => 'Perlu revisi', 'approved' => 'Disetujui',
        'not_started' => 'Belum dimulai', 'in_progress' => 'Berjalan', 'completed' => 'Selesai', 'late' => 'Terlambat', 'cancelled' => 'Dibatalkan',
        'new' => 'Baru', 'assigned' => 'Ditugaskan', 'awaiting_verification' => 'Menunggu verifikasi', 'returned' => 'Dikembalikan',
        'scheduled' => 'Terjadwal', 'ongoing' => 'Berlangsung', 'missing' => 'Belum tersedia', 'in_process' => 'Dalam proses',
        'awaiting' => 'Menunggu verifikasi', 'valid' => 'Valid', 'expired' => 'Kedaluwarsa', 'final' => 'Final',
    ];

    public function __construct(private readonly PerformanceService $performance) {}

    public function build(Report $report, User $user): array
    {
        [$year, $semester] = [$report->year, $report->semester === 'annual' ? null : $report->semester];
        $scope = fn ($q) => $q->visibleTo($user, false)
            ->when($report->study_program_id, fn ($w, $id) => $w->where('study_program_id', $id))
            ->when($report->faculty_id, fn ($w, $id) => $w->where('faculty_id', $id))
            ->when($report->field_id, fn ($w, $id) => $w->where('field_id', $id));
        $period = fn ($q) => $q->where('year', $year)->when($semester, fn ($w) => $w->where('semester', $semester));
        [$from, $to] = $this->performance->range($year, $semester);
        $datasets = self::TYPES[$report->type][1];
        $label = fn ($s) => self::STATUS[$s] ?? $s;
        $unit = fn ($r) => $r->studyProgram?->name ?? $r->faculty?->name ?? $r->organizationalUnit?->name ?? 'Institusi';
        $tables = [];

        $programs = $period($scope(Program::query()->official()->with(['studyProgram', 'faculty', 'organizationalUnit', 'responsible:id,name'])))->orderBy('code')->get();
        if (in_array('programs', $datasets, true)) {
            $tables['programs'] = ['title' => 'Program Kerja', 'columns' => ['Kode', 'Program', 'Unit', 'Penanggung jawab', 'Mulai', 'Selesai', 'Progres (%)', 'Status'],
                'rows' => $programs->map(fn ($p) => [$p->code, $p->name, $unit($p), $p->responsible?->name ?? '-', $p->start_date->format('d/m/Y'), $p->end_date->format('d/m/Y'), $p->progress, $label($p->status)])->all()];
        }
        $targets = $period($scope(IndicatorTarget::query()->with(['indicator', 'latestValidated', 'studyProgram', 'faculty', 'organizationalUnit'])))->get();
        if (in_array('indicators', $datasets, true)) {
            $tables['indicators'] = ['title' => 'Capaian Indikator', 'columns' => ['Kode', 'Indikator', 'Unit', 'Satuan', 'Target', 'Realisasi', 'Capaian (%)'],
                'rows' => $targets->map(fn ($t) => [$t->indicator->code, $t->indicator->name, $unit($t), $t->indicator->unit, $t->target_value, $t->latestValidated?->value ?? '-', $t->achievement ?? '-'])->all()];
        }
        $budgets = $scope(Budget::query()->with('program')->whereHas('program', fn ($q) => $period($q->official())))->withSum('realizations as realized', 'amount')->get();
        if (in_array('budgets', $datasets, true)) {
            $tables['budgets'] = ['title' => 'Realisasi Anggaran', 'columns' => ['Program', 'Diajukan', 'Disetujui', 'Realisasi', 'Sisa', 'Serapan (%)'],
                'rows' => $budgets->map(fn ($b) => [$b->program->name, $b->proposed_amount, $b->approved_amount ?? 0, (float) $b->realized, ($b->approved_amount ?? 0) - $b->realized, $b->approved_amount ? round($b->realized / $b->approved_amount * 100, 2) : 0])->all()];
        }
        if (in_array('events', $datasets, true)) {
            $tables['events'] = ['title' => 'Agenda Kegiatan', 'columns' => ['Kegiatan', 'Unit', 'Waktu', 'Lokasi', 'Status'],
                'rows' => $scope(Event::query()->with(['studyProgram', 'faculty', 'organizationalUnit']))->whereDate('starts_at', '>=', $from)->whereDate('starts_at', '<=', $to)->orderBy('starts_at')->get()
                    ->map(fn ($e) => [$e->title, $unit($e), $e->starts_at->format('d/m/Y H:i'), $e->location ?? '-', $label($e->status)])->all()];
        }
        if (in_array('evaluations', $datasets, true)) {
            $tables['evaluations'] = ['title' => 'Hasil Evaluasi', 'columns' => ['Evaluasi', 'Unit', 'Evaluator', 'Nilai', 'Catatan'],
                'rows' => $period($scope(Evaluation::query()->where('status', 'final')->with(['studyProgram', 'faculty', 'organizationalUnit', 'evaluator:id,name'])))->get()
                    ->map(fn ($e) => [$e->title, $unit($e), $e->evaluator->name, $e->score ?? '-', $e->notes ?? '-'])->all()];
        }
        $documents = $scope(AccreditationDocument::query()->with(['element.criterion', 'studyProgram', 'pic:id,name']))->get();
        if (in_array('accreditation', $datasets, true)) {
            $tables['accreditation'] = ['title' => 'Kesiapan Dokumen Akreditasi', 'columns' => ['Prodi', 'Kriteria', 'Elemen', 'Penanggung jawab', 'Status'],
                'rows' => $documents->map(fn ($d) => [$d->studyProgram->name, $d->element->criterion->code, $d->element->name, $d->pic?->name ?? '-', $label($d->status)])->all()];
        }
        $followUps = $scope(FollowUp::query()->with(['pic:id,name']))->whereBetween('due_date', [$from, $to])->orderBy('due_date')->get();
        if (in_array('follow_ups', $datasets, true)) {
            $tables['follow_ups'] = ['title' => 'Tindak Lanjut', 'columns' => ['Tindak lanjut', 'PIC', 'Tenggat', 'Prioritas', 'Status'],
                'rows' => $followUps->map(fn ($f) => [$f->title, $f->pic?->name ?? '-', $f->due_date->format('d/m/Y'), ['low' => 'Rendah', 'medium' => 'Sedang', 'high' => 'Tinggi', 'urgent' => 'Mendesak'][$f->priority] ?? $f->priority, $label($f->status)])->all()];
        }
        if (in_array('comparison', $datasets, true)) {
            foreach ($report->faculty_id ? ['study_program_id' => 'Perbandingan Program Studi'] : ['faculty_id' => 'Perbandingan Fakultas', 'study_program_id' => 'Perbandingan Program Studi'] as $level => $title) {
                $units = $level === 'faculty_id' ? Faculty::orderBy('name')->pluck('name', 'id')
                    : StudyProgram::when($report->faculty_id, fn ($q, $id) => $q->where('faculty_id', $id))->orderBy('name')->pluck('name', 'id');
                $scores = $this->performance->scores($user, $level, $units->keys()->all(), $year, $semester);
                $tables["comparison_$level"] = ['title' => $title, 'columns' => ['Unit', 'Nilai kinerja', 'Predikat', 'Progres (%)', 'Capaian indikator (%)'],
                    'rows' => $scores->map(fn ($s, $id) => [$units[$id], $s['score'] ?? '-', PerformanceService::grade($s['score']) ?? 'Belum ada data', $s['progress'] ?? '-', $s['components']['indicator'] ?? '-'])
                        ->sortByDesc(fn ($r) => $r[1] === '-' ? -1 : $r[1])->values()->all()];
            }
        }
        if (in_array('issues', $datasets, true)) {
            $tables['issues'] = ['title' => 'Daftar Masalah Strategis', 'columns' => ['Jenis', 'Masalah', 'Unit'],
                'rows' => $programs->where('status', 'late')->map(fn ($p) => ['Program terlambat', $p->name, $unit($p)])
                    ->concat($targets->filter(fn ($t) => $t->achievement !== null && $t->achievement < 70)->map(fn ($t) => ['Indikator di bawah 70%', $t->indicator->name, $unit($t)]))
                    ->concat($followUps->where('status', 'late')->map(fn ($f) => ['Tindak lanjut terlambat', $f->title, $unit($f)]))->values()->all()];
        }
        $approved = $budgets->sum('approved_amount');
        $realized = (float) $budgets->sum('realized');
        $achieved = $targets->map->achievement->filter(fn ($v) => $v !== null);

        return [
            'unit' => $report->studyProgram?->name ?? $report->faculty?->name ?? ($report->field ? 'Bidang '.$report->field->name : 'Institusi'),
            'period' => ['from' => $from, 'to' => $to],
            'summary' => [
                'Total program kerja' => $programs->count(),
                'Program selesai' => $programs->where('status', 'completed')->count(),
                'Program terlambat' => $programs->where('status', 'late')->count(),
                'Rata-rata progres (%)' => round((float) $programs->avg('progress'), 2),
                'Rata-rata capaian indikator (%)' => $achieved->isEmpty() ? null : round($achieved->avg(), 2),
                'Anggaran disetujui (Rp)' => $approved,
                'Realisasi anggaran (Rp)' => $realized,
                'Serapan anggaran (%)' => $approved > 0 ? round($realized / $approved * 100, 2) : null,
                'Kesiapan akreditasi (%)' => $documents->isEmpty() ? null : round($documents->where('status', 'valid')->count() / $documents->count() * 100, 2),
                'Tindak lanjut terbuka' => $followUps->whereIn('status', FollowUp::OPEN)->count(),
            ],
            'tables' => $tables,
        ];
    }
}
