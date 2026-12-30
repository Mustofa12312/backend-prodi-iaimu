<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class AuditFinding extends BaseModel
{
    use Auditable;

    public function auditLabel(): string
    {
        return 'Temuan: '.$this->description;
    }

    // Bukan `audit()`: nama itu dipakai trait Auditable untuk mencatat log.
    public function parentAudit(): BelongsTo
    {
        return $this->belongsTo(Audit::class, 'audit_id');
    }

    public function followUps(): MorphMany
    {
        return $this->morphMany(FollowUp::class, 'source');
    }
}
