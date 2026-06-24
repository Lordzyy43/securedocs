<?php

namespace App\Http\Middleware;

use App\Services\AuditLogger;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePasswordHasBeenChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user?->force_password_change) {
            return $next($request);
        }

        app(AuditLogger::class)->record(
            request: $request,
            activity: 'password_change_required',
            description: 'User attempted to access a protected route before changing temporary password.',
            status: 'failure',
            user: $user,
        );

        return response()->json([
            'message' => 'Anda wajib mengganti password sementara sebelum mengakses fitur lain.',
            'code' => 'password_change_required',
        ], JsonResponse::HTTP_FORBIDDEN);
    }
}
