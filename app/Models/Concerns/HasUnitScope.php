<?php

namespace App\Models\Concerns;

use App\Models\Faculty;
use App\Models\Field;
use App\Models\Institution;
use App\Models\OrganizationalUnit;
use App\Models\StudyProgram;
use App\Models\User;
use App\Support\UnitAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait HasUnitScope
{
    public static function bootHasUnitScope(): void
    {
        static::saving(fn ($model) => $model->fillUnitHierarchy());
    }

    /** Lengkapi fakultas/institusi hanya saat unit berubah, agar data historis tidak ikut berpindah. */
    public function fillUnitHierarchy(): static
    {
        if ($this->study_program_id && (! $this->exists || $this->isDirty('study_program_id'))) {
            $this->faculty_id = StudyProgram::withTrashed()->whereKey($this->study_program_id)->value('faculty_id');
        }
        $this->institution_id ??= $this->faculty_id
            ? Faculty::withTrashed()->whereKey($this->faculty_id)->value('institution_id')
            : Institution::query()->orderBy('id')->value('id');

        return $this;
    }

    public function scopeVisibleTo(Builder $query, User $user, bool $includeInvolved = true): Builder
    {
        return app(UnitAccess::class)->constrain($query, $user, $includeInvolved);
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
}
