<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUnitScope;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Evaluation extends BaseModel
{
    use Auditable, HasUnitScope, SoftDeletes;

    protected $casts = ['score' => 'float', 'score_components' => 'array'];

    public function evaluator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'evaluator_id')->withTrashed();
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class)->withTrashed();
    }

    public function findings(): HasMany
    {
        return $this->hasMany(EvaluationFinding::class);
    }

    public function recommendations(): MorphMany
    {
        return $this->morphMany(Recommendation::class, 'source');
    }
}
