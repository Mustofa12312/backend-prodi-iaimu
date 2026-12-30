<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\Roles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RoleController extends Controller
{
    public function index(): JsonResponse
    {
        $this->requirePermission('users.manage', 'roles.manage');

        $counts = DB::table('model_has_roles')->groupBy('role_id')->selectRaw('role_id, COUNT(*) AS total')->pluck('total', 'role_id');

        return response()->json([
            'data' => Role::with('permissions:id,name')->orderBy('id')->get()
                ->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'users_count' => $counts[$r->id] ?? 0, 'permissions' => $r->permissions->pluck('name')]),
            'permissions' => Permission::orderBy('name')->pluck('name'),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requirePermission('roles.manage');
        $data = $request->validate(['name' => 'required|string|max:60|regex:/^[a-z][a-z0-9_]*$/|unique:roles,name']);
        $role = Role::create(['name' => $data['name'], 'guard_name' => 'web']);
        AuditLog::record('permission_changed', null, [], ['role_created' => $role->name]);

        return response()->json(['data' => $role], 201);
    }

    public function update(Request $request, Role $role): JsonResponse
    {
        $this->requirePermission('roles.manage');
        if ($role->name === Roles::SUPER_ADMIN) {
            throw new BusinessRuleException('Hak akses Super Admin dikunci agar sistem tidak kehilangan pengelola.');
        }
        $data = $request->validate(['permissions' => 'present|array', 'permissions.*' => 'string|exists:permissions,name']);
        $before = $role->permissions->pluck('name')->sort()->values()->all();
        $role->syncPermissions($data['permissions']);
        AuditLog::record('permission_changed', null, ['role' => $role->name, 'removed' => array_values(array_diff($before, $data['permissions']))],
            ['role' => $role->name, 'added' => array_values(array_diff($data['permissions'], $before))]);

        return response()->json(['message' => 'Hak akses diperbarui.']);
    }
}
