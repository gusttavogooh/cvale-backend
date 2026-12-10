<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Proagro\DeclaredProductivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use JsonException;

class ProagroProductivityController extends Controller
{
    public function index(Request $request, DeclaredProductivity $productivity): JsonResponse
    {
        $user = $this->user($request);
        $operationId = $request->query('operationId');
        $operationId = is_string($operationId) ? trim($operationId) : '';
        if (! Str::isUuid($operationId)) {
            return $this->response(['message' => 'Identificador de operação inválido.'], 400);
        }

        return $this->response($productivity->payload($user, strtolower($operationId)));
    }

    public function store(Request $request, DeclaredProductivity $productivity): JsonResponse
    {
        $user = $this->user($request);
        $content = $request->getContent();
        if (strlen($content) > 2048) {
            return $this->response(['message' => 'O corpo da requisição é grande demais.'], 413);
        }
        try {
            $body = json_decode($content, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->response(['message' => 'Informe um corpo JSON válido.'], 400);
        }
        $validated = $productivity->validateInput($body);
        if (isset($validated['issues'])) {
            return $this->invalid($validated['issues']);
        }
        $result = $productivity->save($user, $validated['input']);
        if (isset($result['issues'])) {
            return $this->invalid($result['issues']);
        }

        return $this->response($result);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && in_array($user->role, User::OPERATIONAL_ROLES, true), 403, 'Perfil sem acesso à operação Proagro.');

        return $user;
    }

    private function invalid(array $issues): JsonResponse
    {
        return $this->response(['message' => $issues[0]['message'], 'issues' => $issues], 400);
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }
}
