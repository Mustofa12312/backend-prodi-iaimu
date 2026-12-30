<?php

namespace App\Services;

use App\Models\AccreditationDocument;
use App\Models\AuditLog;
use App\Models\Budget;
use App\Models\Event;
use App\Models\Faculty;
use App\Models\FollowUp;
use App\Models\IndicatorTarget;
use App\Models\Instruction;
use App\Models\Program;
use App\Models\ProgramProgressLog;
use App\Models\ProgramTask;
use App\Models\Report;
use App\Models\StudyProgram;
use App\Models\User;
use App\Support\UnitAccess;

/** Satu bentuk data untuk semua peran; isinya dibatasi cakupan masing-masing pengguna. */
class DashboardService
{
    public function __construct(
        private readonly UnitAccess $access,
        private readonly PerformanceService $performance,
        private readonly WorkflowEngine $workflow,
    ) {}

    public function build(User $user, int $year, ?string $semester): array
    {
        $period = fn ($q) => $q->where('year', $year)->when($semester, fn ($w) => $w->where('semester', $semester));
        $programs = fn () => $period(Program::query()->visibleTo($user)->where('is_template', false));
        $statuses = $programs()->groupBy('status')->selectRaw('status, COUNT(*) AS total')->toBase()->pluck('total', 'status');
        $budgets = Budget::query()->visibleTo($user)->whereHas('program', fn ($q) => $period($q->official()))->withSum('realizations as realized', 'amount')->get();
        $targets = $period(IndicatorTarget::query()->visibleTo($user)->with(['indicator', 'latestValidated']))->get();
        $achieved = $targets->map->achievement->filter(fn ($v) => $v !== null);
        $documents = AccreditationDocument::query()->visibleTo($user)->groupBy('status')->selectRaw('status, COUNT(*) AS total')->toBase()->pluck('total', 'status');
        $documentTotal = $documents->sum();
        $studyProgramIds = $this->access->studyProgramIds($user);
        $facultyIds = $this->access->facultyIds($user);
        $approved = (float) $budgets->sum('approved_amount');
        $realized = (float) $budgets->sum('realized');

        return [
            'stats' => [
                'faculties' => $facultyIds === null ? Faculty::count() : count($facultyIds),
                'study_programs' => $studyProgramIds === null ? StudyProgram::count() : count($studyProgramIds),
                'programs' => $statuses->sum(),
                'average_progress' => round((float) $programs()->official()->avg('progress'), 2),
                'indicator_achievement' => $achieved->isEmpty() ? null : round($achieved->avg(), 2),
                'accreditation_readiness' => $documentTotal ? round(($documents['valid'] ?? 0) / $documentTotal * 100, 2) : null,
                'documents_incomplete' => $documentTotal - ($documents['valid'] ?? 0),
                'budget_approved' => $approved, 'budget_realized' => $realized,
                'budget_absorption' => $approved > 0 ? round($realized / $approved * 100, 2) : null,
                'open_follow_ups' => FollowUp::query()->visibleTo($user)->whereIn('status', FollowUp::OPEN)->count(),
                'late_follow_ups' => FollowUp::query()->visibleTo($user)->where('status', 'late')->count(),
                'open_instructions' => Instruction::query()->visibleTo($user)->where('status', '!=', 'closed')->count(),
                'pending_approvals' => $user->can('approvals.act') ? $this->workflow->inbox($user)->count() : 0,
                'reports_unfinished' => $period(Report::query()->where('created_by', $user->id))->whereIn('status', ['draft', 'revision'])->count(),
                'my_open_tasks' => ProgramTask::where('assignee_id', $user->id)->where('status', '!=', 'done')->count(),
            ],
            'program_statuses' => $statuses,
            'units' => $this->units($user, $facultyIds, $studyProgramIds, $year, $semester),
            'progress_trend' => $this->trend($user, $year, $semester),
            'problem_programs' => $programs()->with(['studyProgram:id,name', 'faculty:id,name'])->where('status', 'late')->orderBy('end_date')->limit(6)->get(['id', 'name', 'progress', 'end_date', 'status', 'study_program_id', 'faculty_id'])->toArray(),
            'strategic_programs' => $programs()->with(['studyProgram:id,name', 'faculty:id,name'])->official()->where('is_strategic', true)->orderBy('end_date')->limit(6)->get(['id', 'name', 'progress', 'end_date', 'status', 'study_program_id', 'faculty_id'])->toArray(),
            'deadlines' => $programs()->official()->whereNot('status', 'completed')->whereBetween('end_date', [today(), today()->addDays(30)])->orderBy('end_date')->limit(6)->get(['id', 'name', 'progress', 'end_date', 'status'])->toArray(),
            'my_tasks' => ProgramTask::with('program:id,name')->where('assignee_id', $user->id)->where('status', '!=', 'done')->orderBy('due_date')->limit(6)->get()->toArray(),
            'events' => Event::query()->visibleTo($user)->with(['studyProgram:id,name', 'faculty:id,name'])->where('ends_at', '>=', now())->where('status', '!=', 'cancelled')->orderBy('starts_at')->limit(5)->get()->toArray(),
            'follow_ups' => FollowUp::query()->visibleTo($user)->with('pic:id,name')->whereIn('status', FollowUp::OPEN)->orderBy('due_date')->limit(6)->get()->toArray(),
            'activities' => $user->can('audit.view') ? $this->activities($user) : [],
            'system' => $user->can('users.manage') ? $this->system() : null,
        ];
    }

