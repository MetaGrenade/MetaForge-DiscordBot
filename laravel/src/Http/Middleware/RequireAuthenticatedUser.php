<?php

namespace MetaForge\Discord\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The last line of the admin and user routes, after the middleware the host configures. A host that configures none, or still has the
 * `['api']` that earlier versions published, does not have them open to the internet. Who may use them is still the host's to say.
 */
class RequireAuthenticatedUser
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() === null) {
            abort(401, 'Unauthenticated.');
        }

        return $next($request);
    }
}
