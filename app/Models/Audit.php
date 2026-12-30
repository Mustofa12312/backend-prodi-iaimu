<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUnitScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Audit extends BaseModel
{
    use Auditable, HasUnitScope, SoftDeletes;

    /** Siklus: Perencanaan → … → Penutupan. */
    public const STAGES = ['planning', 'execution', 'findings', 'recommendation', 'follow_up', 'verification', 'closed'];

    protected $casts = ['instruments' => 'array', 'scheduled_at' => 'date:Y-m-d'];

    public function involving(Builder $q, User $user): void
    {
        $q->where('lead_auditor_id', $user->id)->orWhereHas('auditors', fn ($a) => $a->whereKey($user->id));
    }

    public function isAuditor(User $user): bool
    {
        return $this->lead_auditor_id === $user->id || $this->auditors()->whereKey($user->id)->exists();
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(AuditPlan::class, 'audit_plan_id')->withTrashed();
    }

    public function leadAuditor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lead_auditor_id')->withTrashed();
    }

    public function auditors(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'audit_auditors');
    }

    public function findings(): HasMany
    {
        return $this->hasMany(AuditFinding::class);
    }
}
