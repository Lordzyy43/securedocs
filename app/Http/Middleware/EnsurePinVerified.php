<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePinVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return $next($request);
        }

        if (! $user->pin_hash) {
            return response()->json([
                'message' => 'Anda wajib membuat PIN sebelum mengakses dashboard.',
                'code' => 'pin_setup_required',
            ], JsonResponse::HTTP_FORBIDDEN);
        }

        if (! (bool) $request->session()->get('pin_verified', false)) {
            return response()->json([
                'message' => 'Masukkan PIN untuk membuka dashboard.',
                'code' => 'pin_verification_required',
            ], JsonResponse::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
