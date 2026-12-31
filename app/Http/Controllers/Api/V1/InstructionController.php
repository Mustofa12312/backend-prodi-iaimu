<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessRuleException;
use App\Models\Document;
use App\Models\Instruction;
use App\Models\InstructionRecipient;
use App\Models\User;
use App\Rules\VisibleRecord;
use App\Services\Notifier;
use App\Services\ReportExporter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class InstructionController extends CrudController
{
    protected string $model = Instruction::class;

    protected string $viewPermission = 'instructions.view';

    protected string $managePermission = 'instructions.create';

    protected array $with = ['issuer:id,name', 'recipients.user:id,name'];

    protected array $detailWith = ['document.latestVersion', 'dispositions.from:id,name', 'recipients.disposition', 'recipients.evidence.latestVersion'];

    protected array $search = ['title', 'number'];

    protected array $filters = ['status', 'priority'];

    protected array $sorts = ['due_date', 'created_at'];

    public function __construct(private readonly Notifier $notifier) {}

    protected function filter(Builder $query, Request $request): void
    {
        $id = $this->user()->id;
        $query->when($request->query('box') === 'received', fn ($q) => $q->whereHas('recipients', fn ($r) => $r->where('user_id', $id)))
            ->when($request->query('box') === 'sent', fn ($q) => $q->where('issued_by', $id));
    }

    protected function rules(Request $request, ?Model $record): array
    {
        return [
            'title' => 'required|string|max:250', 'body' => 'required|string|max:10000', 'priority' => 'required|in:low,medium,high,urgent', 'due_date' => 'required|date|after_or_equal:today',
            'document_id' => ['nullable', 'integer', new VisibleRecord(Document::class)],
            'recipient_ids' => ($record ? 'prohibited' : 'required').'|array|min:1|max:100', 'recipient_ids.*' => 'integer|distinct',
        ];
    }

    protected function attributes(array $data): array
    {
        return collect($data)->except('recipient_ids')->all();
    }

    /** Kewenangan instruksi ditentukan oleh penerima, bukan unit dokumen. */
    protected function authorizeWrite(Model $record): void
    {
        abort_if($record->exists && $record->issued_by !== $this->user()->id, 403, 'Hanya pemberi instruksi yang dapat mengubahnya.');
    }

    protected function persist(Model $record, array $data, Request $request): void
    {
        if ($record->exists) {
            $this->ensureOpen($record);
            $record->save();

            return;
        }
        $record->issued_by = $this->user()->id;
        $record->number = sprintf('INS/%s/%s', now()->format('Y/m'), strtoupper(bin2hex(random_bytes(3))));
        $record->save();
        // Lampiran instruksi ikut terbaca oleh penerima.
        Document::whereKey($record->document_id)->whereNull('documentable_id')->where('created_by', $this->user()->id)
            ->first()?->update(['documentable_type' => 'instruction', 'documentable_id' => $record->id]);
        $this->addRecipients($record, $data['recipient_ids']);
    }

    protected function beforeDelete(Model $record): void
    {
        if ($record->status !== 'open') {
            throw new BusinessRuleException('Instruksi yang sudah direspons tidak dapat dihapus.');
        }
    }

    public function show(Request $request, int $id): JsonResource
    {
        $resource = parent::show($request, $id);
        $mine = $resource->resource->recipients->firstWhere('user_id', $this->user()->id);
        $open = $resource->resource->status !== 'closed';

        return $resource->additional(['abilities' => [
            'respond' => $open && $mine?->status === 'sent', 'complete' => $open && in_array($mine?->status, ['sent', 'accepted', 'returned'], true),
            'forward' => $open && $mine && $this->user()->can('instructions.forward'),
            'verify' => $open && $resource->resource->issued_by === $this->user()->id,
        ]]);
    }

    public function respond(Request $request, int $id): JsonResource
    {
        [$instruction, $recipient] = $this->mine($id, ['sent']);
        $data = $request->validate(['response' => 'required|string|max:3000']);
        DB::transaction(function () use ($instruction, $recipient, $data) {
            $recipient->update([...$data, 'status' => 'accepted', 'responded_at' => now()]);
            $this->sync($instruction);
        });
        $this->notifier->send($instruction->issued_by, 'instruction', 'Instruksi direspons', "{$this->user()->name}: {$instruction->title}", "/instructions/$id");

        return $this->show($request, $id);
    }

    public function complete(Request $request, int $id): JsonResource
    {
        [$instruction, $recipient] = $this->mine($id, ['sent', 'accepted', 'returned']);
        $data = $request->validate(['result' => 'required|string|max:5000', 'evidence_document_id' => ['nullable', 'integer', new VisibleRecord(Document::class)]]);
        DB::transaction(function () use ($instruction, $recipient, $data) {
            $recipient->update([...$data, 'status' => 'reported', 'completed_at' => now()]);
            Document::whereKey($data['evidence_document_id'] ?? 0)->whereNull('documentable_id')->where('created_by', $this->user()->id)
                ->first()?->update(['documentable_type' => 'instruction', 'documentable_id' => $instruction->id]);
            $this->sync($instruction);
        });
        $this->notifier->send($instruction->issued_by, 'instruction', 'Hasil instruksi dilaporkan', "{$this->user()->name}: {$instruction->title}", "/instructions/$id");

        return $this->show($request, $id);
    }

    public function verify(Request $request, int $id): JsonResource
    {
        $instruction = $this->find($id);
        abort_unless($instruction->issued_by === $this->user()->id, 403, 'Hanya pemberi instruksi yang dapat memverifikasi.');
        $this->ensureOpen($instruction);
        $data = $request->validate(['recipient_id' => 'required|integer', 'approved' => 'required|boolean', 'note' => 'required_if:approved,false|nullable|string|max:2000']);
        $recipient = $instruction->recipients()->findOrFail($data['recipient_id']);
        if ($recipient->status !== 'reported') {
            throw new BusinessRuleException('Penerima belum melaporkan hasil.');
        }
        DB::transaction(function () use ($instruction, $recipient, $data) {
            $recipient->update(['status' => $data['approved'] ? 'verified' : 'returned', 'verification_note' => $data['note'] ?? null]);
            $this->sync($instruction);
        });
        $this->notifier->send($recipient->user_id, 'instruction', $data['approved'] ? 'Hasil instruksi diterima' : 'Hasil instruksi dikembalikan', $instruction->title.(filled($data['note'] ?? null) ? ": {$data['note']}" : ''), "/instructions/$id");

        return $this->show($request, $id);
    }

    /** Disposisi: penerima meneruskan instruksi kepada unit di bawahnya. */
    public function forward(Request $request, int $id): JsonResource
    {
        $this->requirePermission('instructions.forward');
        [$instruction] = $this->mine($id, ['sent', 'accepted', 'returned', 'reported']);
        $data = $request->validate(['note' => 'required|string|max:3000', 'recipient_ids' => 'required|array|min:1|max:100', 'recipient_ids.*' => 'integer|distinct']);
        DB::transaction(function () use ($instruction, $data) {
            $disposition = $instruction->dispositions()->create(['from_user_id' => $this->user()->id, 'note' => $data['note']]);
            $this->addRecipients($instruction, $data['recipient_ids'], $disposition->id);
            $this->sync($instruction);
        });

        return $this->show($request, $id);
    }

    private function addRecipients(Instruction $instruction, array $ids, ?int $dispositionId = null): void
    {
        $users = User::with(['roles', 'assignments'])->whereIn('id', $ids)->get();
        if ($users->count() !== count($ids) || $users->contains(fn ($u) => ! $this->access()->canDirect($this->user(), $u))) {
            throw new BusinessRuleException('Sebagian penerima berada di luar garis koordinasi Anda.');
        }
        $existing = $instruction->recipients()->pluck('user_id');
        $new = $users->whereNotIn('id', $existing);
        foreach ($new as $user) {
            $instruction->recipients()->create(['user_id' => $user->id, 'disposition_id' => $dispositionId]);
        }
        $this->notifier->send($new, 'instruction', $dispositionId ? 'Disposisi baru' : 'Instruksi baru', "{$instruction->title} — tenggat {$instruction->due_date->format('d/m/Y')}.", "/instructions/{$instruction->id}");
    }

    public function export(int $id, ReportExporter $exporter): Response
    {
        $this->requirePermission('instructions.view');
        $instruction = $this->find($id);

        return response($exporter->instructionPdf($instruction), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"instruksi-{$instruction->id}.pdf\"",
        ]);
    }

    /** @return array{Instruction, InstructionRecipient} */
    private function mine(int $id, array $statuses): array
    {
        $instruction = $this->find($id);
        $this->ensureOpen($instruction);
        $recipient = $instruction->recipients()->where('user_id', $this->user()->id)->first();
        abort_unless($recipient, 403, 'Anda bukan penerima instruksi ini.');
        if (! in_array($recipient->status, $statuses, true)) {
            throw new BusinessRuleException('Instruksi ini sudah Anda proses.');
        }

        return [$instruction, $recipient];
    }

    private function sync(Instruction $instruction): void
    {
        $statuses = $instruction->recipients()->pluck('status');
        $status = match (true) {
            $statuses->every(fn ($s) => $s === 'verified') => 'closed',
            $statuses->every(fn ($s) => in_array($s, ['reported', 'verified'], true)) => 'reported',
            $statuses->every(fn ($s) => $s === 'sent') => 'open',
            default => 'in_progress',
        };
        $instruction->update(['status' => $status, 'closed_at' => $status === 'closed' ? now() : null]);
    }

    private function ensureOpen(Instruction $instruction): void
    {
        if ($instruction->status === 'closed') {
            throw new BusinessRuleException('Instruksi sudah ditutup.');
        }
    }
}
