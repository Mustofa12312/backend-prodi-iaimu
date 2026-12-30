<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AcademicPeriod;
use App\Models\AccreditationScheme;
use App\Models\DocumentCategory;
use App\Models\Faculty;
use App\Models\Field;
use App\Models\Institution;
use App\Models\OrganizationalUnit;
use App\Models\ProgramCategory;
use App\Models\StrategicGoal;
use App\Models\StudyProgram;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\PerformanceService;
use App\Support\Roles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SettingController extends Controller
{
    public function institutions(): JsonResponse
    {
        return response()->json(['data' => Institution::query()->whereKey($this->user()->institution_id ?? Institution::query()->orderBy('id')->value('id'))->get()]);
    }

    public function updateInstitution(Request $request, Institution $institution): JsonResponse
    {
        $this->requirePermission('settings.manage');
        $institution->update($request->validate([
            'name' => 'required|string|max:200', 'short_name' => 'nullable|string|max:50', 'address' => 'nullable|string|max:250',
            'email' => 'nullable|email', 'phone' => 'nullable|string|max:40', 'website' => 'nullable|url:http,https',
        ]));

        return response()->json(['data' => $institution]);
    }

    public function show(): JsonResponse
    {
        $this->requirePermission('settings.manage');

        return response()->json(['data' => [
            'performance_weights' => [...SystemSetting::DEFAULT_WEIGHTS, ...SystemSetting::read('performance_weights', [])],
            'weight_labels' => PerformanceService::LABELS,
            'reminder_days' => SystemSetting::read('reminder_days', 7),
            'report_introduction' => SystemSetting::read('report_introduction', ''),
            'report_closing' => SystemSetting::read('report_closing', ''),
        ]]);
    }

    public function update(Request $request): JsonResponse
    {
        $this->requirePermission('settings.manage');
        $data = $request->validate([
            'performance_weights' => 'required|array:'.implode(',', array_keys(SystemSetting::DEFAULT_WEIGHTS)),
            'performance_weights.*' => 'required|numeric|between:0,100',
            'reminder_days' => 'required|integer|between:1,60',
            'report_introduction' => 'nullable|string|max:5000', 'report_closing' => 'nullable|string|max:5000',
        ]);
        abort_if(abs(array_sum($data['performance_weights']) - 100) > 0.01, 422, 'Total bobot penilaian harus 100.');
        foreach ($data as $key => $value) {
            SystemSetting::updateOrCreate(['key' => $key], ['value' => $value ?? '']);
        }

        return $this->show();
    }

    /** Pilihan formulir, sudah dibatasi pada kewenangan pengguna. */
    public function lookups(): JsonResponse
    {
        $user = $this->user();
        $faculties = $this->access()->facultyIds($user);
        $programs = $this->access()->studyProgramIds($user);

        return response()->json(['data' => [
            'faculties' => Faculty::when($faculties !== null, fn ($q) => $q->whereIn('id', $faculties))->orderBy('name')->get(['id', 'name', 'code']),
            'study_programs' => StudyProgram::when($programs !== null, fn ($q) => $q->whereIn('id', $programs))->orderBy('name')->get(['id', 'name', 'code', 'faculty_id']),
            'organizational_units' => OrganizationalUnit::orderBy('name')->get(['id', 'name']),
            'fields' => Field::orderBy('name')->get(['id', 'name']),
            'program_categories' => ProgramCategory::orderBy('name')->get(['id', 'name', 'parent_id', 'field_id']),
            'document_categories' => DocumentCategory::orderBy('name')->get(['id', 'name']),
            'periods' => AcademicPeriod::orderByDesc('starts_at')->get(),
            'strategic_goals' => StrategicGoal::where('type', 'objective')->whereHas('plan', fn ($q) => $q->where('is_active', true))->orderBy('code')->get(['id', 'code', 'description']),
            'accreditation_schemes' => AccreditationScheme::where('is_active', true)->get(['id', 'name', 'version']),
        ]]);
    }

    /** Direktori minimal (nama & jabatan) untuk memilih PIC, peserta, atau penerima instruksi. */
    public function people(Request $request): JsonResponse
    {
        $data = $request->validate(['search' => 'nullable|string|max:100', 'purpose' => 'nullable|in:instruction,auditor', 'faculty_id' => 'nullable|integer', 'study_program_id' => 'nullable|integer']);
        $user = $this->user();
        $programs = $this->access()->studyProgramIds($user);
        $faculties = $this->access()->facultyIds($user);
        $people = User::query()->with(['roles:id,name', 'roles.permissions', 'assignments.faculty:id,name', 'assignments.studyProgram:id,name', 'assignments.organizationalUnit:id,name', 'assignments.field:id,name'])
            ->where('is_active', true)
            ->when($data['search'] ?? null, fn ($q, $s) => $q->whereRaw('LOWER(name) LIKE ?', ['%'.addcslashes(mb_strtolower($s), '%_\\').'%']))
            ->when(($data['purpose'] ?? null) === 'auditor', fn ($q) => $q->whereHas('roles', fn ($r) => $r->where('name', Roles::AUDITOR)))
            ->when($programs !== null && ! isset($data['purpose']), fn ($q) => $q->where(fn ($w) => $w->whereKey($user->id)
                ->orWhereHas('assignments', fn ($a) => $a->whereIn('study_program_id', $programs)->orWhere(fn ($f) => $f->whereNull('study_program_id')->whereIn('faculty_id', $faculties)))))
            ->when($data['study_program_id'] ?? null, fn ($q, $id) => $q->whereHas('assignments', fn ($a) => $a->where('study_program_id', $id)))
            ->orderBy('name')->limit(300)->get();
        if (($data['purpose'] ?? null) === 'instruction') {
            $people = $people->filter(fn ($p) => $this->access()->canDirect($user, $p));
        }

        return response()->json(['data' => $people->map(fn ($p) => [
            'id' => $p->id, 'name' => $p->name, 'roles' => $p->roles->pluck('name'),
            'unit' => $p->assignments->map(fn ($a) => $a->studyProgram?->name ?? $a->faculty?->name ?? $a->organizationalUnit?->name ?? $a->field?->name)->filter()->unique()->join(', '),
        ])->values()]);
    }
}
