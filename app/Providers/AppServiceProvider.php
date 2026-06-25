<?php

namespace App\Providers;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\DocumentShare;
use App\Policies\AuditLogPolicy;
use App\Policies\DocumentPolicy;
use App\Policies\DocumentSharePolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(Document::class, DocumentPolicy::class);
        Gate::policy(DocumentShare::class, DocumentSharePolicy::class);
        Gate::policy(AuditLog::class, AuditLogPolicy::class);

        RateLimiter::for('login', function (Request $request) {
            return Limit::perMinute(5)
                ->by(strtolower($request->input('email')) . '|' . $request->ip())
                ->response(function (Request $request, array $headers) {
                    $retryAfter = $headers['Retry-After'] ?? 60;

                    return response()->json([
                        'message' => "Terlalu banyak percobaan login. Silakan tunggu {$retryAfter} detik lalu coba lagi.",
                        'errors' => [
                            'email' => ["Terlalu banyak percobaan login. Coba lagi dalam {$retryAfter} detik."],
                        ],
                    ], 429, $headers);
                });
        });

        RateLimiter::for('pin', function (Request $request) {
            return Limit::perMinute(3)
                ->by('pin-setup|' . ($request->user()?->id ?? 'guest') . '|' . $request->ip())
                ->response(function (Request $request, array $headers) {
                    $retryAfter = $headers['Retry-After'] ?? 60;

                    return response()->json([
                        'message' => "Terlalu banyak percobaan PIN. Silakan tunggu {$retryAfter} detik lalu coba lagi.",
                        'errors' => [
                            'pin' => ["Terlalu banyak percobaan PIN. Coba lagi dalam {$retryAfter} detik."],
                        ],
                    ], 429, $headers);
                });
        });
    }
}
