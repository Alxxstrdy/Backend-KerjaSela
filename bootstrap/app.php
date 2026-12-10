<?php

use App\Exceptions\InsufficientJobSpotException;
use App\Exceptions\InvalidOrderTransitionException;
use App\Exceptions\PaymentException;
use App\Http\Middleware\LogProfileAvatarRequest;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Aplikasi ini API-only sehingga tidak ada halaman login untuk
        // dijadikan tujuan redirect. Tanpa ini, request tanpa header
        // "Accept: application/json" akan gagal karena route [login] tidak ada.
        $middleware->redirectGuestsTo(null);

        // Saat diakses lewat tunnel (ngrok) atau shared hosting, aplikasi
        // berada di belakang reverse proxy. Tanpa ini Laravel memakai IP dan
        // skema koneksi proxy: rate limit jadi satu bucket bersama dan signed
        // URL pada bukti hasil kerja memakai skema http sehingga tanda
        // tangannya tidak valid.
        $middleware->trustProxies(at: '*');

        // Diagnostik sementara: memastikan POST avatar benar-benar sampai ke
        // Laravel, lolos/melalui middleware auth, lalu melihat status akhirnya.
        $middleware->append(LogProfileAvatarRequest::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (InvalidOrderTransitionException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'message' => $e->getMessage(),
                'errors' => ['status' => $e->context()],
            ], 422);
        });

        $exceptions->render(function (InsufficientJobSpotException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        });

        $exceptions->render(function (PaymentException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'message' => $e->getMessage(),
                'errors' => $e->context === [] ? null : ['payment' => $e->context],
            ], $e->status);
        });
    })->create();
