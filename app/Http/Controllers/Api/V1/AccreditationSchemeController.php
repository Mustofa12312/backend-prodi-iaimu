<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\AccreditationCriterion;
use App\Models\AccreditationElement;
use App\Models\AccreditationScheme;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AccreditationSchemeController extends CrudController
{
    protected string $model = AccreditationScheme::class;

    protected string $viewPermission = 'accreditation.view';

    protected string $managePermission = 'accreditation.template';

    protected array $with = ['criteria.elements'];

    protected array $search = ['name', 'agency'];

    protected function rules(Request $request, ?Model $record): array
    {
        return ['name' => 'required|string|max:200', 'agency' => 'required|string|max:100', 'version' => 'required|string|max:30', 'is_active' => 'boolean', 'field_id' => 'required|integer|exists:fields,id,deleted_at,NULL'];
    }

    public function criteria(Request $request): JsonResponse
    {
        $this->requirePermission('accreditation.view');

        return response()->json(['data' => AccreditationCriterion::with('elements')->when($request->integer('scheme_id'), fn ($q, $id) => $q->where('accreditation_scheme_id', $id))->orderBy('id')->get()]);
    }

    public function storeCriterion(Request $request, int $id): JsonResponse
    {
        $this->requirePermission('accreditation.template');
        $scheme = AccreditationScheme::findOrFail($id);
        $data = $request->validate(['code' => 'required|string|max:30', 'name' => 'required|string|max:250',
            'parent_id' => ['nullable', 'integer', Rule::exists('accreditation_criteria', 'id')->where('accreditation_scheme_id', $id)]]);

        return response()->json(['data' => $scheme->criteria()->create($data)], 201);
    }

    public function storeElement(Request $request, int $criterionId): JsonResponse
    {
        $this->requirePermission('accreditation.template');
        $data = $request->validate(['code' => 'required|string|max:30', 'name' => 'required|string|max:250', 'guidance' => 'nullable|string|max:3000']);

        return response()->json(['data' => AccreditationCriterion::findOrFail($criterionId)->elements()->create($data)], 201);
    }

    public function updateCriterion(Request $request, int $id): JsonResponse
    {
        $this->requirePermission('accreditation.template');
        $criterion = AccreditationCriterion::findOrFail($id);
        $data = $request->validate([
            'code' => 'required|string|max:30',
            'name' => 'required|string|max:250',
            'parent_id' => ['nullable', 'integer', Rule::notIn([$id]), Rule::exists('accreditation_criteria', 'id')->where('accreditation_scheme_id', $criterion->accreditation_scheme_id)],
        ]);
        $criterion->update($data);

        return response()->json(['data' => $criterion]);
    }

    public function updateElement(Request $request, int $id): JsonResponse
    {
        $this->requirePermission('accreditation.template');
        $element = AccreditationElement::findOrFail($id);
        $data = $request->validate(['code' => 'required|string|max:30', 'name' => 'required|string|max:250', 'guidance' => 'nullable|string|max:3000']);
        $element->update($data);

        return response()->json(['data' => $element]);
    }

    public function destroyCriterion(int $id): JsonResponse
    {
        $this->requirePermission('accreditation.template');
        AccreditationCriterion::findOrFail($id)->delete();

        return response()->json(['message' => 'Kriteria diarsipkan.']);
    }

    public function destroyElement(int $id): JsonResponse
    {
        $this->requirePermission('accreditation.template');
        AccreditationElement::findOrFail($id)->delete();

        return response()->json(['message' => 'Elemen diarsipkan.']);
    }
}
