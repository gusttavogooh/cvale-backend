<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Integrations\CommercialProviderReadiness;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class CommercialProviderReadinessController extends Controller
{
    public function __invoke(Request $request, CommercialProviderReadiness $readiness): JsonResponse
    {
        $viewer = $request->user();
        if (! $viewer instanceof User || $viewer->role !== 'superadmin' || ! $viewer->isAccountReady()) {
            return $this->json(['message' => 'O diagnóstico local é exclusivo do superadmin.'], 403);
        }
        if ($request->getContent() !== '' || $request->server('QUERY_STRING', '') !== '') {
            return $this->json([
                'code' => 'COMMERCIAL_READINESS_INVALID_QUERY',
                'message' => 'O diagnóstico local aceita somente GET sem corpo ou parâmetros. Não executa testes remotos.',
            ], 422);
        }
        try {
            return $this->json(['viewerId' => (string) $viewer->getAuthIdentifier(), ...$readiness->report()]);
        } catch (Throwable) {
            return $this->json([
                'code' => 'COMMERCIAL_READINESS_UNAVAILABLE',
                'message' => 'Não foi possível concluir o diagnóstico local. Nenhum fornecedor foi consultado.',
            ], 503);
        }
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)
            ->header('Cache-Control', 'private, no-store')->header('Vary', 'Cookie, X-Expected-User-Id');
    }
}
