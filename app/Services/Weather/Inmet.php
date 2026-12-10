<?php

namespace App\Services\Weather;

use App\Exceptions\IntegrationException;
use App\Services\Proagro\NormalizedText;

class Inmet
{
    public static function catalog(array $response): array
    {
        $stations = [];
        $invalid = 0;
        foreach (WeatherValues::json($response) as $row) {
            $code = is_array($row) ? WeatherValues::text($row['CD_ESTACAO'] ?? null, 30) : null;
            $latitude = is_array($row) ? WeatherValues::number($row['VL_LATITUDE'] ?? null, -90, 90) : null;
            $longitude = is_array($row) ? WeatherValues::number($row['VL_LONGITUDE'] ?? null, -180, 180) : null;
            if ($code === null || $latitude === null || $longitude === null) {
                $invalid++;

                continue;
            }
            $stations[$code] = [
                'code' => $code, 'name' => WeatherValues::text($row['DC_NOME'] ?? null, 300),
                'latitude' => $latitude, 'longitude' => $longitude,
                'situation' => WeatherValues::text($row['CD_SITUACAO'] ?? null, 100),
            ];
        }
        if ($stations === []) {
            throw new IntegrationException('O catálogo INMET não contém estações válidas.');
        }

        return ['stations' => array_values($stations), 'invalid' => $invalid];
    }

    public static function warnings(array $response): array
    {
        $payload = WeatherValues::json($response, list: false);
        if ((! isset($payload['hoje']) || ! is_array($payload['hoje']) || ! array_is_list($payload['hoje']))
            && (! isset($payload['futuro']) || ! is_array($payload['futuro']) || ! array_is_list($payload['futuro']))) {
            throw new IntegrationException('A lista de avisos ativos do INMET está em formato inesperado.');
        }
        $records = [];
        $invalid = 0;
        foreach (['hoje', 'futuro'] as $list) {
            if (! array_key_exists($list, $payload)) {
                continue;
            }
            if (! is_array($payload[$list]) || ! array_is_list($payload[$list])) {
                $invalid++;

                continue;
            }
            foreach ($payload[$list] as $row) {
                if (is_array($row) && in_array($row['encerrado'] ?? false, [true, 1, '1'], true)) {
                    continue;
                }
                $id = is_array($row) && (is_string($row['id'] ?? null) || is_int($row['id'] ?? null)) ? (string) $row['id'] : '';
                $onset = is_array($row) ? self::localInstant($row['data_inicio'] ?? null, $row['hora_inicio'] ?? null) : null;
                $expires = is_array($row) ? self::localInstant($row['data_fim'] ?? null, $row['hora_fim'] ?? null) : null;
                $event = is_array($row) ? WeatherValues::text($row['descricao'] ?? null, 1000) : null;
                $geocodes = is_array($row) && is_string($row['geocodes'] ?? null) ? $row['geocodes'] : '';
                $municipalities = is_array($row) && is_string($row['municipios'] ?? null) ? $row['municipios'] : '';
                preg_match_all('/(?<![0-9])[0-9]{7}(?![0-9])/', $geocodes, $codes);
                preg_match_all('/\(([0-9]{7})\)/', $municipalities, $fallbackCodes);
                $codes = array_values(array_unique([...$codes[0], ...$fallbackCodes[1]]));
                if (! preg_match('/\A[0-9]{1,20}\z/', $id) || (int) $id <= 0 || $onset === null || $expires === null
                    || $onset >= $expires || $event === null || $codes === []) {
                    $invalid++;

                    continue;
                }
                [$severity, $capSeverity] = match (NormalizedText::key(is_string($row['severidade'] ?? null) ? $row['severidade'] : '')) {
                    'perigo potencial', 'moderate' => ['Perigo Potencial', 'Moderate'],
                    'perigo', 'severe' => ['Perigo', 'Severe'],
                    'grande perigo', 'extreme' => ['Grande Perigo', 'Extreme'],
                    default => ['Não classificado', 'Unknown'],
                };
                $records[$id] = [
                    'codes' => $codes,
                    'warning' => [
                        'provider' => 'INMET', 'id' => $id, 'identifier' => WeatherValues::text($row['codigo'] ?? null, 500) ?? '',
                        'event' => $event, 'severity' => $severity, 'capSeverity' => $capSeverity, 'msgType' => 'Alert',
                        'sentAt' => null, 'onset' => $onset, 'expires' => $expires,
                        'description' => self::textOf($row['riscos'] ?? null) ?? $event,
                        'instruction' => self::textOf($row['instrucoes'] ?? null),
                        'url' => 'https://avisos2.inmet.gov.br/'.$id,
                    ],
                ];
            }
        }

        return ['records' => array_values($records), 'invalid' => $invalid];
    }

    private static function localInstant(mixed $date, mixed $time): ?string
    {
        if (! is_string($date) || ! is_string($time)
            || ! preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}/', $date)
            || ! preg_match('/\A[0-9]{2}:[0-9]{2}/', $time)) {
            return null;
        }

        return WeatherValues::instant(substr($date, 0, 10).'T'.substr($time, 0, 5).':00', 'America/Sao_Paulo');
    }

    private static function textOf(mixed $value): ?string
    {
        if (is_array($value) && array_is_list($value)) {
            $value = implode(' ', array_filter($value, is_string(...)));
        }

        return WeatherValues::text($value, 20000);
    }
}
