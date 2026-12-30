<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessRuleException;
use App\Models\AcademicPeriod;
use App\Models\DocumentCategory;
use App\Models\Field;
use App\Models\Institution;
use App\Models\OrganizationalPosition;
use App\Models\OrganizationalUnit;
use App\Models\ProgramCategory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Data referensi sederhana; jenisnya ditentukan segmen URL setelah api/v1. */
class MasterDataController extends CrudController
{
    private const RESOURCES = [
        'organizational-units' => OrganizationalUnit::class, 'positions' => OrganizationalPosition::class, 'fields' => Field::class,
        'academic-periods' => AcademicPeriod::class, 'program-categories' => ProgramCategory::class, 'document-categories' => DocumentCategory::class,
    ];

    private string $resource;

    protected string $viewPermission = 'organization.view';

    protected string $managePermission = 'settings.manage';

    protected array $search = ['name'];

    public function __construct(Request $request)
    {
        // api/v1/{resource}; jenis tak dikenal dibiarkan tanpa model agar gagal, bukan menyentuh tabel lain.
        $this->resource = (string) $request->segment(3);
        $this->model = self::RESOURCES[$this->resource] ?? '';
        $this->with = $this->resource === 'program-categories' ? ['parent:id,name', 'field:id,name'] : [];
        $this->sorts = ['name'];
        $this->defaultSort = $this->resource === 'academic-periods' ? '-starts_at' : 'name';
    }

    protected function rules(Request $request, ?Model $record): array
    {
        $unique = fn (string $table) => Rule::unique($table)->ignore($record?->id);

        return match ($this->resource) {
            'organizational-units' => ['code' => ['required', 'string', 'max:30', $unique('organizational_units')], 'name' => 'required|string|max:200', 'description' => 'nullable|string|max:2000', 'is_active' => 'boolean'],
            'positions' => ['name' => ['required', 'string', 'max:150', $unique('organizational_positions')], 'level' => 'required|in:institution,faculty,study_program,unit'],
            'fields' => ['code' => ['required', 'string', 'max:30', $unique('fields')], 'name' => 'required|string|max:150', 'description' => 'nullable|string|max:2000'],
            'document-categories' => ['name' => ['required', 'string', 'max:150', $unique('document_categories')]],
            'program-categories' => [
                'name' => 'required|string|max:150', 'field_id' => 'required|integer|exists:fields,id,deleted_at,NULL',
                'parent_id' => ['nullable', 'integer', 'exists:program_categories,id,parent_id,NULL', Rule::notIn([$record?->id])],
            ],
            'academic-periods' => [
                'year' => ['required', 'integer', 'between:2000,2100', $unique('academic_periods')->where('semester', $request->input('semester'))],
                'semester' => 'required|in:odd,even', 'name' => 'required|string|max:100', 'starts_at' => 'required|date', 'ends_at' => 'required|date|after:starts_at',
                'report_opens_at' => 'nullable|date', 'report_due_at' => 'nullable|date|after_or_equal:report_opens_at', 'is_active' => 'boolean',
            ],
            default => abort(404),
        };
    }

    protected function make(array $data): Model
    {
        return new $this->model($this->resource === 'organizational-units' ? [...$data, 'institution_id' => Institution::query()->orderBy('id')->value('id')] : $data);
    }

    protected function persist(Model $record, array $data, Request $request): void
    {
        if ($record instanceof AcademicPeriod && $record->is_active) {
            AcademicPeriod::where('is_active', true)->whereKeyNot($record->id)->get()->each->update(['is_active' => false]);
        }
        $record->save();
    }

    protected function beforeDelete(Model $record): void
    {
        if ($record instanceof AcademicPeriod && $record->is_active) {
            throw new BusinessRuleException('Periode aktif tidak dapat dihapus.');
        }
    }
}
