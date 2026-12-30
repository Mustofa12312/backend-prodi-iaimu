<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class StudyProgram extends BaseModel
{
    use Auditable, SoftDeletes;

    protected $casts = ['is_active' => 'boolean', 'accreditation_expires_at' => 'date:Y-m-d'];

    public function faculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class)->withTrashed();
    }
}
