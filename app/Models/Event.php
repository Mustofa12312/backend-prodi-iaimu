<?php

namespace App\Models;

use App\Contracts\Approvable;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUnitScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Event extends BaseModel implements Approvable
{
    use Auditable, HasUnitScope, SoftDeletes;

    protected $casts = ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'reminded_at' => 'datetime'];

    public function involving(Builder $q, User $user): void
    {
        $q->where('responsible_id', $user->id)->orWhere('created_by', $user->id)
            ->orWhereHas('participants', fn ($p) => $p->whereKey($user->id));
    }

    public function participants(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'event_participants')->withPivot('response');
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_id')->withTrashed();
    }

    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }

    public function workflowType(): string
    {
        return 'event';
    }

    public function workflowAmount(): ?float
    {
        return null;
    }

    public function workflowLabel(): string
    {
        return $this->title;
    }

    public function applyWorkflowOutcome(string $outcome, User $actor): void
    {
        $this->update(['approval_status' => $outcome === 'submitted' ? 'pending' : $outcome]);
    }
}
