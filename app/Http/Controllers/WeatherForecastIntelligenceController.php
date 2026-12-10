<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Proagro\AreaValidationException;
use App\Services\Proagro\OpenMeteoBudget;
use App\Services\Proagro\WeatherForecastException;
use App\Services\Weather\ForecastIntelligence;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class WeatherForecastIntelligenceController extends Controller
{
    public function show(Request $request, OpenMeteoBudget $budget): JsonResponse
    {
        $this->operationalUser($request);
        abort_unless($request->getQueryString() === null, 422, 'Esta consulta não recebe parâmetros.');
        try {
            $enabled = $budget->settings() !== null;

            return $this->response([
                'enabled' => $enabled, 'availability' => 'not_checked',
                'message' => $enabled ? null : OpenMeteoBudget::UNAVAILABLE,
                'horizons' => ForecastIntelligence::HORIZONS,
                'maxAreas' => ForecastIntelligence::MAX_AREAS, 'maxCells' => ForecastIntelligence::MAX_CELLS,
            ]);
        } catch (WeatherForecastException $error) {
            return $this->response(['message' => $error->getMessage()], $error->status, $error->retryAfterSeconds);
        }
    }

    public function __invoke(Request $request, ForecastIntelligence $weather): JsonResponse
    {
        $body = $request->json()->all();
        abort_unless($request->isJson() && $request->getQueryString() === null
            && count($body) === 2 && array_diff(array_keys($body), ['areas', 'days']) === [],
            422, 'Informe apenas o horizonte e os identificadores das áreas em JSON.');
        $input = $request->validate([
            'days' => ['required', 'integer:strict', Rule::in(ForecastIntelligence::HORIZONS)],
            'areas' => ['required', 'array', 'list', 'min:1', 'max:'.ForecastIntelligence::MAX_AREAS],
            'areas.*' => ['required', 'array:id'],
            'areas.*.id' => ['required', 'string', 'distinct:ignore_case', 'max:100', 'regex:/\A(?:proagro-)?[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z/'],
        ]);
        $user = $this->operationalUser($request);
        try {
            $result = $weather->forecast($user, array_map(strtolower(...), array_column($input['areas'], 'id')), $input['days']);

            return $this->response($result['body'], $result['status'], $result['retryAfter']);
        } catch (AreaValidationException|WeatherForecastException $error) {
            return $this->response(['message' => $error->getMessage()], $error->status, $error->retryAfterSeconds);
        }
    }

    private function response(array $body, int $status = 200, ?int $retryAfter = null): JsonResponse
    {
        $response = response()->json($body, $status)->header('Cache-Control', 'private, no-store');
        if ($retryAfter !== null && in_array($status, [429, 503], true)) {
            $response->header('Retry-After', (string) $retryAfter);
        }

        return $response;
    }

    private function operationalUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->isAccountReady()
            && in_array($user->role, User::OPERATIONAL_ROLES, true), 403, 'Perfil sem acesso à previsão operacional.');

        return $user;
    }
}
