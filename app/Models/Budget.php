<?php

namespace App\Models;

use App\Contracts\Approvable;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUnitScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Budget extends BaseModel implements Approvable
{
    use Auditable, HasUnitScope, SoftDeletes;

    protected $casts = ['proposed_amount' => 'float', 'approved_amount' => 'float', 'requested_amount' => 'float'];

    public function involving(Builder $q, User $user): void
    {
        $q->whereHas('program', fn ($p) => (new Program)->involving($p, $user));
    }

    public function auditLabel(): string
    {
        return 'Anggaran '.$this->program?->name;
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class)->withTrashed();
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(BudgetAllocation::class);
    }

    public function realizations(): HasMany
    {
        return $this->hasMany(BudgetRealization::class)->orderByDesc('spent_at');
    }

    public function workflowType(): string
    {
        return 'budget';
    }

    public function workflowAmount(): ?float
    {
        return $this->requested_amount;
    }

    public function workflowLabel(): string
    {
        return 'Perubahan anggaran '.$this->program?->name;
    }

    public function applyWorkflowOutcome(string $outcome, User $actor): void
    {
        $this->update(match ($outcome) {
            'submitted' => ['status' => 'change_pending'],
            'approved' => ['status' => 'approved', 'approved_amount' => $this->requested_amount, 'requested_amount' => null],
            default => ['status' => 'approved', 'requested_amount' => null],
        });
    }
}
