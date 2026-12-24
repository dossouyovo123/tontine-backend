<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePasswordChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->must_change_password) {
            return response()->json([
                'message'              => 'Changez votre mot de passe provisoire pour continuer.',
                'must_change_password' => true,
            ], 403);
        }

        return $next($request);
    }
}
