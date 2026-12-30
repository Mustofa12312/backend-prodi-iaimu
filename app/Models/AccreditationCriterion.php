<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccreditationCriterion extends BaseModel
{
    use Auditable, SoftDeletes;

    protected $table = 'accreditation_criteria';

    public function scheme(): BelongsTo
    {
        return $this->belongsTo(AccreditationScheme::class, 'accreditation_scheme_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function elements(): HasMany
    {
        return $this->hasMany(AccreditationElement::class)->orderBy('id');
    }
}
