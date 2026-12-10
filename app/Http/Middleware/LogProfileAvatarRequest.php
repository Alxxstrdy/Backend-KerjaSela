<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Diagnostik sementara untuk memastikan request upload avatar sampai ke Laravel.
 * Token tidak pernah dicetak, hanya keberadaannya.
 */
class LogProfileAvatarRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('api/v1/profile/avatar')) {
            return $next($request);
        }

        Log::channel('profile_upload')->info('REQUEST_IN', [
            'timestamp' => now()->toIso8601String(),
            'method' => $request->method(),
            'path' => $request->path(),
            'content_type' => $request->header('Content-Type'),
            'content_length' => $request->header('Content-Length'),
            'has_bearer_token' => $request->bearerToken() !== null,
            'has_avatar_file' => $request->hasFile('avatar'),
        ]);

        $response = $next($request);

        Log::channel('profile_upload')->info('REQUEST_OUT', [
            'timestamp' => now()->toIso8601String(),
            'status' => $response->getStatusCode(),
        ]);

        return $response;
    }
}
