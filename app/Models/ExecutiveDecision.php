<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUnitScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ExecutiveDecision extends BaseModel
{
    use Auditable, HasUnitScope, SoftDeletes;

    protected $casts = ['due_date' => 'date:Y-m-d'];

    public function involving(Builder $q, User $user): void
    {
        $q->where('decided_by', $user->id)->orWhere('responsible_id', $user->id);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by')->withTrashed();
    }

    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_id')->withTrashed();
    }

    public function instruction(): BelongsTo
    {
        return $this->belongsTo(Instruction::class);
    }
}
