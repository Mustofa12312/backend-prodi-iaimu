<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessRuleException;
use App\Models\Document;
use App\Models\FollowUp;
use App\Models\User;
use App\Rules\VisibleRecord;
use App\Services\FollowUpService;
use App\Services\Notifier;
use App\Support\Roles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FollowUpController extends CrudController
{
    protected string $model = FollowUp::class;

    protected string $viewPermission = 'follow_ups.view';

    protected string $managePermission = 'follow_ups.manage';

    protected string $writeScope = 'covers';

    protected array $with = ['faculty:id,name', 'studyProgram:id,name', 'organizationalUnit:id,name', 'pic:id,name', 'creator:id,name'];

    protected array $detailWith = ['evidence.latestVersion', 'verifier:id,name', 'recommendation:id,description'];

    protected array $search = ['title'];

    protected array $filters = ['status', 'priority', 'faculty_id', 'study_program_id', 'pic_id', 'source_type_label'];

    protected array $sorts = ['due_date', 'title', 'created_at'];

    protected string $defaultSort = 'due_date';

    public function __construct(private readonly Notifier $notifier) {}

    protected function filter(Builder $query, Request $request): void
    {
        $query->when($request->boolean('open'), fn ($q) => $q->whereIn('status', FollowUp::OPEN))
            ->when($request->boolean('mine'), fn ($q) => $q->where('pic_id', $this->user()->id));
    }

    protected function rules(Request $request, ?Model $record): array
    {
        return [
            ...$this->unitRules(), 'title' => 'required|string|max:250', 'description' => 'nullable|string|max:5000',
            'source_type_label' => 'required|in:evaluation,audit,instruction,meeting,accreditation,policy,decision',
            'pic_id' => 'nullable|integer|exists:users,id,deleted_at,NULL', 'due_date' => 'required|date', 'priority' => 'required|in:low,medium,high,urgent',
        ];
    }

    protected function persist(Model $record, array $data, Request $request): void
    {
        /** @var FollowUp $record */
        if ($record->exists && $record->status === 'completed') {
            throw new BusinessRuleException('Tindak lanjut yang selesai tidak dapat diubah.');
        }
        $record->created_by ??= $this->user()->id;
        $assigned = $record->pic_id && $record->isDirty('pic_id');
        if ($assigned && in_array($record->status ?? 'new', ['new', 'assigned'], true)) {
            $record->status = 'assigned';
        }
        if ($record->status === 'late' && $record->due_date->gte(today())) {
            $record->status = $record->pic_id ? 'in_progress' : 'new';
        }
        $record->save();
        if ($assigned) {
            app(FollowUpService::class)->notifyPic($record);
        }
    }

    protected function beforeDelete(Model $record): void
    {
        if (! in_array($record->status, ['new', 'assigned'], true)) {
            throw new BusinessRuleException('Tindak lanjut yang sudah berjalan tidak dapat dihapus.');
        }
    }

    public function show(Request $request, int $id): JsonResource
    {
        $resource = parent::show($request, $id);
        $record = $resource->resource;
        $user = $this->user();
        $isPic = $record->pic_id === $user->id;

        return $resource->additional(['abilities' => [
            'manage' => $user->can('follow_ups.manage') && $this->access()->covers($user, $record) && $record->status !== 'completed',
            'start' => $isPic && in_array($record->status, ['assigned', 'returned'], true),
            'submit' => $isPic && in_array($record->status, FollowUp::WORKABLE, true),
            'verify' => $record->status === 'awaiting_verification' && $this->canVerify($record),
            'escalate' => $user->can('follow_ups.manage') && $this->access()->covers($user, $record) && in_array($record->status, FollowUp::OPEN, true),
        ]]);
    }

    public function start(Request $request, int $id): JsonResource
    {
        $record = $this->own($id, ['assigned', 'returned']);
        $record->update(['status' => 'in_progress']);

        return $this->show($request, $id);
    }

    public function submit(Request $request, int $id): JsonResource
    {
        $record = $this->own($id, FollowUp::WORKABLE);
        $data = $request->validate(['completion_note' => 'required|string|max:5000', 'evidence_document_id' => ['nullable', 'integer', new VisibleRecord(Document::class)]]);
        $record->update([...$data, 'status' => 'awaiting_verification']);
        $this->notifier->send([$record->created_by, $record->escalated_to], 'follow_up', 'Tindak lanjut menunggu verifikasi', $record->title, "/follow-ups/$id");

        return $this->show($request, $id);
    }

    public function verify(Request $request, int $id): JsonResource
    {
        $record = $this->find($id);
        abort_unless($this->canVerify($record), 403, 'Anda tidak berwenang memverifikasi tindak lanjut ini.');
        if ($record->status !== 'awaiting_verification') {
            throw new BusinessRuleException('Tindak lanjut belum diajukan untuk verifikasi.');
        }
        $data = $request->validate(['approved' => 'required|boolean', 'note' => 'required_if:approved,false|nullable|string|max:2000']);
        $record->update($data['approved']
            ? ['status' => 'completed', 'verified_by' => $this->user()->id, 'completed_at' => now()]
            : ['status' => 'returned', 'verified_by' => $this->user()->id]);
        if (filled($data['note'] ?? null)) {
            $record->audit('verified', [], ['note' => $data['note']]);
        }
        $this->notifier->send($record->pic_id, 'follow_up', $data['approved'] ? 'Tindak lanjut selesai' : 'Tindak lanjut dikembalikan', $record->title.(filled($data['note'] ?? null) ? ": {$data['note']}" : ''), "/follow-ups/$id");

        return $this->show($request, $id);
    }

    public function escalate(Request $request, int $id): JsonResource
    {
        $this->requirePermission('follow_ups.manage');
        $record = $this->find($id);
        $this->requireCovers($record);
        $data = $request->validate(['note' => 'required|string|max:1000']);
        $rank = Roles::rank($this->user());
        $target = User::with(['roles.permissions', 'assignments'])->where('is_active', true)->get()
            ->filter(fn ($u) => Roles::rank($u) > $rank && $this->access()->covers($u, $record))->sortBy(fn ($u) => Roles::rank($u))->first();
        if (! $target) {
            throw new BusinessRuleException('Tidak ada atasan yang dapat menerima eskalasi.');
        }
        $record->update(['escalated_at' => now(), 'escalated_to' => $target->id, 'priority' => 'urgent']);
        $record->audit('escalated', [], ['to' => $target->name, 'note' => $data['note']]);
        $this->notifier->send($target, 'follow_up', 'Eskalasi tindak lanjut', "{$record->title}: {$data['note']}", "/follow-ups/$id");

        return $this->show($request, $id);
    }

    private function own(int $id, array $statuses): FollowUp
    {
        $record = $this->find($id);
        abort_unless($record->pic_id === $this->user()->id, 403, 'Hanya PIC yang dapat memproses tindak lanjut ini.');
        if (! in_array($record->status, $statuses, true)) {
            throw new BusinessRuleException('Status tindak lanjut tidak memungkinkan tindakan ini.');
        }

        return $record;
    }

    /** PIC tidak boleh memverifikasi pekerjaannya sendiri. */
    private function canVerify(FollowUp $record): bool
    {
        $user = $this->user();

        return $record->pic_id !== $user->id && $user->can('follow_ups.verify')
            && ($record->created_by === $user->id || $this->access()->covers($user, $record));
    }
}
