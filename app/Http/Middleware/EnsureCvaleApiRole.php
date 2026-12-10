<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureCvaleApiRole
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user() instanceof User || ! in_array($request->user()->role, User::INTEGRATION_PORTAL_ROLES, true)) {
            return response()->json(['message' => 'Este perfil não tem acesso ao portal de integração.'], 403);
        }

        return $next($request);
    }
}
