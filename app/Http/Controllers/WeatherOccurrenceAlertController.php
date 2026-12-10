<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Weather\WeatherOccurrenceAlerts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use JsonException;
use stdClass;

class WeatherOccurrenceAlertController extends Controller
{
    public function index(Request $request, WeatherOccurrenceAlerts $occurrences): JsonResponse
    {
        abort_unless($request->query() === [], 422, 'Esta consulta não recebe filtros.');
        $user = $this->user($request);
        $feed = $occurrences->feed($user);

        return $this->response([
            'format' => WeatherOccurrenceAlerts::FORMAT, 'viewerId' => (string) $user->getKey(),
            'alerts' => $feed['alerts'], 'coverage' => [$feed['coverage']],
        ]);
    }

    public function reconcile(Request $request, WeatherOccurrenceAlerts $occurrences): JsonResponse
    {
        $body = $this->body($request, ['jobId']);
        abort_if(isset($body->jobId) && ! is_string($body->jobId), 422, 'Identificador de verificação inválido.');
        $input = $request->validate(['jobId' => ['sometimes', 'uuid']]);

        return $this->response($occurrences->reconcile($this->user($request),
            isset($input['jobId']) ? strtolower($input['jobId']) : null));
    }

    public function review(Request $request, string $id, WeatherOccurrenceAlerts $occurrences): JsonResponse
    {
        $body = $this->body($request, ['status', 'expectedRevision']);
        abort_unless(is_int($body->expectedRevision ?? null) && $body->expectedRevision > 0
            && is_string($body->status ?? null) && in_array($body->status, ['open', 'acknowledged'], true),
            422, 'Informe o estado de revisão e a revisão inteira atual do indício.');

        return $this->response($occurrences->review($this->user($request), strtolower($id), $body->status, $body->expectedRevision));
    }

    private function body(Request $request, array $fields): stdClass
    {
        abort_unless($request->query() === [], 422, 'Esta ação não recebe parâmetros na URL.');
        try {
            $body = json_decode($request->getContent(), flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            abort(422, 'Informe um objeto JSON válido.');
        }
        abort_unless($request->isJson() && $body instanceof stdClass
            && array_diff(array_keys(get_object_vars($body)), $fields) === [],
            422, 'Informe somente os campos permitidos em um objeto JSON.');

        return $body;
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && in_array($user->role, User::OPERATIONAL_ROLES, true), 403, 'Indícios privados disponíveis somente ao importador.');

        return $user;
    }

    private function response(array $value): JsonResponse
    {
        return response()->json($value)->header('Cache-Control', 'private, no-store');
    }
}
