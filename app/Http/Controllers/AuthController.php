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
                'message' => 'Email atau password salah.',
                'errors' => [],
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
                'message' => 'Email atau password salah.',
                'errors' => [],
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
                'message' => 'Akun inactive. Silakan hubungi IT kantor.',
            ], 403);
        }

        Auth::login($user, $remember);

        $request->session()->regenerate();
        $request->session()->put('pin_verified', false);
        RateLimiter::clear(strtolower($user->email) . '|' . $request->ip());

        $auditLogger->record(
            request: $request,
            activity: 'login',
            description: 'User logged in.',
            user: $user,
        );

        return response()->json([
            'message' => 'Logged in.',
            'user' => $this->userPayload($request, $user),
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
        return response()->json($this->userPayload($request, $request->user()));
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
            'user' => $this->userPayload($request, $user),
        ]);
    }

    public function setupPin(Request $request, AuditLogger $auditLogger): JsonResponse
    {
        $user = $request->user();

        if ($user->pin_hash) {
            return response()->json([
                'message' => 'Akun ini sudah memiliki PIN. Silakan verifikasi PIN.',
                'errors' => [
                    'pin' => ['Akun ini sudah memiliki PIN.'],
                ],
            ], 422);
        }

        $validated = $request->validate([
            'pin' => ['required', 'digits:6', 'confirmed'],
        ], [
            'pin.required' => 'PIN wajib diisi.',
            'pin.digits' => 'PIN harus berisi tepat 6 angka.',
            'pin.confirmed' => 'Konfirmasi PIN tidak sama.',
        ]);

        $user->update([
            'pin_hash' => Hash::make($validated['pin']),
        ]);

        $request->session()->put('pin_verified', true);
        RateLimiter::clear($this->pinRateLimitKey($request));

        $auditLogger->record(
            request: $request,
            activity: 'pin_setup',
            description: 'User created account PIN.',
            user: $user,
        );

        return response()->json([
            'message' => 'PIN berhasil dibuat.',
            'user' => $this->userPayload($request, $user->fresh()),
        ]);
    }

    public function verifyPin(Request $request, AuditLogger $auditLogger): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'pin' => ['required', 'digits:6'],
        ], [
            'pin.required' => 'PIN wajib diisi.',
            'pin.digits' => 'PIN harus berisi tepat 6 angka.',
        ]);

        if (! $user->pin_hash) {
            return response()->json([
                'message' => 'Akun ini belum memiliki PIN. Silakan buat PIN terlebih dahulu.',
                'errors' => [
                    'pin' => ['Akun ini belum memiliki PIN.'],
                ],
                'code' => 'pin_setup_required',
            ], 422);
        }

        $rateLimitKey = $this->pinVerifyRateLimitKey($request);

        if (RateLimiter::tooManyAttempts($rateLimitKey, 3)) {
            return $this->pinRateLimitResponse($rateLimitKey, 'pin');
        }

        if (! Hash::check($validated['pin'], $user->pin_hash)) {
            RateLimiter::hit($rateLimitKey, 30);

            $auditLogger->record(
                request: $request,
                activity: 'failed_pin',
                description: 'User entered invalid PIN.',
                status: 'failure',
                user: $user,
            );

            return response()->json([
                'message' => 'PIN salah.',
                'errors' => [
                    'pin' => ['PIN salah.'],
                ],
            ], 422);
        }

        $request->session()->put('pin_verified', true);
        RateLimiter::clear($rateLimitKey);

        $auditLogger->record(
            request: $request,
            activity: 'pin_verified',
            description: 'User verified account PIN.',
            user: $user,
        );

        return response()->json([
            'message' => 'PIN berhasil diverifikasi.',
            'user' => $this->userPayload($request, $user),
        ]);
    }

    public function changePin(Request $request, AuditLogger $auditLogger): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'current_pin' => ['required', 'digits:6'],
            'pin' => ['required', 'digits:6', 'confirmed'],
        ], [
            'current_pin.required' => 'PIN saat ini wajib diisi.',
            'current_pin.digits' => 'PIN saat ini harus berisi tepat 6 angka.',
            'pin.required' => 'PIN baru wajib diisi.',
            'pin.digits' => 'PIN baru harus berisi tepat 6 angka.',
            'pin.confirmed' => 'Konfirmasi PIN baru tidak sama.',
        ]);

        if (! $user->pin_hash) {
            return response()->json([
                'message' => 'Akun ini belum memiliki PIN. Silakan buat PIN terlebih dahulu.',
                'errors' => [
                    'current_pin' => ['Akun ini belum memiliki PIN.'],
                ],
                'code' => 'pin_setup_required',
            ], 422);
        }

        $rateLimitKey = $this->pinChangeRateLimitKey($request);

        if (RateLimiter::tooManyAttempts($rateLimitKey, 3)) {
            return $this->pinRateLimitResponse($rateLimitKey, 'current_pin');
        }

        if (! Hash::check($validated['current_pin'], $user->pin_hash)) {
            RateLimiter::hit($rateLimitKey, 30);

            $auditLogger->record(
                request: $request,
                activity: 'failed_pin_change',
                description: 'User entered invalid current PIN while changing PIN.',
                status: 'failure',
                user: $user,
            );

            return response()->json([
                'message' => 'PIN saat ini salah.',
                'errors' => [
                    'current_pin' => ['PIN saat ini salah.'],
                ],
            ], 422);
        }

        if (Hash::check($validated['pin'], $user->pin_hash)) {
            return response()->json([
                'message' => 'PIN baru tidak boleh sama dengan PIN saat ini.',
                'errors' => [
                    'pin' => ['PIN baru tidak boleh sama dengan PIN saat ini.'],
                ],
            ], 422);
        }

        $user->update([
            'pin_hash' => Hash::make($validated['pin']),
        ]);

        $request->session()->put('pin_verified', true);
        RateLimiter::clear($rateLimitKey);

        $auditLogger->record(
            request: $request,
            activity: 'pin_change',
            description: 'User changed account PIN.',
            user: $user,
        );

        return response()->json([
            'message' => 'PIN berhasil diganti.',
            'user' => $this->userPayload($request, $user->fresh()),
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
                'user' => $this->userPayload($request, $responseUser),
            ]);
        }

        $request->session()->regenerate();
        $request->session()->regenerateToken();

        return response()->json([
            'message' => 'Password berhasil diubah.',
            'must_login_again' => false,
            'user' => $this->userPayload($request, $responseUser),
        ]);
    }

    private function pinRateLimitKey(Request $request): string
    {
        return 'pin-setup|' . ($request->user()?->id ?? 'guest') . '|' . $request->ip();
    }

    private function pinVerifyRateLimitKey(Request $request): string
    {
        return 'pin-verify|' . ($request->user()?->id ?? 'guest') . '|' . $request->ip();
    }

    private function pinChangeRateLimitKey(Request $request): string
    {
        return 'pin-change|' . ($request->user()?->id ?? 'guest') . '|' . $request->ip();
    }

    private function pinRateLimitResponse(string $key, string $field): JsonResponse
    {
        $retryAfter = RateLimiter::availableIn($key);

        return response()->json([
            'message' => "Terlalu banyak percobaan PIN. Silakan tunggu {$retryAfter} detik lalu coba lagi.",
            'errors' => [
                $field => ["Terlalu banyak percobaan PIN. Coba lagi dalam {$retryAfter} detik."],
            ],
        ], 429);
    }

    private function userPayload(Request $request, User $user): array
    {
        $userData = $user->load('role:id,name')->toArray();
        $userData['has_pin'] = (bool) $user->pin_hash;
        $userData['pin_verified'] = (bool) $request->session()->get('pin_verified', false);

        return $userData;
    }
}
