<?php

namespace App\Services\RestrictedWeather;

use App\Exceptions\IntegrationException;
use App\Services\ProviderHttp;
use JsonException;
use stdClass;

class CemadenStationCatalog
{
    public function __construct(
        private readonly ProviderHttp $http,
        private readonly RestrictedWeatherAccess $access,
    ) {}

    public function stations(string $municipalityCode): array
    {
        $token = $this->access->cemadenToken();
        if (! preg_match('/\A(?:1[1-7]|2[1-9]|3[1235]|4[1-3]|5[0-3])[0-9]{5}\z/', $municipalityCode)) {
            throw new RestrictedWeatherException('RESTRICTED_QUERY_INVALID', 'Informe somente um código IBGE público de sete dígitos.', 422);
        }
        try {
            $response = $this->http->get(
                RestrictedWeatherAccess::CEMADEN_STATIONS,
                ['codibge' => $municipalityCode, 'formato' => 'JSON'],
                ['token' => $token, 'Accept-Encoding' => 'identity'],
                RestrictedWeatherAccess::MAX_BYTES,
                RestrictedWeatherAccess::TIMEOUT_SECONDS,
            );
        } catch (IntegrationException $error) {
            throw new RestrictedWeatherException('RESTRICTED_PROVIDER_UNAVAILABLE', $error->getMessage());
        }
        $status = $response['status'];
        if (in_array($status, [401, 403], true)) {
            throw new RestrictedWeatherException(
                'PROVIDER_CREDENTIAL_REJECTED',
                'O CEMADEN recusou o acesso. Verifique a autorização e o JWT diretamente com o fornecedor; nenhum login ou renovação é feito pelo aplicativo.',
            );
        }
        if ($status === 429) {
            $retry = $response['retryAfter'];
            throw new RestrictedWeatherException(
                'RESTRICTED_PROVIDER_RATE_LIMIT',
                'O fornecedor limitou as consultas. Nenhum dado foi adquirido e não há repetição automática.',
                429,
                is_string($retry) && ctype_digit($retry) ? min(300, max(5, (int) $retry)) : 30,
            );
        }
        if ($status < 200 || $status >= 300) {
            throw new RestrictedWeatherException(
                'RESTRICTED_PROVIDER_HTTP',
                "O catálogo CEMADEN respondeu HTTP {$status}. Isso não significa ausência de estações ou de chuva.",
                502,
            );
        }
        if (! preg_match('~\Aapplication/(?:json|[^;\s]+\+json)(?:;|$)~i', $response['contentType'])) {
            throw RestrictedWeatherException::contract();
        }
        try {
            $records = json_decode($response['body'], false, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw RestrictedWeatherException::contract();
        }
        if (! is_array($records)) {
            throw RestrictedWeatherException::contract();
        }
        if (count($records) > RestrictedWeatherAccess::MAX_STATIONS) {
            throw new RestrictedWeatherException(
                'RESTRICTED_PROVIDER_RESPONSE_LIMIT',
                'O catálogo excedeu o limite local de 100 estações. A resposta foi rejeitada, sem truncamento silencioso ou paginação automática.',
                502,
            );
        }
        $stations = [];
        $seen = [];
        foreach ($records as $record) {
            if (! $record instanceof stdClass
                || ! is_string($record->codestacao ?? null)
                || ! preg_match('/\A[A-Za-z0-9_-]{1,32}\z/', $record->codestacao)
                || ! is_int($record->id_tipoestacao ?? null) || $record->id_tipoestacao < 1
                || $record->id_tipoestacao > 9_007_199_254_740_991
                || ! is_string($record->nome ?? null) || mb_strlen($record->nome) > 200
                || trim($record->nome) === '' || preg_match('/[\x00-\x1f\x7f]/u', $record->nome)
                || isset($seen[$record->codestacao])) {
                throw RestrictedWeatherException::contract();
            }
            $seen[$record->codestacao] = true;
            $stations[] = [
                'code' => $record->codestacao,
                'typeId' => $record->id_tipoestacao,
                'name' => $record->nome,
            ];
        }

        return [
            'schema' => 'restricted-weather/cemaden-stations/1',
            'selection' => ['municipalityCode' => $municipalityCode],
            'source' => [
                'id' => 'cemaden-ped',
                'url' => RestrictedWeatherAccess::CEMADEN_STATIONS,
                'documentationUrl' => RestrictedWeatherAccess::CEMADEN_DOCUMENTATION,
                'documentedVersion' => '2.0.2',
                'responseSha256' => hash('sha256', $response['body']),
            ],
            'fetchedAt' => now()->utc()->toISOString(),
            'providerUpdatedAt' => null,
            'status' => $stations === [] ? 'no_stations_reported' : 'station_catalog',
            'nature' => 'station_catalog_only',
            'stations' => $stations,
            'limits' => $this->access->limits(),
            'measurementAcquired' => false,
            'automaticIngestion' => false,
        ];
    }
}
