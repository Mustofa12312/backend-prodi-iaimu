<?php

namespace App\Models;

use App\Contracts\Approvable;
use App\Jobs\ArchiveReport;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUnitScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Report extends BaseModel implements Approvable
{
    use Auditable, HasUnitScope, SoftDeletes;

    protected $casts = ['snapshot' => 'array', 'generated_at' => 'datetime', 'submitted_at' => 'datetime', 'approved_at' => 'datetime'];

    public function involving(Builder $q, User $user): void
    {
        $q->where('created_by', $user->id);
    }

    public function isEditable(): bool
    {
        return in_array($this->status, ['draft', 'revision'], true);
    }

    public function sections(): HasMany
    {
        return $this->hasMany(ReportSection::class)->orderBy('position');
    }

    public function archive(): HasOne
    {
        return $this->hasOne(ReportArchive::class)->latestOfMany();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by')->withTrashed();
    }

    public function workflowType(): string
    {
        return 'report';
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
        $this->update(match ($outcome) {
            'submitted' => ['status' => 'pending', 'submitted_at' => now()],
            'approved' => ['status' => 'approved', 'approved_at' => now(), 'approved_by' => $actor->id],
            default => ['status' => $outcome],
        });
        if ($outcome === 'approved') {
            ArchiveReport::dispatch($this->id)->afterCommit();
        }
    }
}
