<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessRuleException;
use App\Exports\WorkbookExport;
use App\Http\Controllers\Controller;
use App\Models\AccreditationDocument;
use App\Models\AccreditationElement;
use App\Models\AccreditationScheme;
use App\Models\Document;
use App\Models\User;
use App\Services\DocumentStore;
use App\Services\Notifier;
use App\Services\ReportBuilder;
use App\Support\Roles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;

class AccreditationDocumentController extends Controller
{
    private const WITH = ['element.criterion', 'studyProgram:id,name', 'pic:id,name', 'document.latestVersion'];

    public function __construct(private readonly Notifier $notifier) {}

    public function index(Request $request): JsonResource
    {
        $this->requirePermission('accreditation.view');
        $request->validate(['per_page' => 'integer|min:1|max:200']);
        $counts = $this->filtered($request, false)->reorder()->groupBy('status')->selectRaw('status, COUNT(*) AS total')->toBase()->pluck('total', 'status');
        $total = $counts->sum();

        return JsonResource::collection($this->filtered($request)->with(self::WITH)->orderBy('study_program_id')->orderBy('accreditation_element_id')->paginate($request->integer('per_page', 50)))
            ->additional(['summary' => [
                'total' => $total, 'statuses' => $counts, 'readiness' => $total ? round(($counts['valid'] ?? 0) / $total * 100, 2) : null,
                'expiring' => $this->filtered($request, false)->where('status', 'valid')->whereBetween('expires_at', [today(), today()->addDays(60)])->count(),
            ]]);
    }

    public function show(int $id): JsonResponse
    {
        $this->requirePermission('accreditation.view');
        $record = $this->find($id)->load([...self::WITH, 'document.versions.uploader:id,name', 'verifications.user:id,name']);
        $user = $this->user();

        return response()->json(['data' => $record, 'abilities' => [
            'manage' => $user->can('accreditation.manage') && $this->access()->manages($user, $record),
            'upload' => $this->canUpload($record), 'verify' => $record->status === 'awaiting' && $this->canVerify($record),
        ]]);
    }

    /** Siapkan daftar dokumen prodi dari instrumen aktif; aman dijalankan ulang saat instrumen bertambah. */
    public function initialize(Request $request): JsonResponse
    {
        $this->requirePermission('accreditation.manage');
        $data = $request->validate(['study_program_id' => 'required|integer|exists:study_programs,id,deleted_at,NULL', 'accreditation_scheme_id' => 'required|integer|exists:accreditation_schemes,id,deleted_at,NULL']);
        $scheme = AccreditationScheme::findOrFail($data['accreditation_scheme_id']);
        $probe = (new AccreditationDocument(['study_program_id' => $data['study_program_id'], 'field_id' => $scheme->field_id]))->fillUnitHierarchy();
        $this->requireManages($probe);
        $elements = AccreditationElement::whereHas('criterion', fn ($q) => $q->where('accreditation_scheme_id', $scheme->id))
            ->whereNotIn('id', AccreditationDocument::withTrashed()->where('study_program_id', $data['study_program_id'])->select('accreditation_element_id'))->pluck('id');
        DB::transaction(fn () => $elements->each(fn ($id) => AccreditationDocument::create(['study_program_id' => $data['study_program_id'], 'field_id' => $scheme->field_id, 'accreditation_element_id' => $id])));

        return response()->json(['message' => "{$elements->count()} butir dokumen disiapkan.", 'count' => $elements->count()], 201);
    }

    public function assign(Request $request, int $id): JsonResponse
    {
        $this->requirePermission('accreditation.manage');
        $record = $this->find($id);
        $this->requireManages($record);
        $data = $request->validate(['pic_id' => 'nullable|integer|exists:users,id,deleted_at,NULL', 'due_date' => 'nullable|date']);
        $record->fill($data);
        $assigned = $record->pic_id && $record->isDirty('pic_id');
        if ($assigned && $record->status === 'missing') {
            $record->status = 'in_process';
        }
        $record->save();
        if ($assigned) {
            $this->notifier->send($record->pic_id, 'document', 'Penugasan dokumen akreditasi', $record->element->name, '/accreditation');
        }

        return $this->show($id);
    }

