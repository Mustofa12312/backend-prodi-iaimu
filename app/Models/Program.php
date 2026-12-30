<?php

namespace App\Models;

use App\Contracts\Approvable;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUnitScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Program extends BaseModel implements Approvable
{
    use Auditable, HasUnitScope, SoftDeletes;

    /** Status program resmi (sudah melewati persetujuan). */
    public const OFFICIAL = ['approved', 'not_started', 'in_progress', 'completed', 'late'];

    public const EDITABLE = ['draft', 'revision'];

    protected $casts = [
        'start_date' => 'date:Y-m-d', 'end_date' => 'date:Y-m-d', 'completed_at' => 'date:Y-m-d',
        'progress' => 'float', 'is_strategic' => 'boolean', 'is_template' => 'boolean',
    ];

    public function scopeOfficial(Builder $q): void
    {
        $q->where('is_template', false)->whereIn($this->qualifyColumn('status'), self::OFFICIAL);
    }

    public function involving(Builder $q, User $user): void
    {
        $q->where('responsible_id', $user->id)
            ->orWhereHas('pics', fn ($p) => $p->whereKey($user->id))
            ->orWhereHas('tasks', fn ($t) => $t->where('assignee_id', $user->id));
    }

    public function isOfficial(): bool
    {
        return in_array($this->status, self::OFFICIAL, true);
    }

    /** Turunkan status pelaksanaan dari progres dan tanggal. */
    public function executionStatus(): string
    {
        return match (true) {
            $this->progress >= 100 => 'completed',
            $this->end_date->lt(today()) => 'late',
            $this->progress > 0 => 'in_progress',
            $this->start_date->gt(today()) => 'approved',
            default => 'not_started',
        };
    }

    public function syncExecution(): void
    {
        if (! $this->isOfficial()) {
            return;
        }
        $this->status = $this->executionStatus();
        $this->completed_at = $this->status === 'completed' ? ($this->completed_at ?? today()) : null;
        $this->save();
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ProgramCategory::class, 'program_category_id')->withTrashed();
    }

    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_id')->withTrashed();
    }

    public function pics(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'program_pics');
    }

    public function goals(): BelongsToMany
    {
        return $this->belongsToMany(StrategicGoal::class, 'program_strategic_goal');
    }

    public function targets(): HasMany
    {
        return $this->hasMany(ProgramTarget::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(ProgramTask::class)->orderBy('due_date');
    }

    public function progressLogs(): HasMany
    {
        return $this->hasMany(ProgramProgressLog::class)->latest('id');
    }

    public function budget(): HasOne
    {
        return $this->hasOne(Budget::class);
    }

    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }

    public function workflowType(): string
    {
        return 'program';
    }

    public function workflowAmount(): ?float
    {
        return (float) $this->budget?->proposed_amount;
    }

    public function workflowLabel(): string
    {
        return "{$this->code} — {$this->name}";
    }

    public function applyWorkflowOutcome(string $outcome, User $actor): void
    {
        $this->status = match ($outcome) {
            'submitted' => 'pending',
            'revision' => 'revision',
            'rejected' => 'cancelled',
            'approved' => $this->executionStatus(),
        };
        $this->save();
        $this->budget?->update(match ($outcome) {
            'approved' => ['status' => 'approved', 'approved_amount' => $this->budget->proposed_amount],
            default => ['status' => $outcome === 'submitted' ? 'pending' : $outcome],
        });
    }
}
