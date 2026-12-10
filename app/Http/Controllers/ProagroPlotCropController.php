<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Proagro\PlotCrops;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use JsonException;

class ProagroPlotCropController extends Controller
{
    public function index(Request $request, PlotCrops $crops): JsonResponse
    {
        $user = $this->user($request);
        $operationId = $request->query('operationId');
        $operationId = is_string($operationId) ? trim($operationId) : '';
        if (! Str::isUuid($operationId)) {
            return $this->response(['message' => 'Identificador de operação inválido.'], 400);
        }

        return $this->response($crops->payload($user, strtolower($operationId)));
    }

    public function store(Request $request, PlotCrops $crops): JsonResponse
    {
        $user = $this->user($request);
        try {
            $body = json_decode($request->getContent(), flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->response(['message' => 'Informe um corpo JSON válido.'], 400);
        }

        $validated = $crops->validateChange($body);
        if (! isset($validated['change'])) {
            return $this->response($validated, 400);
        }
        $result = $crops->record($user, $validated['change']);
        if ($result['status'] === 'unchanged') {
            return $this->response([
                'message' => 'A cultura informada já é a cultura atual desta gleba.',
                'code' => 'unchanged',
            ], 409);
        }

        return $this->response($result);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && in_array($user->role, User::OPERATIONAL_ROLES, true), 403, 'Perfil sem acesso à operação Proagro.');

        return $user;
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }
}
