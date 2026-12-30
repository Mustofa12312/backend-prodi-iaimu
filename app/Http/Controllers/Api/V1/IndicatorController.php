<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessRuleException;
use App\Models\Institution;
use App\Models\PerformanceIndicator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class IndicatorController extends CrudController
{
    protected string $model = PerformanceIndicator::class;

    protected string $viewPermission = 'indicators.view';

    protected string $managePermission = 'indicators.manage';

    protected array $with = ['field:id,name', 'goal:id,code,description'];

    protected array $search = ['name', 'code'];

    protected array $filters = ['type', 'field_id'];

    protected array $sorts = ['code', 'name', 'type'];

    protected string $defaultSort = 'code';

    protected function rules(Request $request, ?Model $record): array
    {
        return [
            'code' => ['required', 'string', 'max:30', Rule::unique('performance_indicators')->ignore($record?->id)],
            'name' => 'required|string|max:250', 'definition' => 'nullable|string|max:5000', 'type' => 'required|in:iku,ikt,strategic,operational,quality',
            'unit' => 'required|string|max:40', 'direction' => 'required|in:higher,lower', 'is_active' => 'boolean',
            'field_id' => 'nullable|integer|exists:fields,id,deleted_at,NULL', 'strategic_goal_id' => 'nullable|integer|exists:strategic_goals,id,deleted_at,NULL',
        ];
    }

    protected function make(array $data): Model
    {
        return new PerformanceIndicator([...$data, 'institution_id' => Institution::query()->orderBy('id')->value('id')]);
    }

    protected function persist(Model $record, array $data, Request $request): void
    {
        if ($record->exists && $record->isDirty(['direction', 'unit']) && $record->targets()->whereHas('realizations')->exists()) {
            throw new BusinessRuleException('Satuan dan arah penilaian tidak dapat diubah karena indikator sudah memiliki realisasi. Buat indikator baru agar data historis tetap benar.');
        }
        $record->save();
    }

    protected function filter(Builder $query, Request $request): void
    {
        $query->when($request->boolean('active'), fn ($q) => $q->where('is_active', true));
    }
}
