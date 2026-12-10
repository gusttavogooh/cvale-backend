<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAllowedOrigin
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('api/*', 'sanctum/csrf-cookie')) {
            $origin = $request->headers->get('Origin');

            if ($origin !== null && $origin !== '' && ! in_array($origin, config('cors.allowed_origins', []), true)) {
                return response()->json(['message' => 'Origem nao permitida.'], 403);
            }
        }

        return $next($request);
    }
}
