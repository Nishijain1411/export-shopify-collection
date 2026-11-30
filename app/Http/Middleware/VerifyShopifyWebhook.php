<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class VerifyShopifyWebhook
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $hmacHeader = $request->header('X-Shopify-Hmac-Sha256');

        if (empty($hmacHeader)) {
            Log::warning('Shopify webhook rejected: Missing X-Shopify-Hmac-Sha256 header', [
                'ip' => $request->ip(),
            ]);
            abort(401, 'Missing Shopify HMAC signature header.');
        }

        $secret = config('services.shopify.webhook_secret');

        if (empty($secret)) {
            Log::error('Shopify webhook secret is not configured (SHOPIFY_WEBHOOK_SECRET).');
            abort(500, 'Webhook secret not configured on server.');
        }

        $rawPayload = $request->getContent();
        $calculatedHmac = base64_encode(hash_hmac('sha256', $rawPayload, $secret, true));

        if (!hash_equals($calculatedHmac, (string) $hmacHeader)) {
            Log::warning('Shopify webhook rejected: Invalid HMAC signature', [
                'ip' => $request->ip(),
                'topic' => $request->header('X-Shopify-Topic'),
            ]);
            abort(401, 'Invalid Shopify webhook signature.');
        }

        return $next($request);
    }
}
