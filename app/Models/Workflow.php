<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Workflow extends BaseModel
{
    use Auditable, SoftDeletes;

    public const SUBJECTS = ['program', 'budget', 'report', 'document', 'event', 'target_change'];

    protected $casts = ['is_active' => 'boolean', 'min_amount' => 'float', 'max_amount' => 'float'];

    public function steps(): HasMany
    {
        return $this->hasMany(WorkflowStep::class)->orderBy('position');
    }

    public function faculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class)->withTrashed();
    }
}
