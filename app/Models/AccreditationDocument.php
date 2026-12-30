<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUnitScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccreditationDocument extends BaseModel
{
    use Auditable, HasUnitScope, SoftDeletes;

    protected $casts = ['due_date' => 'date:Y-m-d', 'expires_at' => 'date:Y-m-d'];

    public function involving(Builder $q, User $user): void
    {
        $q->where('pic_id', $user->id);
    }

    public function auditLabel(): string
    {
        return "Dokumen akreditasi {$this->element?->code}";
    }

    public function element(): BelongsTo
    {
        return $this->belongsTo(AccreditationElement::class, 'accreditation_element_id')->withTrashed();
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function pic(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pic_id')->withTrashed();
    }

    public function verifications(): HasMany
    {
        return $this->hasMany(DocumentVerification::class)->latest('id');
    }
}
