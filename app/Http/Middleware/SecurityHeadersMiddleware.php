<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeadersMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(self), microphone=(), geolocation=()');

        if ($request->isSecure() || app()->environment('production')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        // Prevent browsers (Chrome bfcache / HTTP cache) from restoring authenticated portal pages via Back button after logout
        $adminPrefix = trim((string) config('app.admin_prefix', 'admin'), '/') ?: 'admin';
        $isPortalRoute = Auth::check() || $request->is('resident', 'resident/*', $adminPrefix, $adminPrefix . '/*');
        $isAttachment = $response instanceof BinaryFileResponse
            || str_contains(strtolower((string) $response->headers->get('Content-Disposition', '')), 'attachment');

        if ($isPortalRoute && !$isAttachment) {
            $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private');
            $response->headers->set('Pragma', 'no-cache');
            $response->headers->set('Expires', 'Sat, 01 Jan 2000 00:00:00 GMT');
        }

        return $response;
    }
}
