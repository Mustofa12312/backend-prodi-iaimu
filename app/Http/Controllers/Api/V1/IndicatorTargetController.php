<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessRuleException;
use App\Models\Document;
use App\Models\IndicatorTarget;
use App\Models\PerformanceIndicator;
use App\Rules\VisibleRecord;
use App\Services\Notifier;
use App\Services\WorkflowEngine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;

class IndicatorTargetController extends CrudController
{
    protected string $model = IndicatorTarget::class;

    protected string $viewPermission = 'indicators.view';

    protected string $managePermission = 'indicators.target';

    protected array $with = ['indicator.goal:id,code,description', 'latestValidated', 'studyProgram:id,name', 'faculty:id,name', 'organizationalUnit:id,name', 'responsible:id,name'];

    protected array $detailWith = ['realizations.recorder:id,name', 'realizations.validator:id,name', 'realizations.document.latestVersion'];

    protected array $search = ['indicator.name', 'indicator.code'];

    protected array $filters = ['year', 'semester', 'faculty_id', 'study_program_id', 'performance_indicator_id'];

    protected array $sorts = ['target_value', 'year'];

    protected function filter(Builder $query, Request $request): void
    {
        $query->when($request->query('type'), fn ($q, $t) => $q->whereHas('indicator', fn ($i) => $i->where('type', $t)))
            ->when($request->boolean('needs_validation'), fn ($q) => $q->whereHas('realizations', fn ($r) => $r->where('status', 'pending')));
    }

    protected function rules(Request $request, ?Model $record): array
    {
        return [
            ...$this->unitRules(),
            'performance_indicator_id' => 'required|integer|exists:performance_indicators,id,deleted_at,NULL,is_active,1',
            'year' => 'required|integer|between:2000,2100', 'semester' => 'required|in:odd,even',
            'target_value' => 'required|numeric', 'responsible_id' => 'nullable|integer|exists:users,id,deleted_at,NULL',
        ];
    }

    protected function attributes(array $data): array
    {
        return [...$data, 'field_id' => PerformanceIndicator::whereKey($data['performance_indicator_id'])->value('field_id')];
    }

    protected function persist(Model $record, array $data, Request $request): void
    {
        $exists = IndicatorTarget::query()->whereKeyNot($record->id ?? 0)
            ->where($record->only(['performance_indicator_id', 'year', 'semester', 'faculty_id', 'study_program_id', 'organizational_unit_id']))->exists();
        if ($exists) {
            throw new BusinessRuleException('Target indikator ini sudah ada untuk unit dan periode yang sama.');
        }
        if ($record->exists && $record->isDirty(['target_value', 'performance_indicator_id', 'year', 'semester']) && $record->realizations()->exists()) {
            throw new BusinessRuleException('Target yang sudah memiliki realisasi hanya dapat diubah melalui pengajuan perubahan target.');
        }
        $record->save();
    }

    protected function beforeDelete(Model $record): void
    {
        if ($record->realizations()->exists()) {
            throw new BusinessRuleException('Target yang sudah memiliki realisasi tidak dapat dihapus.');
        }
    }

    public function realize(Request $request, int $id, Notifier $notifier): JsonResource
    {
        $this->requirePermission('indicators.realize');
        $target = $this->find($id);
        abort_unless($this->access()->manages($this->user(), $target) || $target->responsible_id === $this->user()->id, 403, 'Unit ini di luar kewenangan pengelolaan Anda.');
        $data = $request->validate([
            'value' => 'required|numeric', 'measured_at' => 'required|date|before_or_equal:today', 'note' => 'nullable|string|max:2000',
            'document_id' => ['nullable', 'integer', new VisibleRecord(Document::class)],
        ]);
        $target->realizations()->create([...$data, 'recorded_by' => $this->user()->id]);

        return $this->show($request, $id);
    }

    public function validateRealization(Request $request, int $id, int $realizationId, Notifier $notifier): JsonResource
    {
        $this->requirePermission('indicators.validate');
        $target = $this->find($id);
        $this->requireCovers($target);
        $data = $request->validate(['status' => 'required|in:validated,rejected', 'validation_note' => 'required_if:status,rejected|nullable|string|max:250']);
        $realization = $target->realizations()->findOrFail($realizationId);
        if ($realization->status !== 'pending') {
            throw new BusinessRuleException('Realisasi ini sudah divalidasi.', 409);
        }
        if ($realization->recorded_by === $this->user()->id) {
            throw new BusinessRuleException('Realisasi harus divalidasi oleh orang yang berbeda dari penginput.');
        }
        $realization->update([...$data, 'validated_by' => $this->user()->id, 'validated_at' => now()]);
        $notifier->send($realization->recorded_by, 'document', 'Capaian indikator '.($data['status'] === 'validated' ? 'divalidasi' : 'ditolak'), $target->indicator->name.($data['validation_note'] ?? null ? ": {$data['validation_note']}" : ''), '/indicators');

        return $this->show($request, $id);
    }

    public function requestChange(Request $request, int $id, WorkflowEngine $workflow): JsonResource
    {
        $this->requirePermission('indicators.target');
        $target = $this->find($id);
        $this->requireManages($target);
        $data = $request->validate(['target_value' => 'required|numeric', 'reason' => 'required|string|max:250']);
        DB::transaction(function () use ($target, $data, $workflow) {
            $target->update(['requested_value' => $data['target_value'], 'request_reason' => $data['reason']]);
            $workflow->submit($target, $this->user(), $data['reason']);
        });

        return $this->show($request, $id);
    }

    /** Tren capaian per periode dan perbandingan antarunit untuk satu indikator. */
    public function trend(Request $request): JsonResponse
    {
        $this->requirePermission('indicators.view');
        $data = $request->validate(['performance_indicator_id' => 'required|integer']);
        $rows = IndicatorTarget::query()->visibleTo($this->user())->with($this->with)->where($data)->orderBy('year')->orderByDesc('semester')->get();

        return response()->json(['data' => [
            'periods' => $rows->groupBy(fn ($t) => $t->year.($t->semester === 'odd' ? ' Ganjil' : ' Genap'))->map(fn ($g, $period) => [
                'period' => $period, 'target' => round($g->avg('target_value'), 2),
                'actual' => ($v = $g->map(fn ($t) => $t->latestValidated?->value)->filter(fn ($x) => $x !== null))->isEmpty() ? null : round($v->avg(), 2),
            ])->values(),
            'units' => $rows->where('year', $rows->max('year'))->map(fn ($t) => [
                'unit' => $t->studyProgram?->name ?? $t->faculty?->name ?? 'Institusi', 'period' => $t->year.'/'.$t->semester, 'achievement' => $t->achievement,
            ])->values(),
        ]]);
    }
}
