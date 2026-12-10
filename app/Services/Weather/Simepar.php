<?php

namespace App\Services\Weather;

use App\Exceptions\IntegrationException;

class Simepar
{
    public static function catalog(array $response): array
    {
        $stations = [];
        $invalid = 0;
        foreach (WeatherValues::json($response) as $row) {
            $code = is_array($row) && (is_int($row['codigo'] ?? null) || is_string($row['codigo'] ?? null))
                ? (string) $row['codigo'] : '';
            $latitude = is_array($row) ? WeatherValues::number($row['latitude'] ?? null, -90, 90) : null;
            $longitude = is_array($row) ? WeatherValues::number($row['longitude'] ?? null, -180, 180) : null;
            if (! preg_match('/\A[A-Za-z0-9_-]{1,40}\z/', $code) || $latitude === null || $longitude === null
                || ($latitude === 0.0 && $longitude === 0.0)) {
                $invalid++;

                continue;
            }
            $stations[$code] = [
                'code' => $code, 'name' => WeatherValues::text($row['nome'] ?? null, 300),
                'latitude' => $latitude, 'longitude' => $longitude,
            ];
        }
        if ($stations === []) {
            throw new IntegrationException('O cadastro Simepar/IAT não contém estações válidas.');
        }

        return ['stations' => array_values($stations), 'invalid' => $invalid];
    }

    public static function readings(array $response): array
    {
        $readings = [];
        $invalid = 0;
        foreach (WeatherValues::json($response) as $row) {
            if (is_array($row) && in_array($row['sensorId'] ?? null, [7, '7'], true) === false
                && (is_int($row['sensorId'] ?? null) || is_string($row['sensorId'] ?? null))) {
                continue;
            }
            $code = is_array($row) && (is_int($row['estacaoId'] ?? null) || is_string($row['estacaoId'] ?? null))
                ? (string) $row['estacaoId'] : '';
            $at = is_array($row) ? WeatherValues::instant($row['datahora'] ?? null, 'America/Sao_Paulo') : null;
            $value = is_array($row) ? WeatherValues::number($row['leitura'] ?? null, 0, 500) : null;
            if (! preg_match('/\A[A-Za-z0-9_-]{1,40}\z/', $code) || $at === null || $value === null
                || ! in_array($row['sensorId'] ?? null, [7, '7'], true)) {
                $invalid++;

                continue;
            }
            $key = $code.'|'.$at;
            if (array_key_exists($key, $readings)) {
                if ($readings[$key] !== null && $readings[$key]['value'] !== $value) {
                    $readings[$key] = null;
                    $invalid++;
                }

                continue;
            }
            $readings[$key] = ['stationCode' => $code, 'at' => $at, 'value' => $value];
        }

        return ['readings' => array_values(array_filter($readings, fn ($reading): bool => $reading !== null)), 'invalid' => $invalid];
    }
}
