<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|string', 'remember' => 'boolean']);
        if (! Auth::guard('web')->attempt(['email' => mb_strtolower($data['email']), 'password' => $data['password'], 'is_active' => true], $data['remember'] ?? false)) {
            AuditLog::record('login_failed', null, [], ['email' => $data['email']]);
            throw ValidationException::withMessages(['email' => 'Email atau kata sandi salah, atau akun tidak aktif.']);
        }
        $request->session()->regenerate();
        /** @var User $user */
        $user = Auth::guard('web')->user();
        User::withoutEvents(fn () => $user->forceFill(['last_login_at' => now()])->saveQuietly());
        AuditLog::record('login', $user, actor: $user);

        return response()->json(['data' => $this->profile($user)]);
    }

    public function logout(Request $request): JsonResponse
    {
        AuditLog::record('logout', $request->user());
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Anda telah keluar.']);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->profile($request->user())]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'name' => 'required|string|max:150', 'phone' => 'nullable|string|max:30',
            'current_password' => 'required_with:password|nullable|current_password:web',
            'password' => ['nullable', 'confirmed', PasswordRule::defaults()],
        ]);
        $user->fill(['name' => $data['name'], 'phone' => $data['phone'] ?? null]);
        if (! empty($data['password'])) {
            $user->password = $data['password'];
            $this->endOtherSessions($user, $request->session()->getId());
            AuditLog::record('password_changed', $user);
        }
        $user->save();

        return response()->json(['data' => $this->profile($user->fresh())]);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate(['email' => 'required|email']);
        Password::sendResetLink(['email' => mb_strtolower($request->string('email')), 'is_active' => true]);

        // Respons seragam agar email terdaftar tidak dapat ditebak.
        return response()->json(['message' => 'Jika email terdaftar, tautan pengaturan ulang telah dikirim.']);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => 'required|string', 'email' => 'required|email', 'password' => ['required', 'confirmed', PasswordRule::defaults()]]);
        $status = Password::reset([...$data, 'password_confirmation' => $request->input('password_confirmation')], function (User $user, string $password) {
            $user->forceFill(['password' => Hash::make($password), 'remember_token' => Str::random(60)])->save();
            $this->endOtherSessions($user);
            AuditLog::record('password_reset', $user, actor: $user);
            event(new PasswordReset($user));
        });
        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => 'Tautan tidak valid atau sudah kedaluwarsa.']);
        }

        return response()->json(['message' => 'Kata sandi berhasil diperbarui.']);
    }

    private function endOtherSessions(User $user, ?string $except = null): void
    {
        DB::table('sessions')->where('user_id', $user->id)->when($except, fn ($q) => $q->where('id', '!=', $except))->delete();
    }

    private function profile(User $user): array
    {
        $user->load(['institution:id,code,name,short_name', 'roles:id,name', 'assignments.faculty:id,name', 'assignments.studyProgram:id,name', 'assignments.organizationalUnit:id,name', 'assignments.field:id,name', 'assignments.position:id,name']);

        return [
            ...$user->only(['id', 'name', 'email', 'phone', 'employee_number']),
            'institution' => $user->institution?->only(['id', 'code', 'name', 'short_name']),
            'roles' => $user->roles->pluck('name'),
            'primary_role' => $user->roles->sortByDesc(fn ($r) => $r->name === Roles::SUPER_ADMIN ? 99 : Roles::rankOf($r->name))->first()?->name,
            'permissions' => $user->getAllPermissions()->pluck('name')->values(),
            'assignments' => $user->assignments,
            'unread_notifications' => $user->unreadNotifications()->count(),
        ];
    }
}
