<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ShopifySecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (!$response instanceof Response) {
            return $response;
        }

        $shopDomain = $request->query('shop', '');

        if ($shopDomain !== '') {
            $devUrl = config('app.env') === 'local' ? config('app.admin_dev_url', 'http://localhost:5173') : null;

            $parts = [
                "frame-ancestors https://{$shopDomain}.myshopify.com https://admin.shopify.com",
                "frame-src https://{$shopDomain}.myshopify.com https://admin.shopify.com",
                "script-src 'self' https://cdn.shopify.com 'unsafe-inline'" . ($devUrl ? " {$devUrl} 'unsafe-eval'" : ''),
                "style-src 'self' https://cdn.shopify.com 'unsafe-inline'" . ($devUrl ? " {$devUrl}" : ''),
                "img-src 'self' data: https:",
                "font-src 'self' https://cdn.shopify.com data:",
                "connect-src 'self' https://*.myshopify.com https://admin.shopify.com" . ($devUrl ? " {$devUrl} ws://localhost:5173" : ''),
                "base-uri 'self'",
                "form-action 'self'",
            ];
            $csp = implode('; ', $parts);

            $response->headers->set('Content-Security-Policy', $csp);
        }

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'origin-when-cross-origin');
        $response->headers->remove('X-Powered-By');

        return $response;
    }
}
