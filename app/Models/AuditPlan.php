<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AuditPlan extends BaseModel
{
    use Auditable, SoftDeletes;

    protected $casts = ['standards' => 'array', 'starts_at' => 'date:Y-m-d', 'ends_at' => 'date:Y-m-d'];

    public function audits(): HasMany
    {
        return $this->hasMany(Audit::class);
    }
}
