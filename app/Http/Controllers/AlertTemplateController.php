<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AlertTemplates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use JsonException;

class AlertTemplateController extends Controller
{
    public function index(AlertTemplates $templates): JsonResponse
    {
        return $this->response($templates->payload());
    }

    public function update(Request $request, AlertTemplates $templates): JsonResponse
    {
        try {
            $body = json_decode($request->getContent(), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->response(['message' => 'Informe um corpo JSON válido.'], 400);
        }

        if (! is_array($body) || array_is_list($body)) {
            return $this->response(['message' => 'Modelo de alerta inválido.'], 400);
        }

        $input = [];
        foreach (['key', 'titleTemplate', 'messageTemplate'] as $field) {
            $value = $body[$field] ?? null;
            $input[$field] = is_string($value) ? trim($value) : $value;
        }
        $validator = Validator::make($input, [
            'key' => ['required', 'string', Rule::in($templates->keys())],
            'titleTemplate' => ['required', 'string', 'max:1000'],
            'messageTemplate' => ['required', 'string', 'max:10000'],
        ]);
        if ($validator->fails()) {
            return $this->response(['message' => 'Modelo de alerta inválido.', 'errors' => $validator->errors()], 400);
        }

        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $payload = DB::transaction(function () use ($templates, $input, $user): array {
            $templates->save($input['key'], $input['titleTemplate'], $input['messageTemplate'], $user);

            return $templates->payload();
        });

        return $this->response($payload);
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }
}
