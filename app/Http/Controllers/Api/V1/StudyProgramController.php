<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\StudyProgram;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StudyProgramController extends CrudController
{
    protected string $model = StudyProgram::class;

    protected string $viewPermission = 'organization.view';

    protected string $managePermission = 'organization.manage';

    protected array $with = ['faculty:id,name,code'];

    protected array $search = ['name', 'code'];

    protected array $filters = ['faculty_id'];

    protected array $sorts = ['name', 'code'];

    protected string $defaultSort = 'name';

    protected function query(): Builder
    {
        $ids = $this->access()->studyProgramIds($this->user());

        return StudyProgram::query()->when($ids !== null, fn ($q) => $q->whereIn('id', $ids));
    }

    protected function rules(Request $request, ?Model $record): array
    {
        return [
            'faculty_id' => 'required|integer|exists:faculties,id,deleted_at,NULL',
            'code' => ['required', 'string', 'max:30', Rule::unique('study_programs')->ignore($record?->id)],
            'name' => 'required|string|max:200', 'degree' => 'required|in:D3,D4,S1,S2,S3,Profesi',
            'accreditation_grade' => 'nullable|string|max:40', 'accreditation_expires_at' => 'nullable|date', 'is_active' => 'boolean',
        ];
    }
}
