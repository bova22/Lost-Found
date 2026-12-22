<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class OptionalAuthentication
{
    public function handle(Request $request, Closure $next): Response
    {
        // Public endpoints must also recognise an owner's bearer/session when
        // reading their draft, hidden card or private photo.
        Auth::shouldUse('sanctum');
        if ($request->bearerToken() && ! Auth::guard('sanctum')->check()) {
            abort(401);
        }

        return $next($request);
    }
}
