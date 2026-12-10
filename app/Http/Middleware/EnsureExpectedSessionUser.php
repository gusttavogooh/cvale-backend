<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureExpectedSessionUser
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $expectedUser = $request->header('X-Expected-User-Id');
        if ($expectedUser !== null && $expectedUser !== (string) $request->user()->getAuthIdentifier()) {
            return response()->json([
                'code' => 'SESSION_IDENTITY_CHANGED',
                'message' => 'A sessão foi alterada em outra aba. Atualize a página antes de continuar.',
            ], 409)->header('Cache-Control', 'private, no-store');
        }

        return $next($request);
    }
}
