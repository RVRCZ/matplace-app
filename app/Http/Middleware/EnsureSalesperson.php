<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Route guard `sales`: the offers area (docs/W.md section 17) is a salesperson's or an admin's; a guest signs in first, anybody else gets 403. */
class EnsureSalesperson
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return redirect()->guest(route('login'));
        }
        abort_unless($user->canSell(), 403);

        return $next($request);
    }
}
