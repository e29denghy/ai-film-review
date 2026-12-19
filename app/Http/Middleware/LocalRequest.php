<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class LocalRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->isSecure() || in_array($request->getHost(), ['localhost', '127.0.0.1', '[::1]'], true), 403, '请通过 localhost 或 HTTPS 访问。');
        if (! $request->isMethodSafe()) {
            abort_if($request->allFiles() || (int) $request->header('Content-Length') > 262144, 413);
            if (! $request->is('login', 'logout')) {
                abort_unless($request->isJson(), 415);
                abort_if($request->query() || strlen($request->getContent()) > 262144, 422);
                $request->headers->set('Accept', 'application/json');
            }
        }
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Permissions-Policy', 'camera=(), display-capture=(), microphone=(self)');

        return $response;
    }
}
