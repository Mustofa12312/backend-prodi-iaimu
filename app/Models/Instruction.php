<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUnitScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Instruction extends BaseModel
{
    use Auditable, HasUnitScope, SoftDeletes;

    protected $casts = ['due_date' => 'date:Y-m-d', 'closed_at' => 'datetime'];

    public function involving(Builder $q, User $user): void
    {
        $q->where('issued_by', $user->id)->orWhereHas('recipients', fn ($r) => $r->where('user_id', $user->id));
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by')->withTrashed();
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(InstructionRecipient::class)->orderBy('id');
    }

    public function dispositions(): HasMany
    {
        return $this->hasMany(Disposition::class)->orderBy('id');
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }
}
