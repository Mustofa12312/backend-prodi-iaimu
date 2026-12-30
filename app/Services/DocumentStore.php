<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\User;
use App\Support\UnitAccess;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DocumentStore
{
    public const RULES = ['file', 'max:20480', 'mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,csv,txt,jpg,jpeg,png,webp,zip',
        'extensions:pdf,doc,docx,xls,xlsx,ppt,pptx,csv,txt,jpg,jpeg,png,webp,zip'];

    /** Tipe yang aman ditampilkan inline di browser. */
    public const INLINE = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'text/plain'];

    public function __construct(private readonly UnitAccess $access) {}

    public function create(User $user, array $attributes, UploadedFile $file): Document
    {
        return DB::transaction(function () use ($user, $attributes, $file) {
            $document = Document::create([...$attributes, 'created_by' => $user->id]);
            $this->addVersion($document, $user, $file);

            return $document;
        });
    }

    public function addVersion(Document $document, User $user, UploadedFile $file, ?string $note = null): DocumentVersion
    {
        return $this->store($document, $user, $file->getContent(), $file->getClientOriginalName(), $file->getMimeType() ?? 'application/octet-stream', $note);
    }

    public function createFromContents(User $user, string $title, string $contents, string $name, string $folder): Document
    {
        $document = Document::create(['title' => $title, 'folder' => $folder, 'visibility' => 'confidential', 'created_by' => $user->id]);
        $this->store($document, $user, $contents, $name, (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents) ?: 'application/octet-stream');

        return $document;
    }

    /** Akses dokumen: cakupan unit, atau turunan dari objek induk selama tidak rahasia. */
    public function canRead(User $user, Document $document): bool
    {
        if ($this->access->canView($user, $document)) {
            return true;
        }
        $parent = $document->documentable;

        return $document->visibility !== 'confidential' && $parent !== null
            && method_exists($parent, 'scopeVisibleTo') && $this->access->canView($user, $parent);
    }

    private function store(Document $document, User $user, string $contents, string $name, string $mime, ?string $note = null): DocumentVersion
    {
        $version = (int) $document->versions()->max('version') + 1;
        $disk = config('filesystems.documents_disk');
        $path = 'documents/'.now()->format('Y/m').'/'.Str::uuid();
        Storage::disk($disk)->put($path, $contents);
        $record = $document->versions()->create([
            'version' => $version, 'disk' => $disk, 'path' => $path, 'original_name' => Str::limit(basename($name), 200, ''),
            'mime' => $mime, 'size' => strlen($contents), 'checksum' => hash('sha256', $contents), 'note' => $note, 'uploaded_by' => $user->id,
        ]);
        $document->update(['current_version' => $version]);
        AuditLog::record('uploaded', $document, [], ['version' => $version, 'file' => $record->original_name]);

        return $record;
    }
}
