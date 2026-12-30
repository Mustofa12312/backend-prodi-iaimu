<?php

namespace App\Models;

use App\Contracts\Approvable;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUnitScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class IndicatorTarget extends BaseModel implements Approvable
{
    use Auditable, HasUnitScope, SoftDeletes;

    protected $casts = ['target_value' => 'float', 'requested_value' => 'float'];

    protected $appends = ['achievement'];

    public function involving(Builder $q, User $user): void
    {
        $q->where('responsible_id', $user->id);
    }

    public function auditLabel(): string
    {
        return "Target {$this->indicator?->code} {$this->year}/{$this->semester}";
    }

    public function indicator(): BelongsTo
    {
        return $this->belongsTo(PerformanceIndicator::class, 'performance_indicator_id')->withTrashed();
    }

    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_id')->withTrashed();
    }

    public function realizations(): HasMany
    {
        return $this->hasMany(IndicatorRealization::class)->latest('measured_at')->latest('id');
    }

    /** Hanya realisasi tervalidasi yang dihitung sebagai capaian. */
    public function latestValidated(): HasOne
    {
        return $this->hasOne(IndicatorRealization::class)->ofMany(
            ['measured_at' => 'max', 'id' => 'max'],
            fn ($q) => $q->where('status', 'validated')
        );
    }

    public function getAchievementAttribute(): ?float
    {
        if (! $this->relationLoaded('indicator') || ! $this->relationLoaded('latestValidated')) {
            return null;
        }

        return PerformanceIndicator::achievement($this->indicator->direction, $this->target_value, $this->latestValidated?->value);
    }

    public function workflowType(): string
    {
        return 'target_change';
    }

    public function workflowAmount(): ?float
    {
        return null;
    }

    public function workflowLabel(): string
    {
        return "Perubahan target {$this->indicator->code}: {$this->target_value} → {$this->requested_value}";
    }

    public function applyWorkflowOutcome(string $outcome, User $actor): void
    {
        $this->update(match ($outcome) {
            'submitted' => ['status' => 'change_pending'],
            'approved' => ['status' => 'approved', 'target_value' => $this->requested_value, 'requested_value' => null],
            default => ['status' => 'approved', 'requested_value' => null],
        });
    }
}
