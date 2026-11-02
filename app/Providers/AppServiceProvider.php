<?php

namespace App\Providers;

use App\Services\JwtTokenService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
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
        Auth::viaRequest('jwt', fn (Request $request) => app(JwtTokenService::class)->user($request->bearerToken()));

        RateLimiter::for('login', function (Request $request): array {
            $email = $request->input('email');

            return [
                Limit::perMinute(30)->by($request->ip()),
                Limit::perMinute(5)->by(hash('sha256', (is_string($email) ? strtolower($email) : '').'|'.$request->ip())),
            ];
        });
    }
}
