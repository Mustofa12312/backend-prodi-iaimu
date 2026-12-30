<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessRuleException;
use App\Models\Event;
use App\Models\Program;
use App\Rules\VisibleRecord;
use App\Services\Notifier;
use App\Services\WorkflowEngine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EventController extends CrudController
{
    protected string $model = Event::class;

    protected string $viewPermission = 'events.view';

    protected string $managePermission = 'events.manage';

    protected array $with = ['faculty:id,name', 'studyProgram:id,name', 'organizationalUnit:id,name', 'responsible:id,name', 'program:id,name', 'participants:id,name'];

    protected array $detailWith = ['documents.latestVersion'];

    protected array $search = ['title', 'location'];

    protected array $filters = ['faculty_id', 'study_program_id', 'status', 'program_id'];

    protected array $sorts = ['starts_at', 'title'];

    protected string $defaultSort = 'starts_at';

    public function __construct(private readonly Notifier $notifier) {}

    protected function filter(Builder $query, Request $request): void
    {
        $query->when($request->date('from'), fn ($q, $d) => $q->where('ends_at', '>=', $d))
            ->when($request->date('to'), fn ($q, $d) => $q->where('starts_at', '<=', $d->endOfDay()));
    }

    protected function rules(Request $request, ?Model $record): array
    {
        return [
            ...$this->unitRules(), 'program_id' => ['nullable', 'integer', new VisibleRecord(Program::class)],
            'title' => 'required|string|max:250', 'description' => 'nullable|string|max:5000', 'organizer' => 'nullable|string|max:200', 'location' => 'nullable|string|max:200',
            'starts_at' => 'required|date', 'ends_at' => 'required|date|after:starts_at', 'status' => 'in:scheduled,ongoing,completed,cancelled',
            'reminder_minutes' => 'integer|between:0,20160', 'responsible_id' => 'nullable|integer|exists:users,id,deleted_at,NULL',
            'participant_ids' => 'array|max:300', 'participant_ids.*' => 'integer|distinct|exists:users,id,deleted_at,NULL', 'ignore_conflicts' => 'boolean',
        ];
    }

    protected function attributes(array $data): array
    {
        return collect($data)->except(['participant_ids', 'ignore_conflicts'])->all();
    }

    protected function persist(Model $record, array $data, Request $request): void
    {
        /** @var Event $record */
        $participants = $data['participant_ids'] ?? $record->participants()->pluck('users.id')->all();
        if (! ($data['ignore_conflicts'] ?? false) && $record->status !== 'cancelled' && $conflicts = $this->conflicts($record, $participants)) {
            throw new BusinessRuleException('Jadwal berbenturan dengan agenda lain.', 409, ['conflicts' => $conflicts]);
        }
        $new = ! $record->exists;
        $rescheduled = ! $new && $record->isDirty(['starts_at', 'ends_at', 'location', 'status']);
        if ($rescheduled) {
            $record->reminded_at = null;
        }
        $record->created_by ??= $request->user()->id;
        $record->save();
        $record->participants()->sync($participants);
        if ($new || $rescheduled) {
            $this->notifier->send([...$participants, $record->responsible_id], 'schedule', $new ? 'Undangan kegiatan' : 'Perubahan jadwal kegiatan',
                "{$record->title} — {$record->starts_at->format('d/m/Y H:i')}".($record->location ? " di {$record->location}" : ''), '/agenda');
        }
    }

    public function respond(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['response' => 'required|in:accepted,declined']);
        $event = $this->find($id);
        abort_unless($event->participants()->whereKey($this->user()->id)->exists(), 403, 'Anda bukan peserta kegiatan ini.');
        $event->participants()->updateExistingPivot($this->user()->id, $data);

        return response()->json(['message' => 'Konfirmasi kehadiran tersimpan.']);
    }

    public function submit(int $id, WorkflowEngine $workflow): JsonResource
    {
        $this->requirePermission('events.manage');
        $event = $this->find($id);
        $this->requireManages($event);
        if (! in_array($event->approval_status, ['draft', 'revision'], true)) {
            throw new BusinessRuleException('Kegiatan ini sudah diajukan.');
        }
        $workflow->submit($event, $this->user());

        return new JsonResource($event->fresh($this->with));
    }

    /** Benturan = waktu beririsan dan lokasi sama atau ada peserta yang sama. */
    private function conflicts(Event $event, array $participants): array
    {
        $people = array_filter([...$participants, $event->responsible_id]);
        $visible = Event::query()->visibleTo($this->user())->select('id');

        return Event::query()->with('participants:id,name')->whereKeyNot($event->id ?? 0)->where('status', '!=', 'cancelled')
            ->where('institution_id', $event->institution_id)
            ->where('starts_at', '<', $event->ends_at)->where('ends_at', '>', $event->starts_at)
            ->where(fn ($q) => $q->when($event->location, fn ($w) => $w->orWhereRaw('LOWER(location) = ?', [mb_strtolower($event->location)]))
                ->orWhereIn('responsible_id', $people)->orWhereHas('participants', fn ($p) => $p->whereIn('users.id', $people)))
            ->selectRaw('events.*, (id IN ('.$visible->toRawSql().')) as is_visible')->limit(10)->get()
            ->map(fn ($e) => [
                // Judul agenda unit lain tidak dibuka, cukup informasi bentroknya.
                'title' => $e->is_visible ? $e->title : 'Agenda unit lain', 'starts_at' => $e->starts_at, 'ends_at' => $e->ends_at,
                'same_location' => $event->location && mb_strtolower((string) $e->location) === mb_strtolower($event->location),
                'participants' => $e->participants->whereIn('id', $people)->pluck('name')->values(),
            ])->all();
    }
}
