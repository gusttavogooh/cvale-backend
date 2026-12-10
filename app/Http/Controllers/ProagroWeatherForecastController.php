<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Proagro\AreaValidationException;
use App\Services\Proagro\WeatherForecast;
use App\Services\Proagro\WeatherForecastException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ProagroWeatherForecastController extends Controller
{
    public function show(Request $request, WeatherForecast $forecast): JsonResponse
    {
        $user = $this->user($request);
        $parts = explode('&', (string) $request->server('QUERY_STRING', ''));
        if (count($parts) !== 1 || ! preg_match('/\AplotId=([^&]+)\z/', $parts[0], $match)) {
            return $this->response(['message' => 'Informe apenas o identificador da gleba.'], 400);
        }
        $plotId = urldecode($match[1]);
        if (! Str::isUuid($plotId)) {
            return $this->response(['message' => 'Identificador de gleba inválido.'], 400);
        }

        return $this->consult(fn (): array => $forecast->show($user, strtolower($plotId)));
    }

    public function store(Request $request, WeatherForecast $forecast): JsonResponse
    {
        $user = $this->user($request);
        $input = $request->json()->all();
        if (! $request->isJson() || $request->getQueryString() !== null
            || array_keys($input) !== ['plotId'] || ! is_string($input['plotId'])
            || ! Str::isUuid($input['plotId'])) {
            return $this->response(['message' => 'Informe apenas o identificador da gleba em JSON.'], 400);
        }

        return $this->consult(fn (): array => $forecast->update($user, strtolower($input['plotId'])));
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && in_array($user->role, User::OPERATIONAL_ROLES, true), 403, 'Perfil sem acesso à operação Proagro.');

        return $user;
    }

    private function consult(callable $fetch): JsonResponse
    {
        try {
            return $this->response($fetch());
        } catch (AreaValidationException|WeatherForecastException $error) {
            $response = $this->response(['message' => $error->getMessage()], $error->status);
            if (in_array($error->status, [429, 503], true)) {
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
