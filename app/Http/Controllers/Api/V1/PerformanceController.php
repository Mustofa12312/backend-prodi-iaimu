<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Evaluation;
use App\Models\Faculty;
use App\Models\StudyProgram;
use App\Models\SystemSetting;
use App\Models\AcademicPeriod;
use App\Services\PerformanceService;
use App\Support\StatsCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PerformanceController extends Controller
{
    public function __construct(private readonly PerformanceService $service) {}

    /** Perbandingan unit pada periode dan indikator yang sama. */
    public function dashboard(Request $request): JsonResponse
    {
        $this->requirePermission('evaluations.view');
        $data = $request->validate(['level' => 'in:faculty,study_program', 'year' => 'required|integer', 'semester' => 'nullable|in:odd,even', 'faculty_id' => 'nullable|integer']);
        $level = $data['level'] ?? 'study_program';
        $user = $this->user();
        $key = "performance:{$user->id}:".md5(json_encode($data));

        return response()->json(StatsCache::remember($key, function () use ($level, $user, $data) {
            if ($level === 'faculty') {
                $ids = $this->access()->facultyIds($user);
                $units = Faculty::query()->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->orderBy('name')->get(['id', 'name']);
            } else {
                $ids = $this->access()->studyProgramIds($user);
                $units = StudyProgram::with('faculty:id,name')->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
                    ->when($data['faculty_id'] ?? null, fn ($q, $id) => $q->where('faculty_id', $id))->orderBy('name')->get();
            }
            $scores = $this->service->scores($user, $level.'_id', $units->pluck('id')->all(), $data['year'], $data['semester'] ?? null);

            return [
                'data' => $units->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'faculty' => $level === 'study_program' ? $u->faculty->name : null,
                    ...$scores[$u->id], 'grade' => PerformanceService::grade($scores[$u->id]['score'])])->sortByDesc(fn ($r) => $r['score'] ?? -1)->values()->all(),
                'labels' => PerformanceService::LABELS,
                'weights' => [...SystemSetting::DEFAULT_WEIGHTS, ...SystemSetting::read('performance_weights', [])],
            ];
        }));
    }

    /** Rapor kinerja satu prodi. */
    public function scorecard(Request $request, int $id): JsonResponse
    {
        $this->requirePermission('evaluations.view');
        $ids = $this->access()->studyProgramIds($this->user());
        abort_if($ids !== null && ! in_array($id, $ids, true), 404, 'Data tidak ditemukan.');
        $data = $request->validate(['year' => 'required|integer', 'semester' => 'nullable|in:odd,even']);
        $program = StudyProgram::with('faculty:id,name')->findOrFail($id);
        $score = fn ($y, $s) => $this->service->scores($this->user(), 'study_program_id', [$id], $y, $s)[$id];
        $current = $score((int) $data['year'], $data['semester'] ?? null);

        return response()->json(['data' => [
            'study_program' => $program, ...$current, 'grade' => PerformanceService::grade($current['score']), 'labels' => PerformanceService::LABELS,
            'history' => AcademicPeriod::orderByDesc('starts_at')->limit(6)->get()->reverse()->map(fn ($p) => ['period' => $p->name, 'score' => $score($p->year, $p->semester)['score']])->values(),
            'evaluations' => Evaluation::query()->visibleTo($this->user())->with('evaluator:id,name')->where('study_program_id', $id)->where('status', 'final')->latest('id')->limit(10)->get(),
        ]]);
    }
}
