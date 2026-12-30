<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Concerns\HasUnitScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;

/**
 * Kontrak bersama seluruh modul: izin → cakupan unit → validasi → transaksi.
 * Subclass cukup mendefinisikan model, izin, dan aturan validasi.
 */
abstract class CrudController extends Controller
{
    /** @var class-string<Model> */
    protected string $model;

    protected string $viewPermission;

    protected string $managePermission;

    protected array $with = [];

    protected array $detailWith = [];

    protected array $search = [];

    protected array $filters = [];

    protected array $sorts = ['id', 'created_at'];

    protected string $defaultSort = '-id';

    /** 'manages' = pengelola langsung unit; 'covers' = atasan yang membawahi unit. */
    protected string $writeScope = 'manages';

    abstract protected function rules(Request $request, ?Model $record): array;

    public function index(Request $request): JsonResource
    {
        $this->requirePermission($this->viewPermission);
        $request->validate(['per_page' => 'integer|min:1|max:200', 'search' => 'nullable|string|max:120', 'sort' => 'nullable|string|max:40']);

        return JsonResource::collection($this->listing($request)->paginate($request->integer('per_page', 15))->withQueryString());
    }

    public function show(Request $request, int $id): JsonResource
    {
        $this->requirePermission($this->viewPermission);

        return new JsonResource($this->find($id)->load([...$this->with, ...$this->detailWith]));
    }

    public function store(Request $request): JsonResponse
    {
        $this->requirePermission($this->managePermission);
        $data = $request->validate($this->rules($request, null));
        $record = DB::transaction(function () use ($data, $request) {
            $record = $this->make($data);
            $this->authorizeWrite($record);
            $this->persist($record, $data, $request);

            return $record;
        });

        return (new JsonResource($record->fresh([...$this->with, ...$this->detailWith])))->response()->setStatusCode(201);
    }

    public function update(Request $request, int $id): JsonResource
    {
        $this->requirePermission($this->managePermission);
        $record = $this->find($id);
        $this->authorizeWrite($record);
        $data = $request->validate($this->rules($request, $record));
        DB::transaction(function () use ($record, $data, $request) {
            $record->fill($this->attributes($data));
            // Cek ulang: perubahan unit tidak boleh memindahkan data ke luar kewenangan.
            $this->authorizeWrite($record);
            $this->persist($record, $data, $request);
        });

        return new JsonResource($record->fresh([...$this->with, ...$this->detailWith]));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->requirePermission($this->managePermission);
        $record = $this->find($id);
        $this->authorizeWrite($record);
        $this->beforeDelete($record);
        $record->delete();

        return response()->json(['message' => 'Data diarsipkan.']);
    }

    protected function listing(Request $request): Builder
    {
        $query = $this->query()->with($this->with);
        if ($term = trim((string) $request->query('search'))) {
            $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';
            $query->where(function (Builder $q) use ($like) {
                foreach ($this->search as $column) {
                    if (str_contains($column, '.')) {
                        [$relation, $field] = explode('.', $column);
                        $q->orWhereHas($relation, fn ($r) => $r->whereRaw("LOWER($field) LIKE ?", [$like]));
                    } else {
                        $q->orWhereRaw("LOWER({$q->qualifyColumn($column)}) LIKE ?", [$like]);
                    }
                }
            });
        }
        foreach ($this->filters as $column) {
            if ($request->filled($column) && is_scalar($value = $request->query($column))) {
                $values = explode(',', (string) $value);
                if (str_ends_with($column, '_id') || $column === 'year') {
                    $values = array_map('intval', $values);
                }
                $query->whereIn($query->qualifyColumn($column), $values);
            }
        }
        $this->filter($query, $request);

        $sort = (string) $request->query('sort', $this->defaultSort);
        $column = ltrim($sort, '-');
        if (! in_array($column, [...$this->sorts, ltrim($this->defaultSort, '-')], true)) {
            [$sort, $column] = [$this->defaultSort, ltrim($this->defaultSort, '-')];
        }

        return $query->orderBy($query->qualifyColumn($column), str_starts_with($sort, '-') ? 'desc' : 'asc')
            ->when($column !== 'id', fn ($q) => $q->orderByDesc($q->qualifyColumn('id')));
    }

    protected function query(): Builder
    {
        $query = $this->model::query();

        return $this->isScoped() ? $query->visibleTo($this->user()) : $query;
    }

    protected function find(int $id): Model
    {
        return $this->query()->findOrFail($id);
    }

    protected function filter(Builder $query, Request $request): void {}

    protected function make(array $data): Model
    {
        $record = new $this->model($this->attributes($data));
        if ($this->isScoped()) {
            $record->fillUnitHierarchy();
        }

        return $record;
    }

    /** Kolom yang langsung diisikan ke model (tanpa relasi). */
    protected function attributes(array $data): array
    {
        return $data;
    }

    protected function persist(Model $record, array $data, Request $request): void
    {
        $record->save();
    }

    protected function beforeDelete(Model $record): void {}

    protected function authorizeWrite(Model $record): void
    {
        if ($this->isScoped()) {
            if ($record->isDirty('study_program_id')) {
                $record->fillUnitHierarchy();
            }
            $this->writeScope === 'covers' ? $this->requireCovers($record) : $this->requireManages($record);
        }
    }

    protected function unitRules(): array
    {
        return [
            'faculty_id' => 'nullable|integer|exists:faculties,id,deleted_at,NULL',
            'study_program_id' => 'nullable|integer|exists:study_programs,id,deleted_at,NULL',
            'organizational_unit_id' => 'nullable|integer|exists:organizational_units,id,deleted_at,NULL',
            'field_id' => 'nullable|integer|exists:fields,id,deleted_at,NULL',
        ];
    }

    private function isScoped(): bool
    {
        return in_array(HasUnitScope::class, class_uses_recursive($this->model), true);
    }
}
