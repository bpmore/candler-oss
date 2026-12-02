<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureOwnerMfa
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->requiresOwnerMfa()) {
            return redirect()->route('security.edit')->with('status', 'Owners must set up two-step sign-in before using Candler.');
        }

        return $next($request);
    }
}
