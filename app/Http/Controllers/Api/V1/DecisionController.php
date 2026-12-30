<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\ExecutiveDecision;
use App\Models\FollowUp;
use App\Models\IndicatorTarget;
use App\Models\Instruction;
use App\Models\Program;
use App\Models\Recommendation;
use App\Rules\VisibleRecord;
use App\Services\FollowUpService;
use App\Services\Notifier;
use App\Services\WorkflowEngine;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DecisionController extends CrudController
{
    protected string $model = ExecutiveDecision::class;

    protected string $viewPermission = 'decisions.view';

    protected string $managePermission = 'decisions.manage';

    protected string $writeScope = 'covers';

    protected array $with = ['decider:id,name', 'responsible:id,name', 'faculty:id,name', 'studyProgram:id,name', 'instruction:id,title,status'];

    protected array $search = ['title', 'issue'];

    protected array $filters = ['status', 'priority'];

    protected function rules(Request $request, ?Model $record): array
    {
        return [
            ...$this->unitRules(), 'title' => 'required|string|max:250', 'issue' => 'required|string|max:5000', 'decision' => 'required|string|max:5000', 'priority' => 'required|in:low,medium,high,urgent',
            'responsible_id' => 'required|integer|exists:users,id,deleted_at,NULL', 'due_date' => 'required|date', 'status' => 'in:active,completed,cancelled',
            'instruction_id' => ['nullable', 'integer', new VisibleRecord(Instruction::class)], 'create_follow_up' => 'boolean',
        ];
    }

    protected function attributes(array $data): array
    {
        return collect($data)->except('create_follow_up')->all();
    }

    protected function persist(Model $record, array $data, Request $request): void
    {
        $new = ! $record->exists;
        $record->decided_by ??= $this->user()->id;
        $record->save();
        if ($new) {
            app(Notifier::class)->send($record->responsible_id, 'instruction', 'Keputusan pimpinan', "{$record->title}: Anda ditetapkan sebagai penanggung jawab.", '/decisions');
        }
        if ($data['create_follow_up'] ?? false) {
            app(FollowUpService::class)->fromSource($record, $record, 'decision', $this->user(), ['description' => $record->decision, 'priority' => $record->priority, 'pic_id' => $record->responsible_id, 'due_date' => $record->due_date]);
        }
    }

    /** Persoalan prioritas, pengajuan, dan rekomendasi yang memerlukan perhatian pimpinan. */
    public function overview(WorkflowEngine $engine): JsonResponse
    {
        $this->requirePermission('decisions.view');
        $user = $this->user();
        $unit = fn ($r) => $r->studyProgram?->name ?? $r->faculty?->name ?? 'Institusi';
        $units = ['studyProgram:id,name', 'faculty:id,name'];
        $late = Program::query()->visibleTo($user)->with($units)->where('status', 'late')->where('is_template', false)->orderBy('end_date')->limit(10)->get()
            ->map(fn ($p) => ['kind' => 'program', 'title' => $p->name, 'unit' => $unit($p), 'detail' => 'Terlambat '.(int) $p->end_date->diffInDays(today()).' hari, progres '.round($p->progress).'%', 'url' => "/programs/{$p->id}", ...$p->only(['faculty_id', 'study_program_id', 'field_id'])]);
        $low = IndicatorTarget::query()->visibleTo($user)->with([...$units, 'indicator', 'latestValidated'])->latest('year')->limit(300)->get()
            ->filter(fn ($t) => $t->achievement !== null && $t->achievement < 70)->sortBy('achievement')->take(10)
            ->map(fn ($t) => ['kind' => 'indicator', 'title' => $t->indicator->name, 'unit' => $unit($t), 'detail' => 'Capaian '.round($t->achievement).'% dari target', 'url' => '/indicators', ...$t->only(['faculty_id', 'study_program_id', 'field_id'])]);
        $overdue = FollowUp::query()->visibleTo($user)->with($units)->where('status', 'late')->orderBy('due_date')->limit(10)->get()
            ->map(fn ($f) => ['kind' => 'follow_up', 'title' => $f->title, 'unit' => $unit($f), 'detail' => 'Tenggat '.$f->due_date->format('d/m/Y'), 'url' => "/follow-ups/{$f->id}", ...$f->only(['faculty_id', 'study_program_id', 'field_id'])]);

        return response()->json(['data' => [
            'issues' => $late->concat($low)->concat($overdue)->values(),
            'approvals' => $engine->inbox($user)->with(['submitter:id,name', ...$units])->latest('id')->limit(10)->get(),
            'recommendations' => Recommendation::query()->visibleTo($user)->with([...$units, 'creator:id,name'])->latest('id')->limit(10)->get(),
        ]]);
    }
}
