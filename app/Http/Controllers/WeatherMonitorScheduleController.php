<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Weather\WeatherMonitorAutomation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use JsonException;
use stdClass;

class WeatherMonitorScheduleController extends Controller
{
    public function show(Request $request, string $operation, WeatherMonitorAutomation $automation): JsonResponse
    {
        $this->query($request);
        abort_unless($request->getContent() === '', 422, 'Esta consulta não recebe corpo de dados.');

        return $this->reply($automation->show($this->user($request), strtolower($operation)));
    }

    public function update(Request $request, string $operation, WeatherMonitorAutomation $automation): JsonResponse
    {
        $this->query($request);
        try {
            $body = json_decode($request->getContent(), flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            abort(422, 'Informe o agendamento em um objeto JSON válido.');
        }
        abort_unless($request->isJson() && $body instanceof stdClass
            && array_diff(array_keys(get_object_vars($body)), ['enabled', 'expectedRevision']) === []
            && is_bool($body->enabled ?? null) && is_int($body->expectedRevision ?? null),
            422, 'Informe somente a ativação e a revisão esperada do agendamento.');
        $input = $request->validate([
            'enabled' => ['required', 'boolean'], 'expectedRevision' => ['required', 'integer', 'min:0', 'max:2147483646'],
        ]);

        return $this->reply($automation->update($this->user($request), strtolower($operation), $input['enabled'], $input['expectedRevision']));
    }

    private function query(Request $request): void
    {
        abort_unless($request->query() === [], 422, 'Esta ação não aceita parâmetros adicionais.');
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && in_array($user->role, User::OPERATIONAL_ROLES, true), 403, 'Perfil sem acesso ao agendamento meteorológico.');

        return $user;
    }

    private function reply(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }
}
