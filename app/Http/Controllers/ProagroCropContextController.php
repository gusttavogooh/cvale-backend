<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Proagro\CropContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ProagroCropContextController extends Controller
{
    public function __invoke(Request $request, CropContext $context): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && in_array($user->role, User::OPERATIONAL_ROLES, true), 403, 'Perfil sem acesso à operação Proagro.');

        $plotId = $request->query('plotId');
        $plotId = is_string($plotId) ? trim($plotId) : '';
        if (! Str::isUuid($plotId)) {
            return $this->response(['message' => 'Identificador de gleba inválido.'], 400);
        }
        $rawYear = $request->query('seasonYear');
        if ($rawYear !== null && ! is_string($rawYear)) {
            return $this->response(['message' => 'Ano da safra inválido: informe quatro dígitos (por exemplo, 2025).'], 400);
        }
        $year = trim($rawYear ?? '');
        if ($year !== '' && (! preg_match('/\A\d{4}\z/', $year) || (int) $year < 1974 || (int) $year > 2100)) {
            return $this->response(['message' => 'Ano da safra inválido: informe quatro dígitos (por exemplo, 2025).'], 400);
        }

        return $this->response(['cropContext' => $context->payload($user, strtolower($plotId), $year === '' ? null : (int) $year)]);
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }
}
