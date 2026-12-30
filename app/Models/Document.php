<?php

namespace App\Models;

use App\Contracts\Approvable;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUnitScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Document extends BaseModel implements Approvable
{
    use Auditable, HasUnitScope, SoftDeletes;

    protected $casts = ['tags' => 'array', 'expires_at' => 'date:Y-m-d'];

    public function versions(): HasMany
    {
        return $this->hasMany(DocumentVersion::class)->orderByDesc('version');
    }

    public function latestVersion(): HasOne
    {
        return $this->hasOne(DocumentVersion::class)->latestOfMany('version');
    }

    public function documentable(): MorphTo
    {
        return $this->morphTo();
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(DocumentCategory::class, 'document_category_id')->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function involving(Builder $q, User $user): void
    {
        $q->where('created_by', $user->id)->orWhere('visibility', 'institution');
    }

    public function workflowType(): string
    {
        return 'document';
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
        $this->update(['status' => $outcome === 'submitted' ? 'pending' : $outcome]);
    }
}
