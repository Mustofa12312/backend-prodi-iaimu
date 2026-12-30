<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessRuleException;
use App\Models\Evaluation;
use App\Models\Program;
use App\Rules\VisibleRecord;
use App\Services\FollowUpService;
use App\Services\PerformanceService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EvaluationController extends CrudController
{
    protected string $model = Evaluation::class;

    protected string $viewPermission = 'evaluations.view';

    protected string $managePermission = 'evaluations.manage';

    protected string $writeScope = 'covers';

    protected array $with = ['faculty:id,name', 'studyProgram:id,name', 'organizationalUnit:id,name', 'evaluator:id,name', 'program:id,name'];

    protected array $detailWith = ['findings', 'recommendations.followUps.pic:id,name'];

    protected array $search = ['title'];

    protected array $filters = ['year', 'semester', 'type', 'faculty_id', 'study_program_id', 'status'];

    protected array $sorts = ['title', 'score', 'created_at'];

    protected function rules(Request $request, ?Model $record): array
    {
        return [
            ...$this->unitRules(), 'program_id' => ['nullable', 'required_if:type,program', 'integer', new VisibleRecord(Program::class)],
            'title' => 'required|string|max:250', 'type' => 'required|in:semester,annual,program', 'year' => 'required|integer|between:2000,2100', 'semester' => 'required|in:odd,even',
            'score' => 'nullable|numeric|between:0,100', 'analysis' => 'nullable|string|max:10000', 'notes' => 'nullable|string|max:10000',
            'findings' => 'array|max:50', 'findings.*.description' => 'required|string|max:2000', 'findings.*.severity' => 'required|in:low,medium,high',
        ];
    }

    protected function attributes(array $data): array
    {
        $data = collect($data)->except('findings')->all();
        if (! empty($data['program_id'])) {
            $data = [...$data, ...Program::findOrFail($data['program_id'])->only(['faculty_id', 'study_program_id', 'organizational_unit_id', 'field_id'])];
        }

        return $data;
    }

    protected function persist(Model $record, array $data, Request $request): void
    {
        if ($record->exists && $record->getOriginal('status') === 'final') {
            throw new BusinessRuleException('Evaluasi yang sudah final tidak dapat diubah.');
        }
        abort_if($record->exists && $record->evaluator_id !== $this->user()->id, 403, 'Hanya evaluator yang dapat mengubah evaluasi ini.');
        $record->evaluator_id ??= $this->user()->id;
        if (! $record->program_id && ($record->study_program_id || $record->faculty_id)) {
            $level = $record->study_program_id ? 'study_program_id' : 'faculty_id';
            $computed = app(PerformanceService::class)->scores($this->user(), $level, [$record->{$level}], $record->year, $record->type === 'annual' ? null : $record->semester)->first();
            $record->score_components = $computed['components'];
            $record->score = $data['score'] ?? $computed['score'];
        }
        $record->save();
        if (array_key_exists('findings', $data)) {
            $record->findings()->delete();
            foreach ($data['findings'] as $f) {
                $record->findings()->create(['description' => $f['description'], 'severity' => $f['severity']]);
            }
        }
    }

    protected function beforeDelete(Model $record): void
    {
        if ($record->status === 'final') {
            throw new BusinessRuleException('Evaluasi yang sudah final tidak dapat dihapus.');
        }
    }

    public function finalize(int $id): JsonResource
    {
        $this->requirePermission('evaluations.manage');
        $evaluation = $this->find($id);
        abort_unless($evaluation->evaluator_id === $this->user()->id, 403, 'Hanya evaluator yang dapat memfinalkan evaluasi ini.');
        $evaluation->update(['status' => 'final']);

        return new JsonResource($evaluation->load([...$this->with, ...$this->detailWith]));
    }

    /** Rekomendasi langsung menghasilkan tindak lanjut yang terlacak. */
    public function recommend(Request $request, int $id, FollowUpService $service): JsonResponse
    {
        $this->requirePermission('evaluations.manage');
        $evaluation = $this->find($id);
        $this->requireCovers($evaluation);
        $data = $request->validate([
            'description' => 'required|string|max:2000', 'priority' => 'required|in:low,medium,high,urgent',
            'pic_id' => 'nullable|integer|exists:users,id,deleted_at,NULL', 'due_date' => 'required|date|after_or_equal:today',
        ]);

        return response()->json(['data' => $service->fromSource($evaluation, $evaluation, 'evaluation', $this->user(), $data)], 201);
    }
}
