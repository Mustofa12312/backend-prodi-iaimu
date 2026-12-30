<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Workflow;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class WorkflowController extends CrudController
{
    protected string $model = Workflow::class;

    protected string $viewPermission = 'workflows.manage';

    protected string $managePermission = 'workflows.manage';

    protected array $with = ['steps', 'faculty:id,name'];

    protected array $search = ['name'];

    protected array $filters = ['subject_type'];

    protected function rules(Request $request, ?Model $record): array
    {
        return [
            'name' => 'required|string|max:150', 'subject_type' => ['required', Rule::in(Workflow::SUBJECTS)], 'faculty_id' => 'nullable|integer|exists:faculties,id,deleted_at,NULL',
            'min_amount' => 'nullable|numeric|min:0', 'max_amount' => 'nullable|numeric|min:0|gte:min_amount', 'priority' => 'integer|between:0,1000', 'is_active' => 'boolean',
            'steps' => 'required|array|min:1|max:10', 'steps.*.name' => 'required|string|max:150', 'steps.*.role_name' => 'required|string|exists:roles,name',
        ];
    }

    protected function attributes(array $data): array
    {
        return collect($data)->except('steps')->all();
    }

    protected function persist(Model $record, array $data, Request $request): void
    {
        $before = $record->exists ? $record->steps()->pluck('role_name')->all() : [];
        $record->save();
        $record->steps()->delete();
        foreach (array_values($data['steps']) as $i => $step) {
            $record->steps()->create(['name' => $step['name'], 'role_name' => $step['role_name'], 'position' => $i + 1]);
        }
        $record->audit('updated', ['steps' => $before], ['steps' => array_column($data['steps'], 'role_name')]);
    }
}
