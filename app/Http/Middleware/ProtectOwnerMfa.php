<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ProtectOwnerMfa
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('DELETE') && $request->is('user/two-factor-authentication')) {
            abort_if($request->user()?->ownedTeams()->exists(), 403, 'Owners must keep two-step sign-in enabled.');
        }

        return $next($request);
    }
}
