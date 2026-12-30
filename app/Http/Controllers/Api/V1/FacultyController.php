<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessRuleException;
use App\Models\Faculty;
use App\Models\Institution;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FacultyController extends CrudController
{
    protected string $model = Faculty::class;

    protected string $viewPermission = 'organization.view';

    protected string $managePermission = 'organization.manage';

    protected array $search = ['name', 'code'];

    protected array $sorts = ['name', 'code'];

    protected string $defaultSort = 'name';

    protected function query(): Builder
    {
        $ids = $this->access()->facultyIds($this->user());

        return Faculty::query()->withCount('studyPrograms')->when($ids !== null, fn ($q) => $q->whereIn('id', $ids));
    }

    protected function rules(Request $request, ?Model $record): array
    {
        return [
            'code' => ['required', 'string', 'max:30', Rule::unique('faculties')->ignore($record?->id)],
            'name' => 'required|string|max:200', 'description' => 'nullable|string|max:2000', 'is_active' => 'boolean',
        ];
    }

    protected function make(array $data): Model
    {
        return new Faculty([...$data, 'institution_id' => Institution::query()->orderBy('id')->value('id')]);
    }

    protected function beforeDelete(Model $record): void
    {
        if ($record->studyPrograms()->exists()) {
            throw new BusinessRuleException('Fakultas masih memiliki program studi aktif. Arsipkan atau pindahkan prodi terlebih dahulu.');
        }
    }
}
