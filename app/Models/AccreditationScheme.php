<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccreditationScheme extends BaseModel
{
    use Auditable, SoftDeletes;

    protected $casts = ['is_active' => 'boolean'];

    public function criteria(): HasMany
    {
        return $this->hasMany(AccreditationCriterion::class)->orderBy('id');
    }
}
