<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IndicatorRealization extends BaseModel
{
    use Auditable;

    protected $casts = ['value' => 'float', 'measured_at' => 'date:Y-m-d', 'validated_at' => 'datetime'];

    public function target(): BelongsTo
    {
        return $this->belongsTo(IndicatorTarget::class, 'indicator_target_id');
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by')->withTrashed();
    }

    public function validator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by')->withTrashed();
    }
}
