<?php

namespace App\Http\Middleware;

use App\Support\TrustedProxies;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class TrustConfiguredProxies
{
    public function handle(Request $request, Closure $next): Response
    {
        Request::setTrustedProxies(
            TrustedProxies::parse(config('app.trusted_proxies')),
            Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO,
        );

        return $next($request);
    }
}
