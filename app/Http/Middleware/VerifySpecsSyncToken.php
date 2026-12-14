<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class VerifySpecsSyncToken
{
    /**
     * Authenticate pushed specs sync requests using a constant-time comparison against
     * `config('services.specs_sync.token')` via `Authorization: Bearer <token>` or
     * `X-Specs-Export-Token`. Fails closed when no token is configured.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $expectedToken = trim((string) config('services.specs_sync.token', ''));

        if ($expectedToken === '') {
            Log::warning('Rejected specs push sync because SPECS_EXPORT_API_TOKEN is not configured.');

            return response()->json([
                'success' => false,
                'message' => 'Specs sync token is not configured.',
            ], 403);
        }

        $providedToken = trim((string) ($request->bearerToken() ?: $request->header('X-Specs-Export-Token', '')));

        if ($providedToken === '') {
            return response()->json([
                'success' => false,
                'message' => 'Missing specs sync token.',
            ], 401);
        }

        if (! hash_equals($expectedToken, $providedToken)) {
            Log::warning('Rejected specs push sync due to invalid token.');

            return response()->json([
                'success' => false,
                'message' => 'Invalid specs sync token.',
            ], 403);
        }

        return $next($request);
    }
}
