<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\IndicatorTarget;
use App\Models\Institution;
use App\Models\StrategicGoal;
use App\Models\StrategicPlan;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\Rule;

class StrategicPlanController extends CrudController
{
    protected string $model = StrategicPlan::class;

    protected string $viewPermission = 'strategic.view';

    protected string $managePermission = 'strategic.manage';

    protected array $search = ['name'];

    protected string $defaultSort = '-year_start';

    protected function rules(Request $request, ?Model $record): array
    {
        return ['name' => 'required|string|max:200', 'vision' => 'required|string|max:3000', 'missions' => 'required|array|min:1|max:20', 'missions.*' => 'required|string|max:1000',
            'year_start' => 'required|integer|between:2000,2100', 'year_end' => 'required|integer|gte:year_start|max:2100', 'is_active' => 'boolean'];
    }

    protected function make(array $data): Model
    {
        return new StrategicPlan([...$data, 'institution_id' => Institution::query()->orderBy('id')->value('id')]);
    }

    protected function persist(Model $record, array $data, Request $request): void
    {
        if ($record->is_active) {
            StrategicPlan::where('is_active', true)->whereKeyNot($record->id)->get()->each->update(['is_active' => false]);
        }
        $record->save();
    }

    /** Pohon tujuan → sasaran beserta indikator, program pendukung, dan capaian dalam cakupan pengguna. */
    public function show(Request $request, int $id): JsonResource
    {
        $this->requirePermission('strategic.view');
        $plan = StrategicPlan::findOrFail($id);
        $user = $this->user();
        $goals = $plan->goals()->with(['indicators:id,strategic_goal_id,code,name,unit,direction',
            'programs' => fn ($q) => $q->visibleTo($user)->where('is_template', false)->select('programs.id', 'programs.name', 'programs.status', 'programs.progress')])->get();
        $targets = IndicatorTarget::query()->visibleTo($user)->with(['indicator', 'latestValidated'])
            ->whereIn('performance_indicator_id', $goals->flatMap->indicators->pluck('id'))
            ->when($request->integer('year'), fn ($q, $y) => $q->where('year', $y))->get()->groupBy('performance_indicator_id');
        $nodes = $goals->map(function ($g) use ($targets) {
            $g->indicators->each(function ($i) use ($targets) {
                $values = ($targets[$i->id] ?? collect())->map->achievement->filter(fn ($v) => $v !== null);
                $i->setAttribute('achievement', $values->isEmpty() ? null : round($values->avg(), 2));
            });
            $achieved = $g->indicators->pluck('achievement')->filter(fn ($v) => $v !== null);

            return [...$g->only(['id', 'parent_id', 'type', 'code', 'description', 'evaluation_note']), 'indicators' => $g->indicators, 'programs' => $g->programs,
                'achievement' => $achieved->isEmpty() ? null : round($achieved->avg(), 2)];
        });

        return new JsonResource([...$plan->toArray(), 'goals' => $nodes->where('type', 'goal')->map(fn ($g) => [...$g, 'objectives' => $nodes->where('parent_id', $g['id'])->values()])->values()]);
    }

    public function storeGoal(Request $request, int $id): JsonResponse
    {
        $this->requirePermission('strategic.manage');
        $plan = StrategicPlan::findOrFail($id);

        return response()->json(['data' => $plan->goals()->create($request->validate($this->goalRules($id)))], 201);
    }

    public function updateGoal(Request $request, int $id, int $goalId): JsonResponse
    {
        $this->requirePermission('strategic.manage');
        $goal = StrategicGoal::where('strategic_plan_id', $id)->findOrFail($goalId);
        $goal->update($request->validate($this->goalRules($id)));

        return response()->json(['data' => $goal]);
    }

    public function destroyGoal(int $id, int $goalId): JsonResponse
    {
        $this->requirePermission('strategic.manage');
        $goal = StrategicGoal::where('strategic_plan_id', $id)->findOrFail($goalId);
        $goal->children->each->delete();
        $goal->delete();

        return response()->json(['message' => 'Data diarsipkan.']);
    }

    private function goalRules(int $planId): array
    {
        return ['type' => 'required|in:goal,objective', 'code' => 'required|string|max:30', 'description' => 'required|string|max:2000', 'evaluation_note' => 'nullable|string|max:3000',
            'parent_id' => ['nullable', 'required_if:type,objective', 'prohibited_if:type,goal', 'integer', Rule::exists('strategic_goals', 'id')->where('strategic_plan_id', $planId)->where('type', 'goal')]];
    }
}
