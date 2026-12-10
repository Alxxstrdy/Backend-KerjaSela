<?php

namespace App\Providers;

use App\Services\Payments\MidtransGateway;
use App\Services\Payments\PaymentGatewayContract;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(
            PaymentGatewayContract::class,
            MidtransGateway::class,
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Limiter default untuk seluruh route API (middleware group "api").
        // Dihitung per user yang terautentikasi, fallback ke IP untuk tamu.
        RateLimiter::for('api', function (Request $request): Limit {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        if (app()->environment('production')
            && (env('PAYMENT_SIMULATION_ENABLED') || env('PAYMENT_SIMULATION'))) {
            throw new \RuntimeException('Payment simulation must not be enabled in production.');
        }
    }
}
