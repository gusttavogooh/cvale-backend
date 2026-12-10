<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Proagro\WeatherForecastException;
use App\Services\Weather\WeatherMonitorJobs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use JsonException;
use stdClass;

class WeatherMonitorController extends Controller
{
    public function index(Request $request, WeatherMonitorJobs $monitor): JsonResponse
    {
        $this->query($request, ['operationId']);
        $input = $request->validate(['operationId' => ['sometimes', 'nullable', 'uuid']]);

        return $this->run(fn (): array => $monitor->lookup($this->user($request), $this->id($input['operationId'] ?? null)));
    }

    public function store(Request $request, WeatherMonitorJobs $monitor): JsonResponse
    {
        $this->body($request, ['operationId']);
        $input = $request->validate(['operationId' => ['sometimes', 'nullable', 'uuid']]);

        return $this->run(fn (): array => $monitor->create($this->user($request), $this->id($input['operationId'] ?? null)));
    }

    public function show(Request $request, string $id, WeatherMonitorJobs $monitor): JsonResponse
    {
        $this->query($request, ['operationId', 'offset', 'limit']);
        $input = $request->validate([
            'operationId' => ['sometimes', 'nullable', 'uuid'],
            'offset' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->run(fn (): array => $monitor->detail($this->user($request), strtolower($id),
            $this->id($input['operationId'] ?? null), (int) ($input['offset'] ?? 0), (int) ($input['limit'] ?? 20)));
    }

    public function process(Request $request, string $id, WeatherMonitorJobs $monitor): JsonResponse
    {
        $this->query($request, ['plotId']);
        abort_unless(in_array(trim($request->getContent()), ['', '{}', '[]', 'null'], true), 422, 'Esta ação não recebe um corpo de dados.');
        $input = $request->validate(['plotId' => ['sometimes', 'uuid']]);

        return $this->run(fn (): array => $monitor->process($this->user($request), strtolower($id), $this->id($input['plotId'] ?? null)));
    }

    public function retry(Request $request, string $id, WeatherMonitorJobs $monitor): JsonResponse
    {
        $this->body($request, ['plotId']);
        $input = $request->validate(['plotId' => ['sometimes', 'nullable', 'uuid']]);

        return $this->run(fn (): array => $monitor->retry($this->user($request), strtolower($id), $this->id($input['plotId'] ?? null)));
    }

    private function query(Request $request, array $fields): void
    {
        abort_unless(array_diff(array_keys($request->query()), $fields) === [], 422, 'Parâmetros de monitoramento não reconhecidos.');
    }

    private function body(Request $request, array $fields): void
    {
        $this->query($request, []);
        try {
            $body = json_decode($request->getContent(), flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            abort(422, 'Informe os identificadores em um objeto JSON válido.');
        }
        abort_unless($request->isJson() && $body instanceof stdClass && array_diff(array_keys(get_object_vars($body)), $fields) === [],
            422, 'Informe somente os identificadores permitidos em JSON.');
    }

    private function id(?string $value): ?string
    {
        return $value === null ? null : strtolower($value);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && in_array($user->role, User::OPERATIONAL_ROLES, true), 403, 'Perfil sem acesso ao monitoramento da carteira.');

        return $user;
    }

    private function run(callable $action): JsonResponse
    {
        try {
            return response()->json($action())->header('Cache-Control', 'private, no-store');
        } catch (WeatherForecastException $error) {
            return response()->json(['message' => $error->getMessage()], $error->status)
                ->header('Cache-Control', 'private, no-store')->header('Retry-After', (string) $error->retryAfterSeconds);
        }
    }
}
