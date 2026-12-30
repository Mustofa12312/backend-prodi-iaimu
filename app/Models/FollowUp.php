<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUnitScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class FollowUp extends BaseModel
{
    use Auditable, HasUnitScope, SoftDeletes;

    public const OPEN = ['new', 'assigned', 'in_progress', 'returned', 'late', 'awaiting_verification'];

    public const WORKABLE = ['assigned', 'in_progress', 'returned', 'late'];

    protected $casts = ['due_date' => 'date:Y-m-d', 'completed_at' => 'datetime', 'escalated_at' => 'datetime'];

    public function involving(Builder $q, User $user): void
    {
        $q->where('pic_id', $user->id)->orWhere('created_by', $user->id)->orWhere('escalated_to', $user->id);
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function pic(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pic_id')->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by')->withTrashed();
    }

    public function recommendation(): BelongsTo
    {
        return $this->belongsTo(Recommendation::class);
    }

    public function evidence(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'evidence_document_id');
    }
}
