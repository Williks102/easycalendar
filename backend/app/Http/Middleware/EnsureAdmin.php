<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Réserve une route aux administrateurs (numéros listés dans ADMIN_PHONES). */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array($request->user()?->phone, config('auth.admin_phones'), true)) {
            return response()->json(['message' => 'Accès réservé aux administrateurs.'], 403);
        }

        return $next($request);
    }
}
