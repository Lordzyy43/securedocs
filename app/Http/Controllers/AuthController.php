<?php

namespace App\Http\Controllers;

use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class AuthController extends Controller
{
    public function login(LoginRequest $request, AuditLogger $auditLogger): JsonResponse
    {
        $remember = $request->boolean('remember');
        $email = $request->string('email')->toString();
        $password = $request->string('password')->toString();

        /** @var User|null $user */
        $user = User::query()->where('email', $email)->first();

        if (! $user) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            $auditLogger->record(
                request: $request,
                activity: 'failed_login',
                description: 'Login failed.',
                metadata: ['email' => $email],
                status: 'failure',
            );

            return response()->json([
                'message' => 'Email tidak terdaftar.',
                'errors' => [
                    'email' => ['Email tidak terdaftar.'],
                ],
            ], 422);
        }

        if (! Hash::check($password, $user->password)) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            $auditLogger->record(
                request: $request,
                activity: 'failed_login',
                description: 'Login failed.',
                metadata: ['email' => $email],
                status: 'failure',
                user: $user,
            );

            return response()->json([
                'message' => 'Password salah.',
                'errors' => [
                    'password' => ['Password salah.'],
                ],
            ], 422);
        }

        if (! $user->isActive()) {
            $auditLogger->record(
                request: $request,
                activity: 'failed_login',
                description: 'Inactive user attempted to login.',
                metadata: ['email' => $user->email],
                status: 'failure',
                user: $user,
            );

            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json([
                'message' => 'Your account is inactive.',
            ], 403);
        }

        Auth::login($user, $remember);

        $request->session()->regenerate();
        RateLimiter::clear(strtolower($user->email) . '|' . $request->ip());

        $auditLogger->record(
            request: $request,
            activity: 'login',
            description: 'User logged in.',
            user: $user,
        );

        return response()->json([
            'message' => 'Logged in.',
            'user' => $user->load('role:id,name'),
        ]);
    }

    public function logout(Request $request, AuditLogger $auditLogger): JsonResponse
    {
        $auditLogger->record(
            request: $request,
            activity: 'logout',
            description: 'User logged out.',
        );

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json([
            'message' => 'Logged out.',
        ]);
    }

    public function user(Request $request): JsonResponse
    {
        return response()->json($request->user()->load('role:id,name'));
    }

    public function updateProfile(Request $request, AuditLogger $auditLogger): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
        ], [
            'name.required' => 'Nama wajib diisi.',
            'name.max' => 'Nama maksimal 255 karakter.',
            'email.required' => 'Email wajib diisi.',
            'email.email' => 'Format email tidak valid.',
            'email.max' => 'Email maksimal 255 karakter.',
            'email.unique' => 'Email sudah digunakan oleh akun lain.',
        ]);

        $user->update($validated);

        $auditLogger->record(
            request: $request,
            activity: 'profile_update',
            description: 'User updated profile information.',
            user: $user,
        );

        return response()->json([
            'message' => 'Profil berhasil diperbarui.',
            'user' => $user->load('role:id,name'),
        ]);
    }

    public function changePassword(Request $request, AuditLogger $auditLogger): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', Password::min(8)->mixedCase()->numbers()->symbols()],
        ], [
            'current_password.required' => 'Password saat ini wajib diisi.',
            'password.required' => 'Password baru wajib diisi.',
            'password.confirmed' => 'Konfirmasi password baru tidak sama.',
            'password.min' => 'Password baru minimal 8 karakter.',
            'password.mixed' => 'Password baru wajib mengandung huruf besar dan huruf kecil.',
            'password.numbers' => 'Password baru wajib mengandung angka.',
            'password.symbols' => 'Password baru wajib mengandung simbol.',
        ]);

        if (! Hash::check($validated['current_password'], $user->password)) {
            return response()->json([
                'message' => 'Password saat ini salah.',
                'errors' => [
                    'current_password' => ['Password saat ini salah.'],
                ],
            ], 422);
        }

        if (Hash::check($validated['password'], $user->password)) {
            return response()->json([
                'message' => 'Password baru tidak boleh sama dengan password saat ini.',
                'errors' => [
                    'password' => ['Password baru tidak boleh sama dengan password saat ini.'],
                ],
            ], 422);
        }

        $mustLoginAgain = (bool) $user->force_password_change;

        $user->update([
            'password' => Hash::make($validated['password']),
            'force_password_change' => false,
        ]);

        RateLimiter::clear(strtolower($user->email) . '|' . $request->ip());

        $auditLogger->record(
            request: $request,
            activity: 'password_change',
            description: 'User changed password.',
            user: $user,
        );

        $responseUser = $user->fresh()->load('role:id,name');

        if ($mustLoginAgain) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json([
                'message' => 'Password berhasil diubah. Silakan login ulang dengan password baru.',
                'must_login_again' => true,
                'user' => $responseUser,
            ]);
        }

        $request->session()->regenerate();
        $request->session()->regenerateToken();

        return response()->json([
            'message' => 'Password berhasil diubah.',
            'must_login_again' => false,
            'user' => $responseUser,
        ]);
    }
}
