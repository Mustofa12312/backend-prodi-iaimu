<?php

namespace App\Services;

use App\Contracts\Approvable;
use App\Exceptions\BusinessRuleException;
use App\Models\Approval;
use App\Models\ApprovalDelegation;
use App\Models\AuditLog;
use App\Models\BaseModel;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowInstance;
use App\Support\Roles;
use App\Support\UnitAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class WorkflowEngine
{
    public function __construct(private readonly Notifier $notifier) {}

    public function submit(Approvable&BaseModel $subject, User $user, ?string $note = null): WorkflowInstance
    {
        return DB::transaction(function () use ($subject, $user, $note) {
            $subject->newQuery()->whereKey($subject->getKey())->lockForUpdate()->first();
            if ($this->pendingInstance($subject)) {
                throw new BusinessRuleException('Pengajuan ini masih menunggu persetujuan.');
            }

            $workflow = $this->resolve($subject);
            $rank = Roles::rank($user);
            // Jenjang yang setara/di bawah pengaju dilewati: dekan tidak menyetujui pengajuannya sendiri.
            $steps = $workflow->steps->filter(fn ($s) => Roles::rankOf($s->role_name) === 0 || Roles::rankOf($s->role_name) > $rank)
                ->map(fn ($s) => ['name' => $s->name, 'role_name' => $s->role_name])->values();

            if ($steps->isEmpty() && $rank < Roles::rankOf(Roles::REKTOR)) {
                $steps->push(['name' => 'Persetujuan Rektor', 'role_name' => Roles::REKTOR]);
            }

            $instance = new WorkflowInstance([
                'workflow_id' => $workflow->id,
                'subject_type' => $subject->getMorphClass(),
                'subject_id' => $subject->getKey(),
                'subject_label' => mb_strimwidth($subject->workflowLabel(), 0, 250, '…'),
                'amount' => $subject->workflowAmount(),
                'submitted_by' => $user->id,
                ...$subject->only(['institution_id', 'faculty_id', 'study_program_id', 'organizational_unit_id', 'field_id']),
            ]);
            $instance->save();
            foreach ($steps as $i => $step) {
                $instance->approvals()->create([...$step, 'position' => $i + 1, 'status' => $i === 0 ? 'pending' : 'waiting']);
            }
            $instance->actions()->create(['user_id' => $user->id, 'action' => 'submitted', 'note' => $note]);
            $subject->applyWorkflowOutcome('submitted', $user);
            AuditLog::record('submitted', $subject);

            if ($steps->isEmpty()) {
                $this->finish($instance, $subject, 'approved', $user, 'Diterbitkan langsung oleh Rektor.');

                return $instance;
            }
            foreach ($instance->approvals()->get() as $approval) {
                if ($this->principals($approval->setRelation('instance', $instance))->isEmpty()) {
                    throw new BusinessRuleException("Belum ada pejabat yang berwenang pada langkah \"{$approval->name}\" untuk unit/bidang ini. Hubungi Super Admin.");
                }
            }
            $this->notifyApprovers($instance);

            return $instance;
        });
    }

    public function act(WorkflowInstance $instance, User $user, string $action, ?string $note = null): WorkflowInstance
    {
        return DB::transaction(function () use ($instance, $user, $action, $note) {
            $instance = WorkflowInstance::whereKey($instance->id)->lockForUpdate()->firstOrFail();
            $approval = $instance->approvals()->where('status', 'pending')->first();
            if ($instance->status !== 'pending' || ! $approval) {
                throw new BusinessRuleException('Pengajuan ini sudah selesai diproses.', 409);
            }
            $approval->setRelation('instance', $instance);
            $principal = $this->principalFor($approval, $user);
            if (! $principal) {
                throw new BusinessRuleException('Anda tidak berwenang memproses langkah persetujuan ini.', 403);
            }

            $approval->update([
                'status' => $action, 'acted_by' => $user->id, 'note' => $note, 'acted_at' => now(),
                'on_behalf_of' => $principal->is($user) ? null : $principal->id,
            ]);
            $instance->actions()->create(['user_id' => $user->id, 'action' => $action, 'note' => $note]);
            /** @var Approvable&BaseModel $subject */
            $subject = $instance->subject;

            $next = $action === 'approved'
                ? $instance->approvals()->where('status', 'waiting')->orderBy('position')->first() : null;
            if ($next) {
                $next->update(['status' => 'pending']);
                $instance->update(['current_position' => $next->position]);
                AuditLog::record('approved', $subject, [], ['step' => $approval->name, 'note' => $note]);
                $this->notifyApprovers($instance);
            } else {
                $this->finish($instance, $subject, $action, $user, $note);
            }

            return $instance;
        });
    }

    public function pendingInstance(BaseModel $subject): ?WorkflowInstance
    {
        return WorkflowInstance::query()->where('subject_type', $subject->getMorphClass())
            ->where('subject_id', $subject->getKey())->where('status', 'pending')->first();
    }

    public function history(BaseModel $subject): Collection
    {
        return WorkflowInstance::query()->with(['approvals.actor:id,name', 'approvals.principal:id,name', 'actions.user:id,name', 'submitter:id,name'])
            ->where('subject_type', $subject->getMorphClass())->where('subject_id', $subject->getKey())->latest('id')->get();
    }

    /** Pengajuan yang menunggu keputusan pengguna, termasuk atas dasar delegasi. */
    public function inbox(User $user): Builder
    {
        $principals = $this->actingFor($user);

        return WorkflowInstance::query()->where('status', 'pending')->where('submitted_by', '!=', $user->id)
            ->where(function (Builder $q) use ($principals) {
                $q->whereRaw('1 = 0');
                foreach ($principals as $principal) {
                    $q->orWhere(fn (Builder $w) => $w->visibleTo($principal, false)
                        ->where('submitted_by', '!=', $principal->id)
                        ->whereHas('approvals', fn ($a) => $a->where('status', 'pending')->whereIn('role_name', $principal->roles->pluck('name'))));
                }
            });
    }

    /** Pejabat yang berwenang atas suatu langkah. */
    public function principals(Approval $approval): Collection
    {
        $instance = $approval->instance;

        return User::query()->with(['roles.permissions', 'assignments'])->where('is_active', true)
            ->whereKeyNot($instance->submitted_by)
            ->whereHas('roles', fn ($r) => $r->where('name', $approval->role_name))->get()
            ->filter(fn (User $u) => app(UnitAccess::class)->covers($u, $instance))->values();
    }

    private function principalFor(Approval $approval, User $user): ?User
    {
        if ($approval->instance->submitted_by === $user->id) {
            return null;
        }
        $allowed = $this->principals($approval)->keyBy('id');

        return $this->actingFor($user)->first(fn (User $p) => $allowed->has($p->id));
    }

    /** @return Collection<int, User> pengguna sendiri + pemberi delegasi aktif */
    private function actingFor(User $user): Collection
    {
        $delegators = ApprovalDelegation::active()->where('to_user_id', $user->id)->pluck('from_user_id');

        return collect([$user->loadMissing('roles')])
            ->merge(User::with('roles')->where('is_active', true)->whereIn('id', $delegators)->get());
    }

    private function resolve(Approvable&BaseModel $subject): Workflow
    {
        $amount = $subject->workflowAmount() ?? 0;
        $workflow = Workflow::query()->with('steps')->where('is_active', true)->where('subject_type', $subject->workflowType())
            ->where(fn ($q) => $q->whereNull('faculty_id')->orWhere('faculty_id', $subject->getAttribute('faculty_id')))
            ->where(fn ($q) => $q->whereNull('min_amount')->orWhere('min_amount', '<=', $amount))
            ->where(fn ($q) => $q->whereNull('max_amount')->orWhere('max_amount', '>=', $amount))
            ->orderByRaw('CASE WHEN faculty_id IS NULL THEN 1 ELSE 0 END')->orderByDesc('priority')->orderBy('id')->first();

        return $workflow ?? throw new BusinessRuleException('Belum ada alur persetujuan aktif untuk jenis pengajuan ini.');
    }

    private function finish(WorkflowInstance $instance, Approvable&BaseModel $subject, string $outcome, User $actor, ?string $note): void
    {
        $instance->approvals()->where('status', 'waiting')->update(['status' => 'skipped']);
        $instance->update(['status' => $outcome, 'finished_at' => now()]);
        $subject->applyWorkflowOutcome($outcome, $actor);
        AuditLog::record($outcome, $subject, [], array_filter(['note' => $note]));

        $label = ['approved' => 'disetujui', 'rejected' => 'ditolak', 'revision' => 'dikembalikan untuk revisi'][$outcome];
        $this->notifier->send($instance->submitted_by, 'approval', 'Pengajuan '.$label,
            $instance->subject_label.' '.$label.($note ? ": {$note}" : '.'), $this->url($instance));
    }

    private function notifyApprovers(WorkflowInstance $instance): void
    {
        $approval = $instance->approvals()->where('status', 'pending')->first();
        $ids = $this->principals($approval->setRelation('instance', $instance))->pluck('id');
        $delegates = ApprovalDelegation::active()->whereIn('from_user_id', $ids)->pluck('to_user_id');
        $this->notifier->send($ids->merge($delegates), 'approval', 'Pengajuan baru menunggu persetujuan',
            $instance->subject_label.' membutuhkan keputusan Anda.', '/approvals');
    }

    private function url(WorkflowInstance $instance): string
    {
        return match ($instance->subject_type) {
            'program' => "/programs/{$instance->subject_id}",
            'report' => "/reports/{$instance->subject_id}",
            'budget' => '/budgets', 'event' => '/agenda', 'document' => '/documents',
            'indicator_target' => '/indicators', default => '/approvals',
        };
    }
}
