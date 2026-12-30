<?php

namespace App\Models;

use App\Models\Concerns\HasUnitScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class WorkflowInstance extends BaseModel
{
    use HasUnitScope;

    protected $casts = ['amount' => 'float', 'finished_at' => 'datetime'];

    public function involving(Builder $q, User $user): void
    {
        $q->where('submitted_by', $user->id);
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(Approval::class)->orderBy('position');
    }

    public function actions(): HasMany
    {
        return $this->hasMany(WorkflowAction::class)->orderBy('id');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by')->withTrashed();
    }

    public function workflow(): BelongsTo
    {
        return $this->belongsTo(Workflow::class)->withTrashed();
    }
}
