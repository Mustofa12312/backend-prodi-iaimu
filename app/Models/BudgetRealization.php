<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class BudgetRealization extends BaseModel
{
    use Auditable, SoftDeletes;

    protected $casts = ['amount' => 'float', 'spent_at' => 'date:Y-m-d'];

    public function auditLabel(): string
    {
        return 'Realisasi: '.$this->description;
    }

    public function budget(): BelongsTo
    {
        return $this->belongsTo(Budget::class);
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by')->withTrashed();
    }
}
