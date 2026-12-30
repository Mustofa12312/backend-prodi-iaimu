<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessRuleException;
use App\Jobs\ExportPrograms;
use App\Models\AuditLog;
use App\Models\Program;
use App\Models\ProgramCategory;
use App\Models\ProgramTask;
use App\Services\Notifier;
use App\Services\ProgramImporter;
use App\Services\ProgressService;
use App\Services\WorkflowEngine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class ProgramController extends CrudController
{
    protected string $model = Program::class;

    protected string $viewPermission = 'programs.view';

    protected string $managePermission = 'programs.manage';

    protected array $with = ['faculty:id,name', 'studyProgram:id,name', 'organizationalUnit:id,name', 'category:id,name,parent_id', 'responsible:id,name', 'pics:id,name', 'budget'];

    protected array $detailWith = ['targets', 'tasks.assignee:id,name', 'goals:id,code,description', 'budget.realizations', 'budget.allocations', 'documents.latestVersion', 'field:id,name'];

    protected array $search = ['name', 'code'];

    protected array $filters = ['year', 'semester', 'faculty_id', 'study_program_id', 'program_category_id', 'status', 'field_id'];

    protected array $sorts = ['name', 'code', 'start_date', 'end_date', 'progress', 'status', 'created_at'];

    /** Dikunci setelah disetujui; perubahan anggaran/target melalui pengajuan. */
    private const LOCKED = ['name', 'code', 'year', 'semester', 'start_date', 'end_date', 'faculty_id', 'study_program_id', 'organizational_unit_id', 'program_category_id'];

    public function __construct(private readonly WorkflowEngine $workflow, private readonly Notifier $notifier) {}

    protected function filter(Builder $query, Request $request): void
    {
        $query->where('is_template', $request->boolean('is_template'))
            ->when($request->query('pic_id'), fn ($q, $id) => $q->whereHas('pics', fn ($p) => $p->whereKey((int) $id)))
            ->when($request->date('date_from'), fn ($q, $d) => $q->whereDate('end_date', '>=', $d))
            ->when($request->date('date_to'), fn ($q, $d) => $q->whereDate('start_date', '<=', $d));
    }

    protected function rules(Request $request, ?Model $record): array
    {
        return [
            ...$this->unitRules(),
            'code' => ['nullable', 'string', 'max:40', Rule::unique('programs')->ignore($record?->id)],
            'name' => 'required|string|max:250', 'description' => 'nullable|string|max:5000',
            'program_category_id' => 'required|integer|exists:program_categories,id,deleted_at,NULL',
            'year' => 'required|integer|between:2000,2100', 'semester' => 'required|in:odd,even',
            'responsible_id' => 'nullable|integer|exists:users,id,deleted_at,NULL', 'success_indicator' => 'nullable|string|max:2000',
            'start_date' => 'required|date', 'end_date' => 'required|date|after_or_equal:start_date',
            'is_strategic' => 'boolean', 'is_template' => 'boolean',
            'budget_amount' => 'nullable|numeric|min:0|max:999999999999',
            'pic_ids' => 'array|max:50', 'pic_ids.*' => 'integer|distinct|exists:users,id,deleted_at,NULL',
            'goal_ids' => 'array', 'goal_ids.*' => 'integer|distinct|exists:strategic_goals,id,type,objective',
            'targets' => 'array|max:30', 'targets.*.description' => 'required|string|max:250',
            'targets.*.target_value' => 'nullable|numeric', 'targets.*.realized_value' => 'nullable|numeric', 'targets.*.unit' => 'nullable|string|max:40',
        ];
    }

    protected function attributes(array $data): array
    {
        $attributes = collect($data)->except(['budget_amount', 'pic_ids', 'goal_ids', 'targets', 'field_id'])->all();
        // Bidang mengikuti kategori sehingga cakupan Wakil Rektor konsisten.
        $attributes['field_id'] = ProgramCategory::whereKey($data['program_category_id'])->value('field_id');
        if (empty($attributes['code'])) {
            unset($attributes['code']);
        }

        return $attributes;
    }

    protected function persist(Model $record, array $data, Request $request): void
    {
        /** @var Program $record */
        $locked = $record->exists && ! in_array($record->getOriginal('status'), Program::EDITABLE, true);
        if ($locked) {
            if (in_array($record->getOriginal('status'), ['pending', 'cancelled'], true)) {
                throw new BusinessRuleException('Program yang sedang menunggu persetujuan atau dibatalkan tidak dapat diubah.');
            }
            if ($dirty = array_intersect(array_keys($record->getDirty()), self::LOCKED)) {
                throw new BusinessRuleException('Program sudah disetujui. Nama, unit, kategori, dan periode tidak dapat diubah.', details: ['fields' => array_values($dirty)]);
            }
        }
        $record->created_by ??= $request->user()->id;
        $record->code ??= sprintf('PK-%d-%s', $record->year, strtoupper(bin2hex(random_bytes(3))));
        $record->save();

        if (array_key_exists('pic_ids', $data)) {
            $changes = $record->pics()->sync($data['pic_ids']);
            if ($changes['attached'] || $changes['detached']) {
                $record->audit('updated', ['pic_removed' => $changes['detached']], ['pic_added' => $changes['attached']]);
            }
            if ($record->isOfficial()) {
                $this->notifier->send($changes['attached'], 'task', 'Penugasan program kerja', "Anda ditunjuk sebagai PIC {$record->name}.", "/programs/{$record->id}");
            }
        }
        if (array_key_exists('goal_ids', $data)) {
            $record->goals()->sync($data['goal_ids']);
        }
        if (array_key_exists('targets', $data)) {
            $before = $record->targets()->get(['description', 'target_value', 'realized_value', 'unit'])->toArray();
            $record->targets()->delete();
            foreach ($data['targets'] as $target) {
                $record->targets()->create(collect($target)->only(['description', 'target_value', 'realized_value', 'unit'])->all());
            }
            $after = $record->targets()->get(['description', 'target_value', 'realized_value', 'unit'])->toArray();
            if ($before && $before !== $after) {
                $record->audit('updated', ['targets' => $before], ['targets' => $after]);
            }
        }
        if (! $locked) {
            $record->budget()->updateOrCreate([], [
                'proposed_amount' => $data['budget_amount'] ?? $record->budget()->value('proposed_amount') ?? 0,
                ...$record->only(['institution_id', 'faculty_id', 'study_program_id', 'organizational_unit_id', 'field_id']),
            ]);
        }
    }

    public function show(Request $request, int $id): JsonResource
    {
        $resource = parent::show($request, $id);
        $user = $this->user();
        $program = $resource->resource;
        $manages = $this->access()->manages($user, $program) && $user->can('programs.manage');

        return $resource->additional(['abilities' => [
            'manage' => $manages,
            'submit' => $manages && in_array($program->status, Program::EDITABLE, true),
            'progress' => $program->isOfficial() && ($manages || $this->involved($program)) && $user->can('programs.progress'),
            'cancel' => $program->isOfficial() && $program->status !== 'completed' && $user->can('approvals.act') && $this->access()->covers($user, $program),
        ]]);
    }

    protected function beforeDelete(Model $record): void
    {
        if (! in_array($record->status, ['draft', 'revision', 'cancelled'], true)) {
            throw new BusinessRuleException('Program yang sudah diajukan atau disetujui tidak dapat dihapus. Ajukan pembatalan kepada pimpinan.');
        }
    }

    public function submit(Request $request, int $id): JsonResource
    {
        $this->requirePermission('programs.manage');
        $program = $this->find($id);
        $this->requireManages($program);
        if ($program->is_template || ! in_array($program->status, Program::EDITABLE, true)) {
            throw new BusinessRuleException('Hanya program berstatus draft atau perlu revisi yang dapat diajukan.');
        }
        if (! $program->responsible_id || ! $program->targets()->exists() || ! $program->pics()->exists()) {
            throw new BusinessRuleException('Lengkapi penanggung jawab, minimal satu target, dan minimal satu PIC sebelum mengajukan.');
        }
        $this->workflow->submit($program, $this->user(), $request->validate(['note' => 'nullable|string|max:1000'])['note'] ?? null);

        return new JsonResource($program->fresh($this->with));
    }

    public function cancel(Request $request, int $id): JsonResource
    {
        $this->requirePermission('approvals.act');
        $program = $this->find($id);
        $this->requireCovers($program);
        if (! $program->isOfficial() || $program->status === 'completed') {
            throw new BusinessRuleException('Program ini tidak dapat dibatalkan.');
        }
        $data = $request->validate(['reason' => 'required|string|max:1000']);
        DB::transaction(function () use ($program, $data) {
            $program->update(['status' => 'cancelled']);
            AuditLog::record('cancelled', $program, [], $data);
        });
        $this->notifier->send([$program->created_by, $program->responsible_id, ...$program->pics->pluck('id')], 'task', 'Program kerja dibatalkan', "{$program->name}: {$data['reason']}", "/programs/{$program->id}");

        return new JsonResource($program->fresh($this->with));
    }

    public function progress(Request $request, int $id, ProgressService $service): JsonResource
    {
        $this->requirePermission('programs.progress');
        $program = $this->find($id);
        $data = $request->validate([
            'progress' => 'required|numeric|between:0,100', 'task_id' => ['nullable', 'integer', Rule::exists('program_tasks', 'id')->where('program_id', $id)->whereNull('deleted_at')],
            'note' => 'required|string|max:2000', 'obstacle' => 'nullable|string|max:2000',
        ]);
        $task = isset($data['task_id']) ? ProgramTask::find($data['task_id']) : null;
        $allowed = $this->access()->manages($this->user(), $program)
            || ($task ? $task->assignee_id === $this->user()->id : $this->involved($program));
        abort_unless($allowed, 403, 'Anda hanya dapat memperbarui tugas yang ditugaskan kepada Anda.');
        $service->record($program, $this->user(), (float) $data['progress'], $data['note'], $data['obstacle'] ?? null, $task);

        return new JsonResource($program->fresh([...$this->with, ...$this->detailWith]));
    }

    public function history(int $id): JsonResponse
    {
        $this->requirePermission('programs.view');
        $program = $this->find($id);

        return response()->json(['data' => [
            'progress' => $program->progressLogs()->with(['user:id,name', 'task:id,title'])->limit(100)->get(),
            'approvals' => $this->workflow->history($program),
            'audit' => AuditLog::where('auditable_type', 'program')->where('auditable_id', $id)->latest('id')->limit(100)
                ->get(['id', 'user_name', 'action', 'old_values', 'new_values', 'created_at']),
        ]]);
    }

    public function duplicate(Request $request, int $id): JsonResponse
    {
        $this->requirePermission('programs.manage');
        $source = $this->find($id)->load(['targets', 'goals', 'budget', 'tasks']);
        $data = $request->validate([
            'year' => 'required|integer|between:2000,2100', 'semester' => 'required|in:odd,even',
            'start_date' => 'required|date', 'end_date' => 'required|date|after_or_equal:start_date', 'as_template' => 'boolean', 'name' => 'nullable|string|max:250',
        ]);
        $copy = DB::transaction(function () use ($source, $data, $request) {
            $copy = $source->replicate(['code', 'status', 'progress', 'completed_at', 'created_by', 'is_template'])
                ->fill([...collect($data)->except(['as_template', 'name']), 'name' => $data['name'] ?? $source->name, 'is_template' => $data['as_template'] ?? false]);
            $this->authorizeWrite($copy);
            $this->persist($copy, [
                'budget_amount' => $source->budget?->proposed_amount ?? 0, 'goal_ids' => $source->goals->pluck('id')->all(),
                'targets' => $source->targets->map(fn ($t) => $t->only(['description', 'target_value', 'unit']))->all(),
            ], $request);

            return $copy;
        });

        return (new JsonResource($copy->fresh($this->with)))->response()->setStatusCode(201);
    }

    public function storeTask(Request $request, int $id): JsonResponse
    {
        $program = $this->taskProgram($id);
        $task = $program->tasks()->create($request->validate($this->taskRules()));
        app(ProgressService::class)->recalculate($program);
        $this->notifier->send($task->assignee_id, 'task', 'Tugas baru', "{$task->title} — {$program->name}, tenggat {$task->due_date->format('d/m/Y')}.", "/programs/{$program->id}");

        return response()->json(['data' => $task->load('assignee:id,name')], 201);
    }

    public function updateTask(Request $request, int $id, int $taskId): JsonResponse
    {
        $program = $this->taskProgram($id);
        $task = $program->tasks()->findOrFail($taskId);
        $previous = $task->assignee_id;
        $task->update($request->validate($this->taskRules()));
        app(ProgressService::class)->recalculate($program);
        if ($task->assignee_id !== $previous) {
            $this->notifier->send($task->assignee_id, 'task', 'Tugas baru', "{$task->title} — {$program->name}.", "/programs/{$program->id}");
        }

        return response()->json(['data' => $task->load('assignee:id,name')]);
    }

    public function destroyTask(int $id, int $taskId): JsonResponse
    {
        $program = $this->taskProgram($id);
        $program->tasks()->findOrFail($taskId)->delete();
        app(ProgressService::class)->recalculate($program);

        return response()->json(['message' => 'Tugas diarsipkan.']);
    }

    public function myTasks(Request $request): JsonResource
    {
        return JsonResource::collection(ProgramTask::with('program:id,name,status,code')->where('assignee_id', $this->user()->id)
            ->whereHas('program', fn ($q) => $q->where('is_template', false))
            ->when($request->query('status') === 'open', fn ($q) => $q->where('status', '!=', 'done'))
            ->orderByRaw("CASE WHEN status = 'done' THEN 1 ELSE 0 END")->orderBy('due_date')->paginate(50));
    }

    public function export(Request $request): Response
    {
        $this->requirePermission('programs.view');
        $ids = $this->listing($request)->reorder('programs.id')->pluck('programs.id')->all();
        AuditLog::record('exported', null, [], ['module' => 'programs', 'rows' => count($ids)]);
        if (count($ids) > 1000) {
            ExportPrograms::dispatch($ids, $this->user()->id);

            return response()->json(['message' => 'Ekspor diproses di latar belakang. Anda akan menerima notifikasi setelah selesai.'], 202);
        }

        return $this->xlsx(ExportPrograms::workbook($ids), 'program-kerja.xlsx');
    }

    public function importTemplate(ProgramImporter $importer): Response
    {
        $this->requirePermission('programs.manage');

        return $this->xlsx($importer->template(), 'template-program-kerja.xlsx');
    }

    public function import(Request $request, ProgramImporter $importer): JsonResponse
    {
        $this->requirePermission('programs.manage');
        $request->validate(['file' => 'required|file|max:5120|mimes:xlsx']);
        $rows = $importer->parse($request->file('file'), $this->rules($request, null));
        DB::transaction(function () use ($rows, $request) {
            foreach ($rows as $data) {
                $program = $this->make($data);
                $this->authorizeWrite($program);
                $this->persist($program, $data, $request);
            }
        });

        return response()->json(['message' => count($rows).' program kerja diimpor sebagai draft.', 'count' => count($rows)], 201);
    }

    private function xlsx(string $contents, string $name): Response
    {
        return response($contents, 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Content-Disposition' => "attachment; filename=\"$name\""]);
    }

    private function taskProgram(int $id): Program
    {
        $this->requirePermission('programs.manage');
        $program = $this->find($id);
        $this->requireManages($program);
        if ($program->status === 'cancelled') {
            throw new BusinessRuleException('Program sudah dibatalkan.');
        }

        return $program;
    }

    private function taskRules(): array
    {
        return ['title' => 'required|string|max:250', 'description' => 'nullable|string|max:2000', 'assignee_id' => 'required|integer|exists:users,id,deleted_at,NULL',
            'due_date' => 'required|date', 'weight' => 'integer|between:1,100'];
    }

    private function involved(Program $program): bool
    {
        $id = $this->user()->id;

        return $program->responsible_id === $id || $program->pics()->whereKey($id)->exists();
    }
}
