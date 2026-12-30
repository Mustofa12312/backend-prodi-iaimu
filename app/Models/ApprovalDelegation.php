<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApprovalDelegation extends BaseModel
{
    use Auditable;

    protected $casts = ['starts_at' => 'date:Y-m-d', 'ends_at' => 'date:Y-m-d'];

    public function scopeActive(Builder $q): void
    {
        $q->whereDate('starts_at', '<=', today())->whereDate('ends_at', '>=', today());
    }

    public function from(): BelongsTo
    {
        return $this->belongsTo(User::class, 'from_user_id')->withTrashed();
    }

    public function to(): BelongsTo
    {
        return $this->belongsTo(User::class, 'to_user_id')->withTrashed();
    }
}
