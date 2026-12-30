<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessRuleException;
use App\Models\AcademicPeriod;
use App\Models\AuditLog;
use App\Models\Report;
use App\Models\SystemSetting;
use App\Services\ReportBuilder;
use App\Services\ReportExporter;
use App\Services\WorkflowEngine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class ReportController extends CrudController
{
    protected string $model = Report::class;

    protected string $viewPermission = 'reports.view';

    protected string $managePermission = 'reports.manage';

    protected array $with = ['faculty:id,name', 'studyProgram:id,name', 'field:id,name', 'creator:id,name', 'approver:id,name', 'archive'];

    protected array $detailWith = ['sections'];

    protected array $search = ['title', 'number'];

    protected array $filters = ['year', 'semester', 'type', 'status', 'faculty_id', 'study_program_id'];

    protected array $sorts = ['title', 'year', 'created_at'];

    public function __construct(private readonly ReportBuilder $builder, private readonly WorkflowEngine $workflow) {}

    protected function query(): Builder
    {
        // Draf orang lain belum menjadi laporan resmi.
        return parent::query()->where(fn ($q) => $q->where('status', '!=', 'draft')->orWhere('created_by', $this->user()->id));
    }

    protected function listing(Request $request): Builder
    {
        return parent::listing($request)->select(array_map(fn ($c) => "reports.$c", ['id', 'type', 'number', 'title', 'year', 'semester', 'status', 'faculty_id', 'study_program_id', 'field_id', 'created_by', 'approved_by', 'generated_at', 'submitted_at', 'approved_at', 'created_at']));
    }

    protected function rules(Request $request, ?Model $record): array
    {
        $sections = ['sections' => 'array', 'sections.*' => 'nullable|string|max:20000'];
        if ($record) {
            return ['title' => 'required|string|max:250', ...$sections];
        }

        return [
            'type' => ['required', Rule::in(array_keys(ReportBuilder::TYPES))], 'title' => 'nullable|string|max:250',
            'year' => 'required|integer|between:2000,2100', 'semester' => 'required|in:odd,even,annual',
            'study_program_id' => 'nullable|required_if:type,study_program|integer|exists:study_programs,id,deleted_at,NULL',
            'faculty_id' => 'nullable|required_if:type,faculty|integer|exists:faculties,id,deleted_at,NULL',
            'field_id' => 'nullable|required_if:type,field|integer|exists:fields,id,deleted_at,NULL', ...$sections,
        ];
    }

    protected function attributes(array $data): array
    {
        return collect($data)->except('sections')->all();
    }

    protected function persist(Model $record, array $data, Request $request): void
    {
        /** @var Report $record */
        $new = ! $record->exists;
        if ($new) {
            $period = AcademicPeriod::where('year', $record->year)->where('semester', $record->semester)->first();
            if ($record->type === 'study_program' && $period?->report_opens_at?->isFuture()) {
                throw new BusinessRuleException('Periode pelaporan belum dibuka. Laporan dapat dibuat mulai '.$period->report_opens_at->format('d/m/Y').'.');
            }
            $record->created_by = $this->user()->id;
            $record->number = sprintf('LAP/%s/%d/%s', strtoupper(str_replace('_', '-', $record->type)), $record->year, strtoupper(bin2hex(random_bytes(3))));
            $record->title ??= ReportBuilder::TYPES[$record->type][0];
        } else {
            $this->ensureEditable($record);
        }
        $record->save();
        if ($new) {
            $position = 0;
            foreach (ReportBuilder::SECTIONS as $key => $title) {
                $record->sections()->create(['key' => $key, 'title' => $title, 'position' => ++$position, 'content' => match ($key) {
                    'introduction' => SystemSetting::read('report_introduction'), 'closing' => SystemSetting::read('report_closing'), default => null,
                }]);
            }
            $this->fillSnapshot($record);
        }
        foreach (array_intersect_key($data['sections'] ?? [], ReportBuilder::SECTIONS) as $key => $content) {
            $record->sections()->where('key', $key)->update(['content' => $content]);
        }
    }

    protected function beforeDelete(Model $record): void
    {
        $this->ensureEditable($record);
    }

    public function show(Request $request, int $id): JsonResource
    {
        $resource = parent::show($request, $id);
        $report = $resource->resource;
        $pending = $this->workflow->pendingInstance($report);

        return $resource->additional([
            'abilities' => ['edit' => $report->isEditable() && $report->created_by === $this->user()->id,
                'approve' => $pending && $this->workflow->inbox($this->user())->whereKey($pending->id)->exists()],
            'approvals' => $this->workflow->history($report),
        ]);
    }

    public function generate(Request $request, int $id): JsonResource
    {
        $this->requirePermission('reports.manage');
        $report = $this->find($id);
        $this->ensureEditable($report);
        $this->fillSnapshot($report);

        return $this->show($request, $id);
    }

    public function submit(Request $request, int $id): JsonResource
    {
        $this->requirePermission('reports.manage');
        $report = $this->find($id);
        $this->ensureEditable($report);
        if (blank($report->sections()->where('key', 'executive_summary')->value('content'))) {
            throw new BusinessRuleException('Isi ringkasan eksekutif sebelum mengirim laporan.');
        }
        DB::transaction(function () use ($report) {
            $this->fillSnapshot($report);
            $this->workflow->submit($report, $this->user());
        });

        return $this->show($request, $id);
    }

    public function approve(Request $request, int $id): JsonResource
    {
        $data = $request->validate(['action' => 'in:approved,revision,rejected', 'note' => 'required_if:action,revision,rejected|nullable|string|max:2000']);
        $report = $this->find($id);
        $instance = $this->workflow->pendingInstance($report) ?? throw new BusinessRuleException('Laporan tidak sedang menunggu persetujuan.', 409);
        $this->requirePermission('approvals.act');
        $this->workflow->act($instance, $this->user(), $data['action'] ?? 'approved', $data['note'] ?? null);

        return $this->show($request, $id);
    }

    public function export(Request $request, int $id, ReportExporter $exporter): Response
    {
        $this->requirePermission('reports.view');
        $format = $request->validate(['format' => 'required|in:pdf,xlsx'])['format'];
        $report = $this->find($id);
        AuditLog::record('downloaded', $report, [], ['format' => $format]);
        $name = str_replace('/', '-', $report->number).'.'.$format;
        // Laporan yang sudah sah selalu diambil dari arsip agar isinya identik.
        $archive = $format === 'pdf' ? $report->archive : null;
        $contents = $archive ? Storage::disk($archive->disk)->get($archive->path) : null;
        $contents ??= $format === 'pdf' ? $exporter->pdf($report) : $exporter->excel($report);

        return response($contents, 200, [
            'Content-Type' => $format === 'pdf' ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"$name\"",
        ]);
    }

    private function fillSnapshot(Report $report): void
    {
        $report->update(['snapshot' => $this->builder->build($report->load(['studyProgram', 'faculty', 'field']), $this->user()), 'generated_at' => now()]);
    }

    private function ensureEditable(Report $report): void
    {
        abort_unless($report->created_by === $this->user()->id, 403, 'Hanya penyusun yang dapat mengubah laporan ini.');
        if (! $report->isEditable()) {
            throw new BusinessRuleException('Laporan yang sudah dikirim atau disetujui tidak dapat diubah.');
        }
    }
}
