<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sign-up and password-reset routes (registered by Fortify, so they carry no
 * throttle of their own) each send mail to an address the visitor typed.
 * Without a limit, one bot can exhaust the mailbox's sending quota or
 * flood strangers. Applies the `public-mail` limiter to POSTs on those routes.
 */
class ThrottlePublicMail
{
    private const ROUTES = ['register.store', 'password.email', 'password.update'];

    public function __construct(private readonly ThrottleRequests $throttle) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('POST') && in_array($request->route()?->getName(), self::ROUTES, true)) {
            return $this->throttle->handle($request, $next, 'public-mail');
        }

        return $next($request);
    }
}
