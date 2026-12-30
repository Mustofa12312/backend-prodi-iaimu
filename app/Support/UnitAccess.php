<?php

namespace App\Support;

use App\Models\StudyProgram;
use App\Models\User;
use App\Models\UserUnitAssignment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Satu-satunya sumber kebenaran untuk pembatasan data berdasarkan unit organisasi.
 *
 * - `scope.global`        : melihat seluruh unit (Rektor, Super Admin).
 * - `scope.manage_all`    : mengubah data seluruh unit (Super Admin).
 * - `scope.assigned_only` : hanya data yang melibatkan pengguna (PIC/Operator).
 *
 * Penugasan tanpa unit apa pun tidak memberi akses (fail closed).
 */
class UnitAccess
{
    private const COLUMNS = ['faculty_id', 'study_program_id', 'organizational_unit_id', 'field_id'];

    public function isGlobal(User $user): bool
    {
        return $user->checkPermissionTo('scope.global');
    }

    /** @return Collection<int, UserUnitAssignment> */
    public function assignments(User $user): Collection
    {
        $today = today()->toDateString();

        return $user->loadMissing('assignments')->assignments->filter(
            fn (UserUnitAssignment $a) => (! $a->starts_at || $a->starts_at->toDateString() <= $today)
                && (! $a->ends_at || $a->ends_at->toDateString() >= $today)
                && $this->conditions($a) !== []
        )->values();
    }

    /** Batasi query; $includeInvolved menambahkan data tempat pengguna terlibat langsung. */
    public function constrain(Builder $query, User $user, bool $includeInvolved = true): Builder
    {
        if ($this->isGlobal($user)) {
            return $query;
        }

        $model = $query->getModel();

        return $query->where(function (Builder $outer) use ($model, $user, $includeInvolved) {
            $outer->whereRaw('1 = 0');

            if (! $user->checkPermissionTo('scope.assigned_only')) {
                foreach ($this->assignments($user) as $assignment) {
                    $outer->orWhere(function (Builder $q) use ($assignment, $model) {
                        foreach ($this->conditions($assignment) as $column => $value) {
                            $q->where($model->qualifyColumn($column), $value);
                        }
                    });
                }
            }

            if ($includeInvolved && method_exists($model, 'involving')) {
                $outer->orWhere(fn (Builder $q) => $model->involving($q, $user));
            }
        });
    }

    public function canView(User $user, Model $record): bool
    {
        return $this->constrain($record->newQuery()->whereKey($record->getKey()), $user)->exists();
    }

    /** Pengguna membawahi unit pemilik data (dipakai untuk evaluasi, verifikasi, persetujuan). */
    public function covers(User $user, Model $record): bool
    {
        if ($this->isGlobal($user)) {
            return true;
        }
        if ($user->checkPermissionTo('scope.assigned_only')) {
            return false;
        }

        return $this->assignments($user)->contains(function ($assignment) use ($record) {
            foreach ($this->conditions($assignment) as $column => $value) {
                if ((int) $record->getAttribute($column) !== (int) $value) {
                    return false;
                }
            }

            return true;
        });
    }

    /**
     * Pengguna mengelola langsung unit pemilik data. Dekan tidak otomatis mengelola data prodi,
     * dan Wakil Rektor tidak mengelola data fakultas/prodi.
     */
    public function manages(User $user, Model $record): bool
    {
        if ($user->checkPermissionTo('scope.manage_all')) {
            return true;
        }

        $level = collect(['study_program_id', 'faculty_id', 'organizational_unit_id'])
            ->first(fn ($column) => $record->getAttribute($column) !== null);

        if ($level === null) {
            return $this->covers($user, $record);
        }

        return ! $user->checkPermissionTo('scope.assigned_only')
            && $this->assignments($user)->contains(
                fn ($a) => (int) $a->{$level} === (int) $record->{$level}
                    && ($level !== 'faculty_id' || $a->study_program_id === null)
                    && ($a->field_id === null || (int) $a->field_id === (int) $record->field_id)
            );
    }

    /** ID prodi yang boleh dipilih/dilihat; null berarti semua. */
    public function studyProgramIds(User $user): ?array
    {
        if ($this->isGlobal($user)) {
            return null;
        }
        $assignments = $this->assignments($user);
        if ($assignments->contains(fn ($a) => $a->field_id && ! $a->faculty_id && ! $a->study_program_id)) {
            return null;
        }
        $faculties = $assignments->whereNull('study_program_id')->pluck('faculty_id')->filter();

        return StudyProgram::query()
            ->whereIn('faculty_id', $faculties)
            ->orWhereIn('id', $assignments->pluck('study_program_id')->filter())
            ->pluck('id')->all();
    }

    /** ID fakultas yang boleh dipilih/dilihat; null berarti semua. */
    public function facultyIds(User $user): ?array
    {
        $programs = $this->studyProgramIds($user);
        if ($programs === null) {
            return null;
        }

        return $this->assignments($user)->pluck('faculty_id')->filter()
            ->merge(StudyProgram::whereIn('id', $programs)->pluck('faculty_id'))
            ->unique()->values()->all();
    }

    /** Apakah $from berwenang memberi instruksi kepada $to. */
    public function canDirect(User $from, User $to): bool
    {
        if ($from->is($to) || ! $to->is_active || Roles::rank($from) <= Roles::rank($to)) {
            return false;
        }
        if ($this->studyProgramIds($from) === null) {
            return true;
        }
        $faculties = $this->assignments($from)->whereNull('study_program_id')->pluck('faculty_id')->filter();
        $programs = $this->assignments($from)->pluck('study_program_id')->filter();

        return $this->assignments($to)->contains(
            fn ($a) => $faculties->contains($a->faculty_id) || $programs->contains($a->study_program_id)
        );
    }

    /** @return array<string, int> */
    private function conditions(UserUnitAssignment $assignment): array
    {
        return array_filter($assignment->only(self::COLUMNS), fn ($value) => $value !== null);
    }
}
