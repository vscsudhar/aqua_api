<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class VerifyInternalAuthSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        if (app()->environment('production') && ! $request->isSecure()) {
            return response()->json([
                'status' => 'error',
                'message' => 'HTTPS is required for internal authentication endpoints.',
            ], 403);
        }

        $keyId = (string) $request->header('X-Sync-Key-Id', 'current');
        $timestamp = (string) $request->header('X-Sync-Timestamp', '');
        $nonce = (string) $request->header('X-Sync-Nonce', '');
        $signature = (string) $request->header('X-Sync-Signature', '');

        $secrets = config('central_auth.internal_secrets', []);
        $secret = (string) ($secrets[$keyId] ?? '');

        if ($secret === '' || $timestamp === '' || ! ctype_digit($timestamp) || $nonce === '' || $signature === '') {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized internal request.',
            ], 401);
        }

        $skew = (int) config('central_auth.timestamp_skew_seconds', 60);
        if (abs(time() - (int) $timestamp) > $skew) {
            return response()->json([
                'status' => 'error',
                'message' => 'Internal request timestamp expired.',
            ], 401);
        }

        // Canonical format: METHOD\n/normalized/path\ntimestamp\nnonce\nraw_body
        $method = strtoupper($request->getMethod());
        $path = '/'.ltrim($request->path(), '/');
        $canonical = implode("\n", [
            $method,
            $path,
            $timestamp,
            $nonce,
            $request->getContent(),
        ]);

        $expected = hash_hmac('sha256', $canonical, $secret);
        if (! hash_equals($expected, $signature)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invalid internal signature.',
            ], 401);
        }

        // Only valid signed requests may consume a nonce.
        $nonceKey = 'central_auth_nonce:'.hash('sha256', $keyId.':'.$nonce);
        if (! Cache::add($nonceKey, 1, $skew * 2)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Replay request detected.',
            ], 401);
        }

        return $next($request);
    }
}
