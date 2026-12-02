<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Account and inventory pages must not be retained by shared caches. */
final class PrivateWebResponses
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');
        // Finding links can lead to public sources. Keep internal paths and query tokens private.
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        // Only successful public HTML pages belong in search results. Keep account,
        // tenant, error, and alternate text responses out without relying on robots.txt.
        $publicHtml = $request->routeIs('home', 'marketing.roadmap', 'marketing.how-it-works',
            'marketing.security', 'marketing.compare', 'marketing.comparison', 'marketing.data-sources');
        if (!$publicHtml || $response->getStatusCode() !== 200) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }

        return $response;
    }
}
