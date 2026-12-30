<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessRuleException;
use App\Models\AuditLog;
use App\Models\Document;
use App\Services\DocumentStore;
use App\Services\WorkflowEngine;
use App\Support\Subjects;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class DocumentController extends CrudController
{
    protected string $model = Document::class;

    protected string $viewPermission = 'documents.view';

    protected string $managePermission = 'documents.upload';

    protected array $with = ['category:id,name', 'creator:id,name', 'latestVersion', 'faculty:id,name', 'studyProgram:id,name'];

    protected array $detailWith = ['versions.uploader:id,name'];

    protected array $search = ['title', 'description', 'folder'];

    protected array $filters = ['document_category_id', 'folder', 'faculty_id', 'study_program_id', 'documentable_type', 'status'];

    protected array $sorts = ['title', 'created_at', 'expires_at'];

    public function __construct(private readonly DocumentStore $store) {}

    protected function filter(Builder $query, Request $request): void
    {
        $query->when($request->query('tag'), fn ($q, $tag) => $q->whereJsonContains('tags', (string) $tag))
            ->when($request->integer('documentable_id'), fn ($q, $id) => $q->where('documentable_id', $id));
    }

    protected function rules(Request $request, ?Model $record): array
    {
        return [
            ...$this->unitRules(), 'title' => 'required|string|max:250', 'description' => 'nullable|string|max:3000', 'folder' => 'nullable|string|max:150',
            'document_category_id' => 'nullable|integer|exists:document_categories,id,deleted_at,NULL', 'tags' => 'array|max:20', 'tags.*' => 'string|max:40',
            'visibility' => 'required|in:institution,unit,confidential', 'expires_at' => 'nullable|date',
            ...($record ? [] : ['file' => ['required', ...DocumentStore::RULES], 'documentable_type' => 'nullable|string|max:40', 'documentable_id' => 'nullable|required_with:documentable_type|integer']),
        ];
    }

    protected function attributes(array $data): array
    {
        return collect($data)->except('file')->all();
    }

    protected function make(array $data): Model
    {
        if (! empty($data['documentable_type'])) {
            $parent = Subjects::resolve($data['documentable_type'], (int) $data['documentable_id'], $this->user());
            foreach (['faculty_id', 'study_program_id', 'organizational_unit_id', 'field_id'] as $column) {
                $data[$column] = $parent->getAttribute($column);
            }
        }

        return parent::make($data);
    }

    protected function authorizeWrite(Model $record): void
    {
        $user = $this->user();
        if ($record->exists) {
            abort_unless($record->created_by === $user->id || $this->access()->manages($user, $record), 403, 'Anda tidak dapat mengubah dokumen ini.');
            if ($record->isDirty(['faculty_id', 'study_program_id', 'organizational_unit_id', 'field_id'])) {
                $this->requireManages($record);
            }

            return;
        }
        // Dokumen yang menempel pada objek terlihat cukup butuh akses ke objek itu; dokumen pribadi tanpa unit diizinkan.
        $hasUnit = $record->faculty_id || $record->organizational_unit_id;
        abort_unless($record->documentable_type || ! $hasUnit || $this->access()->manages($user, $record), 403, 'Unit ini di luar kewenangan pengelolaan Anda.');
        abort_if($record->visibility === 'institution' && ! $user->can('documents.publish'), 403, 'Anda tidak dapat membagikan dokumen ke seluruh institusi.');
    }

    protected function persist(Model $record, array $data, Request $request): void
    {
        abort_if($record->isDirty('visibility') && $record->visibility === 'institution' && ! $this->user()->can('documents.publish'), 403, 'Anda tidak dapat membagikan dokumen ke seluruh institusi.');
        $new = ! $record->exists;
        $record->created_by ??= $this->user()->id;
        $record->save();
        if ($new) {
            $this->store->addVersion($record, $this->user(), $request->file('file'));
        }
    }

    protected function find(int $id): Model
    {
        $document = Document::with('documentable')->findOrFail($id);
        abort_unless($this->store->canRead($this->user(), $document), 404, 'Data tidak ditemukan.');

        return $document;
    }

    public function addVersion(Request $request, int $id): JsonResource
    {
        $this->requirePermission('documents.upload');
        $document = $this->find($id);
        $this->authorizeWrite($document);
        $data = $request->validate(['file' => ['required', ...DocumentStore::RULES], 'note' => 'nullable|string|max:250']);
        $this->store->addVersion($document, $this->user(), $request->file('file'), $data['note'] ?? null);

        return $this->show($request, $id);
    }

    public function submit(Request $request, int $id, WorkflowEngine $workflow): JsonResource
    {
        $this->requirePermission('documents.upload');
        $document = $this->find($id);
        $this->authorizeWrite($document);
        if (! in_array($document->status, ['draft', 'revision'], true)) {
            throw new BusinessRuleException('Dokumen ini sudah diajukan.');
        }
        $workflow->submit($document, $this->user());

        return $this->show($request, $id);
    }

    public function download(Request $request, int $id): Response
    {
        $document = $this->find($id);
        $version = $request->integer('version') ? $document->versions()->where('version', $request->integer('version'))->firstOrFail() : $document->latestVersion;
        abort_unless($version && Storage::disk($version->disk)->exists($version->path), 404, 'Berkas tidak ditemukan.');
        AuditLog::record('downloaded', $document, [], ['version' => $version->version]);
        $inline = $request->boolean('inline') && in_array($version->mime, DocumentStore::INLINE, true);

        return Storage::disk($version->disk)->response($version->path, $version->original_name, [
            'Content-Type' => $version->mime, 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src 'self'; sandbox",
            'Cache-Control' => 'private, no-store',
        ], $inline ? 'inline' : 'attachment');
    }

    public function folders(): JsonResponse
    {
        $this->requirePermission('documents.view');

        return response()->json(['data' => $this->query()->whereNotNull('folder')->groupBy('folder')->selectRaw('folder, COUNT(*) AS total')->orderBy('folder')->toBase()->get()]);
    }
}