    private function units(User $user, ?array $facultyIds, ?array $studyProgramIds, int $year, ?string $semester): array
    {
        if (! $user->can('evaluations.view')) {
            return ['level' => null, 'rows' => []];
        }
        $byFaculty = $facultyIds === null;
        $units = $byFaculty ? Faculty::orderBy('name')->pluck('name', 'id') : StudyProgram::whereIn('id', $studyProgramIds)->orderBy('name')->pluck('name', 'id');
        $scores = $this->performance->scores($user, $byFaculty ? 'faculty_id' : 'study_program_id', $units->keys()->all(), $year, $semester);

        return ['level' => $byFaculty ? 'faculty' : 'study_program', 'rows' => $scores->map(fn ($s, $id) => [
            'id' => $id, 'name' => $units[$id], 'score' => $s['score'], 'progress' => $s['progress'], 'indicator' => $s['components']['indicator'], 'budget' => $s['budget'],
        ])->sortByDesc(fn ($r) => $r['score'] ?? -1)->values()->all()];
    }

    /** Jumlah pembaruan progres per minggu, sebagai ukuran aktivitas pelaksanaan. */
    private function trend(User $user, int $year, ?string $semester): array
    {
        $ids = Program::query()->visibleTo($user)->where('year', $year)->when($semester, fn ($q) => $q->where('semester', $semester))->select('id');
        $rows = ProgramProgressLog::whereIn('program_id', $ids)->where('created_at', '>=', now()->startOfWeek()->subWeeks(11))->get(['created_at'])
            ->countBy(fn ($l) => $l->created_at->startOfWeek()->toDateString());

        return collect(range(11, 0))->map(fn ($i) => now()->startOfWeek()->subWeeks($i)->toDateString())->map(fn ($week) => ['week' => $week, 'updates' => $rows[$week] ?? 0])->all();
    }

    private function activities(User $user): array
    {
        return $this->access->constrain(AuditLog::query(), $user)->whereNotIn('action', ['login', 'logout', 'login_failed'])->latest('id')->limit(8)
            ->get(['id', 'user_name', 'action', 'auditable_type', 'label', 'created_at'])->toArray();
    }

    private function system(): array
    {
        $incomplete = StudyProgram::whereNotExists(fn ($q) => $q->from('user_unit_assignments')->join('model_has_roles', fn ($j) => $j->on('model_has_roles.model_id', '=', 'user_unit_assignments.user_id'))
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')->where('roles.name', 'kaprodi')->whereColumn('user_unit_assignments.study_program_id', 'study_programs.id'))->pluck('name');

        return [
            'users' => User::count(), 'active_users' => User::where('is_active', true)->count(),
            'active_last_30_days' => User::where('last_login_at', '>=', now()->subDays(30))->count(),
            'logins_7_days' => AuditLog::where('action', 'login')->where('created_at', '>=', now()->subDays(7))->count(),
            'activities_7_days' => AuditLog::where('created_at', '>=', now()->subDays(7))->count(),
            'study_programs_without_head' => $incomplete->all(),
        ];
    }
}
