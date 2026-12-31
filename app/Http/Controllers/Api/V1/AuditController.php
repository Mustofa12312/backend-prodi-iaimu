<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessRuleException;
use App\Models\Audit;
use App\Models\FollowUp;
use App\Services\FollowUpService;
use App\Services\Notifier;
use App\Services\ReportExporter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class AuditController extends CrudController
{
    protected string $model = Audit::class;

    protected string $viewPermission = 'quality_audits.view';

    protected string $managePermission = 'quality_audits.plan';

    protected string $writeScope = 'covers';

    protected array $with = ['plan:id,name,standards', 'faculty:id,name', 'studyProgram:id,name', 'leadAuditor:id,name', 'auditors:id,name'];

    protected array $detailWith = ['findings.followUps.pic:id,name'];

    protected array $search = ['title'];

    protected array $filters = ['stage', 'audit_plan_id', 'faculty_id', 'study_program_id'];

    protected array $sorts = ['scheduled_at', 'title'];

    protected string $defaultSort = '-scheduled_at';

    protected function rules(Request $request, ?Model $record): array
    {
        return [
            ...$this->unitRules(), 'audit_plan_id' => 'required|integer|exists:audit_plans,id,deleted_at,NULL', 'title' => 'required|string|max:250', 'scheduled_at' => 'required|date',
            'lead_auditor_id' => 'required|integer|exists:users,id,deleted_at,NULL', 'auditor_ids' => 'array|max:20', 'auditor_ids.*' => 'integer|distinct|exists:users,id,deleted_at,NULL',
            'instruments' => 'array|max:100', 'instruments.*' => 'required|string|max:500', 'summary' => 'nullable|string|max:10000',
        ];
    }

    protected function attributes(array $data): array
    {
        return collect($data)->except('auditor_ids')->all();
    }

    protected function persist(Model $record, array $data, Request $request): void
    {
        if ($record->exists && $record->stage === 'closed') {
            throw new BusinessRuleException('Audit yang sudah ditutup tidak dapat diubah.');
        }
        $new = ! $record->exists;
        $record->save();
        $record->auditors()->sync($data['auditor_ids'] ?? $record->auditors()->pluck('users.id'));
        if ($new) {
            app(Notifier::class)->send([$record->lead_auditor_id, ...($data['auditor_ids'] ?? [])], 'task', 'Penugasan audit mutu', "{$record->title} — {$record->scheduled_at->format('d/m/Y')}", '/quality-audits');
        }
    }

    public function show(Request $request, int $id): JsonResource
    {
        $resource = parent::show($request, $id);

        return $resource->additional(['abilities' => ['audit' => $this->mayAudit($resource->resource) && $resource->resource->stage !== 'closed']]);
    }

    /** Siklus audit hanya bergerak maju dan tidak dapat ditutup sebelum tindak lanjut selesai. */
    public function advance(Request $request, int $id): JsonResource
    {
        $audit = $this->auditable($id);
        $next = Audit::STAGES[array_search($audit->stage, Audit::STAGES, true) + 1];
        $findings = $audit->findings()->pluck('id');
        $followUps = FollowUp::where('source_type', 'audit_finding')->whereIn('source_id', $findings);
        if (in_array($next, ['verification', 'closed'], true) && (clone $followUps)->where('status', '!=', 'completed')->exists()) {
            throw new BusinessRuleException('Masih ada tindak lanjut temuan yang belum selesai.');
        }
        $data = $request->validate(['summary' => 'nullable|string|max:10000']);
        $audit->update(['stage' => $next, ...array_filter($data)]);

        return $this->show($request, $id);
    }

    public function storeFinding(Request $request, int $id): JsonResource
    {
        $audit = $this->auditable($id);
        $audit->findings()->create($request->validate(['standard' => 'nullable|string|max:250', 'category' => 'required|in:major,minor,observation', 'description' => 'required|string|max:5000', 'recommendation' => 'nullable|string|max:5000']));

        return $this->show($request, $id);
    }

    public function followUp(Request $request, int $id, int $findingId, FollowUpService $service): JsonResponse
    {
        $audit = $this->auditable($id);
        $finding = $audit->findings()->findOrFail($findingId);
        $data = $request->validate(['description' => 'required|string|max:2000', 'priority' => 'required|in:low,medium,high,urgent', 'pic_id' => 'required|integer|exists:users,id,deleted_at,NULL', 'due_date' => 'required|date|after_or_equal:today']);
        $followUp = DB::transaction(function () use ($finding, $audit, $data, $service) {
            $finding->update(['recommendation' => $finding->recommendation ?? $data['description']]);

            return $service->fromSource($finding, $audit, 'audit', $this->user(), $data);
        });

        return response()->json(['data' => $followUp], 201);
    }

    public function export(int $id, ReportExporter $exporter): Response
    {
        $this->requirePermission('quality_audits.view');
        $audit = $this->find($id);

        return response($exporter->auditPdf($audit), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"audit-mutu-{$audit->id}.pdf\"",
        ]);
    }

    private function auditable(int $id): Audit
    {
        $audit = $this->find($id);
        abort_unless($this->mayAudit($audit), 403, 'Hanya auditor yang ditugaskan yang dapat mengisi audit ini.');
        if ($audit->stage === 'closed') {
            throw new BusinessRuleException('Audit sudah ditutup.');
        }

        return $audit;
    }

    private function mayAudit(Audit $audit): bool
    {
        return $this->user()->can('quality_audits.conduct') && ($audit->isAuditor($this->user()) || $this->user()->can('scope.manage_all'));
    }
}
