<?php

namespace App\Services;

use App\Models\AcademicPeriod;
use App\Models\AccreditationDocument;
use App\Models\Budget;
use App\Models\FollowUp;
use App\Models\IndicatorTarget;
use App\Models\Program;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Nilai kinerja unit = rata-rata tertimbang enam parameter (bobot dari pengaturan sistem).
 * Parameter tanpa data tidak dinilai nol; bobotnya dinormalisasi ulang.
 */
class PerformanceService
{
    public const LABELS = [
        'program' => 'Pencapaian program kerja', 'timeliness' => 'Ketepatan waktu', 'indicator' => 'Capaian indikator',
        'document' => 'Kelengkapan dokumen', 'follow_up' => 'Penyelesaian tindak lanjut', 'budget' => 'Efektivitas anggaran',
    ];

    /**
     * @param  'study_program_id'|'faculty_id'  $level
     * @param  list<int>  $ids
     * @return Collection<int, array{score: ?float, components: array<string, ?float>, progress: ?float}>
     */
    public function scores(User $viewer, string $level, array $ids, int $year, ?string $semester = null): Collection
    {
        $period = fn ($q) => $q->where('year', $year)->when($semester, fn ($w) => $w->where('semester', $semester));
        $scope = fn ($query) => $query->visibleTo($viewer, false)->whereIn($level, $ids);

        $programs = $period($scope(Program::query()->official()))
            ->groupBy($level)->selectRaw("$level AS unit_id, AVG(progress) AS progress,
                SUM(CASE WHEN status = 'completed' OR end_date < CURRENT_DATE THEN 1 ELSE 0 END) AS due,
                SUM(CASE WHEN status = 'completed' AND completed_at <= end_date THEN 1 ELSE 0 END) AS on_time")
            ->toBase()->get()->keyBy('unit_id');

        $indicators = $period($scope(IndicatorTarget::query()->with(['indicator', 'latestValidated'])))->get()
            ->groupBy($level)->map(fn ($rows) => $rows->map->achievement->filter(fn ($v) => $v !== null)
            ->map(fn ($v) => min(100, $v))->avg());

        $documents = $scope(AccreditationDocument::query())->groupBy($level)
            ->selectRaw("$level AS unit_id, 100.0 * SUM(CASE WHEN status = 'valid' THEN 1 ELSE 0 END) / COUNT(*) AS pct")
            ->toBase()->pluck('pct', 'unit_id');

        [$from, $to] = $this->range($year, $semester);
        $followUps = $scope(FollowUp::query())->whereBetween('due_date', [$from, $to])->groupBy($level)
            ->selectRaw("$level AS unit_id, 100.0 * SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) / COUNT(*) AS pct")
            ->toBase()->pluck('pct', 'unit_id');

        $budgets = $scope(Budget::query()->whereNotNull('approved_amount')
            ->whereHas('program', fn ($q) => $period($q->official())))
            ->withSum('realizations as realized', 'amount')->get()->groupBy($level)
            ->map(fn ($rows) => ['approved' => $rows->sum('approved_amount'), 'realized' => (float) $rows->sum('realized')]);

        $weights = [...SystemSetting::DEFAULT_WEIGHTS, ...SystemSetting::read('performance_weights', [])];

        return collect($ids)->mapWithKeys(function ($id) use ($programs, $indicators, $documents, $followUps, $budgets, $weights) {
            $program = $programs->get($id);
            $budget = $budgets->get($id);
            $progress = $program ? (float) $program->progress : null;
            $components = array_map(fn ($v) => $v === null ? null : round((float) $v, 2), [
                'program' => $progress,
                'timeliness' => $program && $program->due > 0 ? $program->on_time / $program->due * 100 : null,
                'indicator' => $indicators->get($id),
                'document' => $documents->get($id),
                'follow_up' => $followUps->get($id),
                'budget' => $this->budgetEffectiveness($progress, $budget),
            ]);
            $used = array_filter($components, fn ($v) => $v !== null);
            // Dokumen akreditasi tidak terikat periode, jadi tidak cukup untuk menilai periode tanpa kegiatan.
            if (array_keys($used) === ['document']) {
                $used = [];
            }
            $total = array_sum(array_intersect_key($weights, $used));
            $sum = array_sum(array_map(fn ($k) => $used[$k] * $weights[$k], array_keys($used)));

            return [$id => [
                'score' => $total > 0 ? round($sum / $total, 2) : null,
                'components' => $components,
                'progress' => $components['program'],
                'budget' => $budget ?? ['approved' => 0, 'realized' => 0],
                'coverage' => round($total / max(1, array_sum($weights)) * 100),
            ]];
        });
    }

    public static function grade(?float $score): ?string
    {
        return match (true) {
            $score === null => null,
            $score >= 85 => 'Sangat Baik', $score >= 70 => 'Baik', $score >= 55 => 'Cukup',
            default => 'Perlu Perbaikan',
        };
    }

    /** @return array{string, string} */
    public function range(int $year, ?string $semester): array
    {
        $periods = AcademicPeriod::where('year', $year)->when($semester, fn ($q) => $q->where('semester', $semester))->get();

        return $periods->isEmpty() ? ["$year-01-01", "$year-12-31"]
            : [$periods->min('starts_at')->toDateString(), $periods->max('ends_at')->toDateString()];
    }

    /** Progres dibanding serapan: serapan yang melampaui progres menurunkan nilai. */
    private function budgetEffectiveness(?float $progress, ?array $budget): ?float
    {
        if ($progress === null || ! $budget || $budget['approved'] <= 0 || $budget['realized'] <= 0) {
            return null;
        }

        return min(100, $progress / ($budget['realized'] / $budget['approved'] * 100) * 100);
    }
}
