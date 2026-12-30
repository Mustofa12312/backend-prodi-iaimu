<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Budget;
use App\Models\Document;
use App\Rules\VisibleRecord;
use App\Services\WorkflowEngine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class BudgetController extends Controller
{
    private const WITH = ['program:id,name,code,status,year,semester,responsible_id,progress', 'program.responsible:id,name', 'studyProgram:id,name', 'faculty:id,name', 'organizationalUnit:id,name'];

    public function index(Request $request): JsonResource
    {
        $this->requirePermission('budgets.view');
        $request->validate(['per_page' => 'integer|min:1|max:200']);
        $query = $this->filtered($request);

        $totals = (clone $query)->withSum('realizations as realized', 'amount')->get(['id', 'approved_amount', 'proposed_amount']);
        $approved = (float) $totals->sum('approved_amount');
        $realized = (float) $totals->sum('realized');

        return JsonResource::collection($query->with(self::WITH)->withSum('realizations as realized', 'amount')->latest('id')->paginate($request->integer('per_page', 15)))
            ->additional(['summary' => [
                'proposed' => (float) $totals->sum('proposed_amount'), 'approved' => $approved, 'realized' => $realized,
                'remaining' => $approved - $realized, 'absorption' => $approved > 0 ? round($realized / $approved * 100, 2) : null,
                'by_unit' => $this->byUnit($request),
            ]]);
    }

    public function show(int $id): JsonResponse
    {
        $this->requirePermission('budgets.view');
        $budget = $this->find($id)->load([...self::WITH, 'allocations', 'realizations.recorder:id,name', 'realizations.document.latestVersion']);
        $manages = $this->access()->manages($this->user(), $budget);

        return response()->json(['data' => $budget, 'abilities' => [
            'manage' => $manages && $this->user()->can('budgets.manage'),
            'realize' => $this->user()->can('budgets.realize') && $budget->approved_amount !== null && ($manages || $this->isPic($budget)),
        ]]);
    }

    public function allocations(Request $request, int $id): JsonResponse
    {
        $this->requirePermission('budgets.manage');
        $budget = $this->find($id);
        $this->requireManages($budget);
        $data = $request->validate(['allocations' => 'present|array|max:50', 'allocations.*.description' => 'required|string|max:250', 'allocations.*.amount' => 'required|numeric|min:0']);
        $limit = $budget->approved_amount ?? $budget->proposed_amount;
        if (array_sum(array_column($data['allocations'], 'amount')) > $limit) {
            throw new BusinessRuleException('Total alokasi melebihi anggaran program.');
        }
        DB::transaction(function () use ($budget, $data) {
            $before = $budget->allocations()->get(['description', 'amount'])->toArray();
            $budget->allocations()->delete();
            foreach ($data['allocations'] as $row) {
                $budget->allocations()->create(['description' => $row['description'], 'amount' => $row['amount']]);
            }
            $budget->audit('updated', ['allocations' => $before], ['allocations' => $data['allocations']]);
        });

        return $this->show($id);
    }

    public function realize(Request $request, int $id): JsonResponse
    {
        $this->requirePermission('budgets.realize');
        $budget = $this->find($id);
        abort_unless($this->access()->manages($this->user(), $budget) || $this->isPic($budget), 403, 'Anda bukan PIC program ini.');
        $data = $request->validate([
            'description' => 'required|string|max:250', 'amount' => 'required|numeric|gt:0', 'spent_at' => 'required|date|before_or_equal:today',
            'budget_allocation_id' => ['nullable', 'integer', Rule::exists('budget_allocations', 'id')->where('budget_id', $id)],
            'document_id' => ['nullable', 'integer', new VisibleRecord(Document::class)],
        ]);
        DB::transaction(function () use ($id, $data) {
            $budget = Budget::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($budget->approved_amount === null) {
                throw new BusinessRuleException('Anggaran belum disetujui.');
            }
            if ($budget->realizations()->sum('amount') + $data['amount'] > $budget->approved_amount) {
                throw new BusinessRuleException('Realisasi melebihi anggaran yang disetujui. Ajukan perubahan anggaran terlebih dahulu.');
            }
            $budget->realizations()->create([...$data, 'recorded_by' => $this->user()->id]);
        });

        return $this->show($id)->setStatusCode(201);
    }

    public function destroyRealization(int $id, int $realizationId): JsonResponse
    {
        $this->requirePermission('budgets.manage');
        $budget = $this->find($id);
        $this->requireManages($budget);
        $budget->realizations()->findOrFail($realizationId)->delete();

        return $this->show($id);
    }

    public function requestChange(Request $request, int $id, WorkflowEngine $workflow): JsonResponse
    {
        $this->requirePermission('budgets.manage');
        $budget = $this->find($id);
        $this->requireManages($budget);
        if ($budget->status !== 'approved' || ! $budget->program?->isOfficial()) {
            throw new BusinessRuleException('Perubahan hanya dapat diajukan untuk anggaran yang sudah disetujui.');
        }
        $data = $request->validate(['amount' => 'required|numeric|min:0|max:999999999999', 'reason' => 'required|string|max:250']);
        if ($data['amount'] < $budget->realizations()->sum('amount')) {
            throw new BusinessRuleException('Anggaran baru tidak boleh lebih kecil dari realisasi.');
        }
        DB::transaction(function () use ($budget, $data, $workflow) {
            $budget->update(['requested_amount' => $data['amount'], 'request_reason' => $data['reason']]);
            $workflow->submit($budget, $this->user(), $data['reason']);
        });

        return $this->show($id);
    }

    private function find(int $id): Budget
    {
        return Budget::query()->visibleTo($this->user())->findOrFail($id);
    }

    private function filtered(Request $request): Builder
    {
        return Budget::query()->visibleTo($this->user())
            ->whereHas('program', fn ($q) => $q->where('is_template', false)->where('status', '!=', 'cancelled')
                ->when($request->integer('year'), fn ($w, $v) => $w->where('year', $v))
                ->when($request->query('semester'), fn ($w, $v) => $w->where('semester', $v))
                ->when($request->query('search'), fn ($w, $v) => $w->whereRaw('LOWER(name) LIKE ?', ['%'.addcslashes(mb_strtolower((string) $v), '%_\\').'%'])))
            ->when($request->integer('faculty_id'), fn ($q, $v) => $q->where('faculty_id', $v))
            ->when($request->integer('study_program_id'), fn ($q, $v) => $q->where('study_program_id', $v));
    }

    private function byUnit(Request $request): array
    {
        return $this->filtered($request)->with(['studyProgram:id,name', 'faculty:id,name'])->withSum('realizations as realized', 'amount')->get()
            ->groupBy(fn ($b) => $b->studyProgram?->name ?? $b->faculty?->name ?? 'Institusi')
            ->map(fn ($rows, $name) => ['name' => $name, 'approved' => (float) $rows->sum('approved_amount'), 'realized' => (float) $rows->sum('realized')])
            ->sortByDesc('approved')->take(12)->values()->all();
    }

    private function isPic(Budget $budget): bool
    {
        return $budget->program->responsible_id === $this->user()->id || $budget->program->pics()->whereKey($this->user()->id)->exists();
    }
}
