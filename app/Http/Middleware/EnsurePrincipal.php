<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePrincipal
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->estPrincipal()) {
            return response()->json(['message' => "Action réservée à l'administrateur principal."], 403);
        }

        return $next($request);
    }
}
