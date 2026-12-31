<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserUnitAssignment extends BaseModel
{
    use Auditable;

    protected $casts = ['starts_at' => 'date:Y-m-d', 'ends_at' => 'date:Y-m-d'];

    public function auditLabel(): string
    {
        $unit = $this->studyProgram?->name ?? $this->faculty?->name ?? $this->organizationalUnit?->name ?? $this->field?->name ?? 'Institusi';

        return ($this->user?->name ?? 'Pengguna').' — '.$unit;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function faculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class)->withTrashed();
    }

    public function studyProgram(): BelongsTo
    {
        return $this->belongsTo(StudyProgram::class)->withTrashed();
    }

    public function organizationalUnit(): BelongsTo
    {
        return $this->belongsTo(OrganizationalUnit::class)->withTrashed();
    }

    public function field(): BelongsTo
    {
        return $this->belongsTo(Field::class)->withTrashed();
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(OrganizationalPosition::class, 'organizational_position_id')->withTrashed();
    }
}
