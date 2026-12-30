<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccreditationElement extends BaseModel
{
    use Auditable, SoftDeletes;

    public function criterion(): BelongsTo
    {
        return $this->belongsTo(AccreditationCriterion::class, 'accreditation_criterion_id')->withTrashed();
    }
}
