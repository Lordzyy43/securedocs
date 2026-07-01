<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    /**
     * Get list of active users for dropdown selection (e.g. for sharing documents)
     * Accessible by all authenticated users.
     */
    public function index(Request $request): JsonResponse
    {
        $users = User::query()
            ->where('id', '!=', $request->user()->id)
            ->where('status', UserStatus::ACTIVE->value)
            ->whereHas('role', fn ($query) => $query->where('name', UserRole::USER->value))
            ->orderBy('name')
            ->get(['id', 'name', 'email']);

        return response()->json($users);
    }

    /**
     * Get all users with roles and pagination.
     * Restricted to Admins only.
     */
    public function adminIndex(Request $request): JsonResponse
    {
        $users = User::query()
            ->with('role:id,name')
            ->orderBy('name')
            ->paginate(15);

        return response()->json($users);
    }

    /**
     * Create a new user from Admin panel.
     * Restricted to Admins only.
     */
    public function adminStore(Request $request, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users'],
            'password' => ['required', 'string', 'confirmed'],
            'role_id' => [
                'required',
                'integer',
                Rule::exists('roles', 'id')->whereIn('name', UserRole::values()),
            ],
        ], [
            'name.required' => 'Nama pengguna wajib diisi.',
            'name.max' => 'Nama pengguna maksimal 255 karakter.',
            'email.required' => 'Email wajib diisi.',
            'email.email' => 'Format email tidak valid.',
            'email.max' => 'Email maksimal 255 karakter.',
            'email.unique' => 'Email sudah terdaftar.',
            'password.required' => 'Password sementara wajib diisi.',
            'password.confirmed' => 'Konfirmasi password tidak sama.',
            'role_id.required' => 'Role wajib dipilih.',
            'role_id.integer' => 'Role tidak valid.',
            'role_id.exists' => 'Role yang dipilih tidak tersedia.',
        ]);

        $role = \App\Models\Role::query()->findOrFail($validated['role_id']);

        $user = User::query()->create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'role_id' => $validated['role_id'],
            'status' => UserStatus::ACTIVE->value,
            'force_password_change' => true,
        ]);

        $auditLogger->record(
            request: $request,
            activity: 'user_management',
            description: "User '{$user->email}' created.",
            metadata: [
                'created_user_id' => $user->id,
                'role_id' => $role->id,
                'role_name' => $role->name,
                'status' => $user->status,
                'force_password_change' => true,
            ],
        );

        return response()->json($user->load('role:id,name'), 201);
    }

    /**
     * Update user details from Admin panel.
     * Restricted to Admins only.
     */
    public function adminUpdate(Request $request, User $user, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'role_id' => ['required', 'integer', 'exists:roles,id'],
        ], [
            'name.required' => 'Nama pengguna wajib diisi.',
            'name.max' => 'Nama pengguna maksimal 255 karakter.',
            'email.required' => 'Email wajib diisi.',
            'email.email' => 'Format email tidak valid.',
            'email.max' => 'Email maksimal 255 karakter.',
            'email.unique' => 'Email sudah digunakan oleh akun lain.',
            'role_id.required' => 'Role wajib dipilih.',
            'role_id.integer' => 'Role tidak valid.',
            'role_id.exists' => 'Role yang dipilih tidak tersedia.',
        ]);

        // Prevent admin from changing their own role (avoid self-lockout)
        if ($user->id === $request->user()->id && (int) $validated['role_id'] !== $user->role_id) {
            return response()->json([
                'message' => 'Anda tidak diperbolehkan mengubah role akun Anda sendiri.',
            ], 403);
        }

        $user->update($validated);

        $auditLogger->record(
            request: $request,
            activity: 'user_management',
            description: "User '{$user->email}' updated.",
            metadata: ['updated_user_id' => $user->id],
        );

        return response()->json($user->load('role:id,name'));
    }

    /**
     * Toggle active/inactive status of a user.
     * Restricted to Admins only.
     */
    public function toggleStatus(Request $request, User $user, AuditLogger $auditLogger): JsonResponse
    {
        // Prevent admin from changing their own status (avoid self-lockout)
        if ($user->id === $request->user()->id) {
            return response()->json([
                'message' => 'Anda tidak diperbolehkan menonaktifkan akun Anda sendiri.',
            ], 403);
        }

        $newStatus = $user->status === UserStatus::ACTIVE->value
            ? UserStatus::INACTIVE->value
            : UserStatus::ACTIVE->value;

        $user->update([
            'status' => $newStatus,
        ]);

        $auditLogger->record(
            request: $request,
            activity: 'user_management',
            description: "User '{$user->email}' status toggled to {$newStatus}.",
            metadata: ['target_user_id' => $user->id, 'new_status' => $newStatus],
        );

        return response()->json($user->load('role:id,name'));
    }

    public function resetPassword(Request $request, User $user, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'string', 'confirmed'],
            'admin_pin' => ['required', 'digits:6'],
        ], [
            'password.required' => 'Password sementara wajib diisi.',
            'password.confirmed' => 'Konfirmasi password sementara tidak sama.',
            'admin_pin.required' => 'PIN admin wajib diisi untuk reset password user.',
            'admin_pin.digits' => 'PIN admin harus berisi tepat 6 angka.',
        ]);

        $admin = $request->user();
        $rateLimitKey = $this->adminPinRateLimitKey($request);

        if (RateLimiter::tooManyAttempts($rateLimitKey, 3)) {
            return $this->adminPinRateLimitResponse($rateLimitKey);
        }

        if (! $admin->pin_hash || ! Hash::check($validated['admin_pin'], $admin->pin_hash)) {
            RateLimiter::hit($rateLimitKey, 30);

            $auditLogger->record(
                request: $request,
                activity: 'user_management',
                description: "Admin failed PIN confirmation while resetting '{$user->email}' temporary password.",
                status: 'failure',
                metadata: [
                    'target_user_id' => $user->id,
                    'password_reset' => false,
                ],
            );

            return response()->json([
                'message' => 'PIN admin salah. Reset password dibatalkan.',
                'errors' => [
                    'admin_pin' => ['PIN admin salah.'],
                ],
            ], 422);
        }

        RateLimiter::clear($rateLimitKey);

        $user->update([
            'password' => Hash::make($validated['password']),
            'force_password_change' => true,
        ]);

        $auditLogger->record(
            request: $request,
            activity: 'user_management',
            description: "User '{$user->email}' temporary password reset.",
            metadata: [
                'target_user_id' => $user->id,
                'force_password_change' => true,
            ],
        );

        return response()->json([
            'message' => 'Password sementara berhasil direset. User wajib mengganti password saat login berikutnya.',
            'user' => $user->load('role:id,name'),
        ]);
    }

    public function resetPin(Request $request, User $user, AuditLogger $auditLogger): JsonResponse
    {
        $validated = $request->validate([
            'admin_pin' => ['required', 'digits:6'],
        ], [
            'admin_pin.required' => 'PIN admin wajib diisi untuk reset PIN user.',
            'admin_pin.digits' => 'PIN admin harus berisi tepat 6 angka.',
        ]);

        $admin = $request->user();
        $rateLimitKey = $this->adminPinRateLimitKey($request);

        if (RateLimiter::tooManyAttempts($rateLimitKey, 3)) {
            return $this->adminPinRateLimitResponse($rateLimitKey);
        }

        if (! $admin->pin_hash || ! Hash::check($validated['admin_pin'], $admin->pin_hash)) {
            RateLimiter::hit($rateLimitKey, 30);

            $auditLogger->record(
                request: $request,
                activity: 'user_management',
                description: "Admin failed PIN confirmation while resetting '{$user->email}' PIN.",
                status: 'failure',
                metadata: [
                    'target_user_id' => $user->id,
                    'pin_reset' => false,
                ],
            );

            return response()->json([
                'message' => 'PIN admin salah. Reset PIN dibatalkan.',
                'errors' => [
                    'admin_pin' => ['PIN admin salah.'],
                ],
            ], 422);
        }

        RateLimiter::clear($rateLimitKey);

        $user->update([
            'pin_hash' => null,
        ]);

        $auditLogger->record(
            request: $request,
            activity: 'user_management',
            description: "User '{$user->email}' PIN reset.",
            metadata: [
                'target_user_id' => $user->id,
                'pin_reset' => true,
            ],
        );

        return response()->json([
            'message' => 'PIN berhasil direset. User wajib membuat PIN baru setelah login.',
            'user' => $user->load('role:id,name'),
        ]);
    }

    private function adminPinRateLimitKey(Request $request): string
    {
        return 'admin-pin|' . strtolower($request->user()?->email ?? 'guest') . '|' . $request->ip();
    }

    private function adminPinRateLimitResponse(string $rateLimitKey): JsonResponse
    {
        $retryAfter = RateLimiter::availableIn($rateLimitKey);

        return response()->json([
            'message' => "Terlalu banyak percobaan PIN admin. Silakan tunggu {$retryAfter} detik lalu coba lagi.",
            'errors' => [
                'admin_pin' => ["Terlalu banyak percobaan PIN admin. Coba lagi dalam {$retryAfter} detik."],
            ],
        ], 429);
    }
}
