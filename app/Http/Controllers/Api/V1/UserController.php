<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessRuleException;
use App\Models\AuditLog;
use App\Models\Institution;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class UserController extends CrudController
{
    protected string $model = User::class;

    protected string $viewPermission = 'users.manage';

    protected string $managePermission = 'users.manage';

    protected array $with = ['roles:id,name', 'assignments.faculty:id,name', 'assignments.studyProgram:id,name', 'assignments.organizationalUnit:id,name', 'assignments.field:id,name', 'assignments.position:id,name'];

    protected array $search = ['name', 'email', 'employee_number'];

    protected array $sorts = ['name', 'email', 'last_login_at'];

    protected string $defaultSort = 'name';

    protected function filter(Builder $query, Request $request): void
    {
        $query->when($request->query('role'), fn ($q, $role) => $q->whereHas('roles', fn ($r) => $r->where('name', $role)))
            ->when($request->filled('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')));
    }

    protected function rules(Request $request, ?Model $record): array
    {
        return [
            'name' => 'required|string|max:150',
            'email' => ['required', 'email', 'max:190', Rule::unique('users')->ignore($record?->id)],
            'employee_number' => ['nullable', 'string', 'max:40', Rule::unique('users')->ignore($record?->id)],
            'phone' => 'nullable|string|max:30', 'is_active' => 'boolean',
            'password' => [$record ? 'nullable' : 'required', 'string', Password::defaults()],
            'roles' => 'required|array|min:1', 'roles.*' => 'string|distinct|exists:roles,name',
            'assignments' => 'array|max:20',
            'assignments.*.organizational_position_id' => 'nullable|integer|exists:organizational_positions,id',
            'assignments.*.faculty_id' => 'nullable|integer|exists:faculties,id,deleted_at,NULL',
            'assignments.*.study_program_id' => 'nullable|integer|exists:study_programs,id,deleted_at,NULL',
            'assignments.*.organizational_unit_id' => 'nullable|integer|exists:organizational_units,id,deleted_at,NULL',
            'assignments.*.field_id' => 'nullable|integer|exists:fields,id,deleted_at,NULL',
            'assignments.*.starts_at' => 'nullable|date', 'assignments.*.ends_at' => 'nullable|date',
        ];
    }

    protected function attributes(array $data): array
    {
        $data['email'] = mb_strtolower($data['email']);
        if (empty($data['password'])) {
            unset($data['password']);
        }

        return collect($data)->except(['roles', 'assignments'])->all();
    }

    protected function persist(Model $record, array $data, Request $request): void
    {
        $record->institution_id ??= Institution::query()->orderBy('id')->value('id');
        if ($record->exists) {
            $this->guardLastAdmin($record, in_array(Roles::SUPER_ADMIN, $data['roles'], true) && ($data['is_active'] ?? $record->is_active));
        }
        $this->validateAssignments($data);
        $endSessions = $record->exists && ($record->isDirty('password') || ($record->isDirty('is_active') && ! $record->is_active));
        $record->save();
        if ($endSessions) {
            DB::table('sessions')->where('user_id', $record->id)->delete();
        }

        $before = $record->roles()->pluck('name')->sort()->values()->all();
        $after = collect($data['roles'])->sort()->values()->all();
        if ($before !== $after) {
            $record->syncRoles($after);
            AuditLog::record('permission_changed', $record, ['roles' => $before], ['roles' => $after]);
        }
        if (array_key_exists('assignments', $data)) {
            $record->assignments()->get()->each->delete();
            foreach ($data['assignments'] as $assignment) {
                $record->assignments()->create(collect($assignment)->only(['organizational_position_id', 'faculty_id', 'study_program_id', 'organizational_unit_id', 'field_id', 'starts_at', 'ends_at'])->all());
            }
        }
    }

    protected function beforeDelete(Model $record): void
    {
        if ($record->is($this->user())) {
            throw new BusinessRuleException('Anda tidak dapat menghapus akun sendiri.');
        }
        $this->guardLastAdmin($record, false);
        DB::table('sessions')->where('user_id', $record->id)->delete();
    }

    /** Role struktural wajib mempunyai penugasan yang sesuai agar cakupan datanya jelas. */
    private function validateAssignments(array $data): void
    {
        if (! array_key_exists('assignments', $data)) {
            return;
        }
        $required = [Roles::DEKAN => 'faculty_id', Roles::KAPRODI => 'study_program_id', Roles::WAKIL_REKTOR => 'field_id'];
        $names = ['faculty_id' => 'fakultas', 'study_program_id' => 'program studi', 'field_id' => 'bidang'];
        foreach (array_intersect_key($required, array_flip($data['roles'])) as $column) {
            if (collect($data['assignments'])->whereNotNull($column)->isEmpty()) {
                throw new BusinessRuleException("Role yang dipilih memerlukan penugasan {$names[$column]}.");
            }
        }
    }

    private function guardLastAdmin(User $user, bool $remains): void
    {
        if (! $remains && $user->hasRole(Roles::SUPER_ADMIN)
            && User::role(Roles::SUPER_ADMIN)->where('is_active', true)->whereKeyNot($user->id)->doesntExist()) {
            throw new BusinessRuleException('Minimal harus ada satu Super Admin aktif.');
        }
    }
}
