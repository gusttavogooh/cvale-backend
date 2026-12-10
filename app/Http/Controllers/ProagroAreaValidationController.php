<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Proagro\AreaValidation;
use App\Services\Proagro\AreaValidationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ProagroAreaValidationController extends Controller
{
    public function __invoke(Request $request, AreaValidation $validation): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && in_array($user->role, User::OPERATIONAL_ROLES, true), 403, 'Perfil sem acesso à operação Proagro.');
        $operationId = $request->query('operationId');
        $operationId = is_string($operationId) ? trim($operationId) : '';
        if (! Str::isUuid($operationId)) {
            return $this->response(['message' => 'Identificador de operação inválido.'], 400);
        }

        try {
            return $this->response($validation->calculate($user, strtolower($operationId)));
        } catch (AreaValidationException $error) {
            $response = $this->response(['message' => $error->getMessage()], $error->status);
            if ($error->status === 503) {
                $response->header('Retry-After', (string) $error->retryAfterSeconds);
            }

            return $response;
        }
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }
}
