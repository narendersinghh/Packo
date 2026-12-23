<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Vite::useCspNonce();
        $response = $next($request);
        $dev = Vite::isRunningHot() ? ' http://localhost:5173 ws://localhost:5173' : '';

        // Only the public enquiry form sets this: the websites that may show it inside their own pages.
        $sites = $request->attributes->get('framed_by', []);

        $headers = [
            'Content-Security-Policy' => implode('; ', [
                "default-src 'self'", "script-src 'self' 'nonce-{$nonce}'{$dev}", "style-src 'self' ".($dev ? "'unsafe-inline'" : "'nonce-{$nonce}'"),
                "img-src 'self' data: blob:", "font-src 'self'", "connect-src 'self'{$dev}", "object-src 'none'", "base-uri 'none'",
                "form-action 'self'", 'frame-ancestors '.($sites ? implode(' ', $sites) : "'none'"),
            ]),
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'same-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
            'Cross-Origin-Opener-Policy' => 'same-origin',
        ];
        if ($request->isSecure()) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }
        if ($sites) {
            unset($headers['X-Frame-Options']); // It cannot name websites; the rule above does.
        }
        foreach ($headers as $name => $value) {
            $response->headers->set($name, $value);
        }
        if ($request->user() || $request->is('q/*')) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
