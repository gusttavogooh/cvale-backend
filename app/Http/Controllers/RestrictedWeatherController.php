<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\RestrictedWeather\CemadenStationCatalog;
use App\Services\RestrictedWeather\RestrictedWeatherAccess;
use App\Services\RestrictedWeather\RestrictedWeatherException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use JsonException;
use stdClass;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class RestrictedWeatherController extends Controller
{
    public function show(Request $request, RestrictedWeatherAccess $access): JsonResponse
    {
        return $this->withViewer($request, function () use ($request, $access): array {
            abort_unless($request->query() === [] && in_array(trim($request->getContent()), ['', '[]', '{}'], true)
                && $request->allFiles() === [], 422, 'Esta leitura aceita somente a identidade da sessão, sem parâmetros, arquivos ou corpo.');

            return $access->describe();
        });
    }

    public function cemadenStations(Request $request, CemadenStationCatalog $catalog): JsonResponse
    {
        return $this->withViewer($request, function () use ($request, $catalog): array {
            abort_unless($request->isJson() && $request->query() === [] && $request->allFiles() === []
                && strlen($request->getContent()) <= 1024, 422, 'Envie somente um código IBGE público em um pequeno objeto JSON. Não envie credenciais, dados pessoais ou geometrias.');
            try {
                $body = json_decode($request->getContent(), false, 4, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                abort(422, 'Objeto JSON inválido.');
            }
            abort_unless($body instanceof stdClass && array_keys(get_object_vars($body)) === ['municipalityCode']
                && is_string($body->municipalityCode)
                && preg_match('/\A(?:1[1-7]|2[1-9]|3[1235]|4[1-3]|5[0-3])[0-9]{5}\z/', $body->municipalityCode),
                422, 'Informe somente um código IBGE público de sete dígitos. Nenhuma credencial é aceita pelo navegador.');

            return $catalog->stations($body->municipalityCode);
        });
    }

    private function withViewer(Request $request, callable $read): JsonResponse
    {
        $viewer = null;
        try {
            $user = $request->user();
            abort_unless($user instanceof User && $user->isAccountReady()
                && in_array($user->role, User::VALID_ROLES, true), 403, 'Conta sem acesso a esta consulta.');
            abort_unless($request->header('X-Expected-User-Id') === (string) $user->getAuthIdentifier(),
                409, 'A identidade esperada é obrigatória. Atualize a sessão antes de continuar.');
            $viewer = ['id' => (string) $user->getAuthIdentifier(), 'role' => $user->role];

            return $this->response($read() + ['viewer' => $viewer]);
        } catch (RestrictedWeatherException $error) {
            $response = $this->response([
                'schema' => 'restricted-weather/error/1', 'viewer' => $viewer,
                'code' => $error->reason, 'message' => $error->getMessage(),
            ], $error->status);
            if (in_array($error->status, [429, 503], true)) {
                $response->header('Retry-After', (string) $error->retryAfterSeconds);
            }

            return $response;
        } catch (HttpExceptionInterface $error) {
            return $this->response([
                'schema' => 'restricted-weather/error/1', 'viewer' => $viewer,
                'code' => $error->getStatusCode() === 409 ? 'SESSION_IDENTITY_CHANGED' : 'RESTRICTED_QUERY_INVALID',
                'message' => $error->getMessage(),
            ], $error->getStatusCode());
        }
    }

    private function response(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status)
            ->header('Cache-Control', 'private, no-store')->header('Vary', 'Cookie, X-Expected-User-Id');
    }
}
