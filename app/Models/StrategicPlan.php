<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class StrategicPlan extends BaseModel
{
    use Auditable, SoftDeletes;

    protected $casts = ['missions' => 'array', 'is_active' => 'boolean'];

    public function goals(): HasMany
    {
        return $this->hasMany(StrategicGoal::class)->orderBy('code');
    }
}
