<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Institution extends BaseModel
{
    use Auditable, SoftDeletes;

    public function faculties(): HasMany
    {
        return $this->hasMany(Faculty::class);
    }
}