    /** Unggah bukti: membuat dokumen baru atau versi berikutnya. */
    public function upload(Request $request, DocumentStore $store): JsonResponse
    {
        $data = $request->validate(['accreditation_document_id' => 'required|integer', 'file' => ['required', ...DocumentStore::RULES], 'expires_at' => 'nullable|date|after:today', 'note' => 'nullable|string|max:250']);
        $record = $this->find($data['accreditation_document_id']);
        abort_unless($this->canUpload($record), 403, 'Anda bukan penanggung jawab dokumen ini.');
        DB::transaction(function () use ($record, $data, $request, $store) {
            $file = $request->file('file');
            if ($record->document) {
                $store->addVersion($record->document, $this->user(), $file, $data['note'] ?? null);
                $record->document->update(['expires_at' => $data['expires_at'] ?? null]);
            } else {
                $record->document_id = $store->create($this->user(), [
                    'title' => "{$record->element->code} {$record->element->name}", 'folder' => 'Akreditasi', 'expires_at' => $data['expires_at'] ?? null,
                    'documentable_type' => $record->getMorphClass(), 'documentable_id' => $record->id,
                    ...$record->only(['faculty_id', 'study_program_id', 'field_id']),
                ], $file)->id;
            }
            $before = $record->status;
            $record->fill(['status' => 'awaiting', 'expires_at' => $data['expires_at'] ?? null])->save();
            $record->verifications()->create(['user_id' => $this->user()->id, 'status_before' => $before, 'status_after' => 'awaiting', 'note' => $data['note'] ?? null]);
        });
        $verifiers = User::permission('accreditation.verify')->with(['roles.permissions', 'assignments'])->where('is_active', true)->get()
            ->filter(fn ($u) => ! $this->access()->isGlobal($u) && $this->access()->covers($u, $record) && $u->id !== $this->user()->id);
        $this->notifier->send($verifiers, 'document', 'Dokumen akreditasi menunggu verifikasi', "{$record->element->name} — {$record->studyProgram->name}", '/accreditation');

        return $this->show($record->id)->setStatusCode(201);
    }

    public function verify(Request $request, int $id): JsonResponse
    {
        $record = $this->find($id);
        abort_unless($this->canVerify($record), 403, 'Anda tidak berwenang memverifikasi dokumen ini.');
        $data = $request->validate(['status' => 'required|in:valid,revision', 'note' => 'required_if:status,revision|nullable|string|max:2000']);
        if ($record->status !== 'awaiting') {
            throw new BusinessRuleException('Dokumen tidak sedang menunggu verifikasi.', 409);
        }
        DB::transaction(function () use ($record, $data) {
            $record->update(['status' => $data['status'], 'reviewer_note' => $data['note'] ?? null]);
            $record->verifications()->create(['user_id' => $this->user()->id, 'status_before' => 'awaiting', 'status_after' => $data['status'], 'note' => $data['note'] ?? null]);
        });
        $this->notifier->send([$record->pic_id, $record->document?->created_by], 'document', $data['status'] === 'valid' ? 'Dokumen akreditasi valid' : 'Dokumen akreditasi perlu revisi',
            $record->element->name.(filled($data['note'] ?? null) ? ": {$data['note']}" : ''), '/accreditation');

        return $this->show($id);
    }

    public function export(Request $request): Response
    {
        $this->requirePermission('accreditation.view');
        $rows = $this->filtered($request)->with(self::WITH)->orderBy('study_program_id')->orderBy('accreditation_element_id')->get()
            ->map(fn ($d) => [$d->studyProgram->name, $d->element->criterion->code, $d->element->criterion->name, $d->element->code, $d->element->name, $d->pic?->name ?? '-', ReportBuilder::STATUS[$d->status] ?? $d->status, $d->expires_at?->toDateString() ?? '-']);

        return response(Excel::raw(new WorkbookExport(['Kelengkapan' => [['Prodi', 'Kode kriteria', 'Kriteria', 'Kode elemen', 'Elemen', 'Penanggung jawab', 'Status', 'Berlaku sampai'], ...$rows]]), ExcelFormat::XLSX), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Content-Disposition' => 'attachment; filename="kelengkapan-akreditasi.xlsx"',
        ]);
    }

    private function filtered(Request $request, bool $withStatus = true): Builder
    {
        return AccreditationDocument::query()->visibleTo($this->user())
            ->when($request->integer('faculty_id'), fn ($q, $v) => $q->where('faculty_id', $v))
            ->when($request->integer('study_program_id'), fn ($q, $v) => $q->where('study_program_id', $v))
            ->when($request->integer('criterion_id'), fn ($q, $v) => $q->whereHas('element', fn ($e) => $e->where('accreditation_criterion_id', $v)))
            ->when($request->query('search'), fn ($q, $v) => $q->whereHas('element', fn ($e) => $e->whereRaw('LOWER(name) LIKE ?', ['%'.addcslashes(mb_strtolower((string) $v), '%_\\').'%'])))
            ->when($withStatus && $request->filled('status'), fn ($q) => $q->where('status', (string) $request->query('status')));
    }

    private function find(int $id): AccreditationDocument
    {
        return AccreditationDocument::query()->visibleTo($this->user())->findOrFail($id);
    }

    private function canUpload(AccreditationDocument $record): bool
    {
        return $this->user()->can('accreditation.upload') && ($record->pic_id === $this->user()->id || $this->access()->manages($this->user(), $record));
    }

    /** Pemeriksa harus membawahi unit dan bukan pengunggah versi terakhir. */
    private function canVerify(AccreditationDocument $record): bool
    {
        return $this->user()->can('accreditation.verify') && $this->access()->covers($this->user(), $record)
            && $record->document?->latestVersion?->uploaded_by !== $this->user()->id;
    }
}
