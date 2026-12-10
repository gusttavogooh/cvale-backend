<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAccountReady
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->isAccountReady()) {
            return response()->json(['message' => 'Conta inativa, não aprovada ou com e-mail não confirmado.'], 403);
        }

        return $next($request);
    }
}
