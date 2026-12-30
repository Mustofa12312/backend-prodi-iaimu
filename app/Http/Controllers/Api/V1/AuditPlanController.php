<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessRuleException;
use App\Models\AuditPlan;
use App\Models\Institution;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class AuditPlanController extends CrudController
{
    protected string $model = AuditPlan::class;

    protected string $viewPermission = 'quality_audits.view';

    protected string $managePermission = 'quality_audits.plan';

    protected array $search = ['name'];

    protected array $filters = ['year'];

    protected string $defaultSort = '-year';

    protected function rules(Request $request, ?Model $record): array
    {
        return ['name' => 'required|string|max:200', 'year' => 'required|integer|between:2000,2100', 'scope' => 'nullable|string|max:3000',
            'standards' => 'array|max:50', 'standards.*' => 'required|string|max:250', 'starts_at' => 'required|date', 'ends_at' => 'required|date|after_or_equal:starts_at'];
    }

    protected function make(array $data): Model
    {
        return new AuditPlan([...$data, 'institution_id' => Institution::query()->orderBy('id')->value('id')]);
    }

    protected function beforeDelete(Model $record): void
    {
        if ($record->audits()->exists()) {
            throw new BusinessRuleException('Rencana audit yang sudah memiliki audit tidak dapat dihapus.');
        }
    }
}
