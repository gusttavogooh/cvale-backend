<?php

use App\Http\Middleware\EnsureAllowedOrigin;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(EnsureAllowedOrigin::class);
        $middleware->statefulApi();
        $middleware->web(append: [AuthenticateSession::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        $exceptions->render(function (QueryException $error, Request $request): ?JsonResponse {
            if (! $request->isMethod('DELETE')
                || ! $request->is('api/proagro/operations', 'api/superadmin/users/*')) {
                return null;
            }
            $driverCode = $error->errorInfo[1] ?? null;
            $detail = $error->errorInfo[2] ?? null;
            $protectedReference = in_array($driverCode, [1451, '1451', 787, '787'], true)
                || (in_array($driverCode, [19, '19'], true) && is_string($detail)
                    && str_contains($detail, 'FOREIGN KEY constraint failed'));
            if (! $protectedReference) {
                return null;
            }

            return response()->json([
                'message' => 'Este cadastro possui registros privados vinculados e deve ser preservado.',
                'code' => 'PRIVATE_EVIDENCE_RETENTION_HOLD',
            ], 409, ['Cache-Control' => 'no-store, private']);
        });
    })->create();
