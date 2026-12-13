<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class VerifyCatalogWebhook
{
    /**
     * Verify HMAC-SHA256 webhook requests from eltarek-pricing:
     *  - X-Webhook-Timestamp: Unix timestamp within configured replay window
     *  - X-Webhook-Signature: "sha256=" . hash_hmac('sha256', rawBody, secret)
     */
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('services.catalog_sync.webhook_secret', '');

        if ($secret === '') {
            Log::warning('Rejected catalog sync webhook because CATALOG_WEBHOOK_SECRET is not configured.');

            return response()->json(['success' => false, 'message' => 'Webhook verification unavailable.'], 403);
        }

        $timestampHeader = trim((string) $request->header('X-Webhook-Timestamp', ''));
        $signatureHeader = trim((string) $request->header('X-Webhook-Signature', ''));

        if ($timestampHeader === '' || ! ctype_digit($timestampHeader) || $signatureHeader === '') {
            return response()->json(['success' => false, 'message' => 'Invalid webhook signature.'], 403);
        }

        $replayWindow = max(1, (int) config('services.catalog_sync.webhook_replay_window', 300));
        $timestamp = (int) $timestampHeader;
        if (abs(now()->timestamp - $timestamp) > $replayWindow) {
            Log::warning('Rejected catalog sync webhook due to timestamp outside replay window.', [
                'timestamp' => $timestamp,
                'server_time' => now()->timestamp,
            ]);

            return response()->json(['success' => false, 'message' => 'Webhook timestamp expired.'], 403);
        }

        $expectedSignature = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);
        if (! hash_equals($expectedSignature, $signatureHeader)) {
            Log::warning('Rejected catalog sync webhook due to invalid HMAC signature.');

            return response()->json(['success' => false, 'message' => 'Invalid webhook signature.'], 403);
        }

        return $next($request);
    }
}
