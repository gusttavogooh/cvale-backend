<?php

namespace App\Services\Weather;

use App\Exceptions\IntegrationException;

class Metar
{
    public static function catalog(array $response): array
    {
        $stations = [];
        $invalid = 0;
        foreach (WeatherValues::json($response) as $row) {
            if (is_array($row) && is_array($row['siteType'] ?? null) && ! in_array('METAR', $row['siteType'], true)) {
                continue;
            }
            $code = is_array($row) ? WeatherValues::text($row['icaoId'] ?? null, 4) : null;
            $latitude = is_array($row) ? WeatherValues::number($row['lat'] ?? null, -90, 90) : null;
            $longitude = is_array($row) ? WeatherValues::number($row['lon'] ?? null, -180, 180) : null;
            if ($code === null || ! preg_match('/\A[A-Z][A-Z0-9]{3}\z/', $code)
                || $latitude === null || $longitude === null || ! is_array($row['siteType'] ?? null)) {
                $invalid++;

                continue;
            }
            $stations[$code] = ['code' => $code, 'name' => WeatherValues::text($row['site'] ?? null, 300),
                'latitude' => $latitude, 'longitude' => $longitude];
        }
        if ($stations === []) {
            throw new IntegrationException('O cadastro METAR da NOAA não contém estações válidas.');
        }

        return ['stations' => array_values($stations), 'invalid' => $invalid];
    }

    public static function observations(array $response): array
    {
        $observations = [];
        $invalid = 0;
        foreach (WeatherValues::json($response, allowNoContent: true) as $row) {
            $code = is_array($row) ? WeatherValues::text($row['icaoId'] ?? null, 4) : null;
            $at = is_array($row) ? WeatherValues::instant($row['obsTime'] ?? null)
                ?? WeatherValues::instant($row['reportTime'] ?? null) : null;
            $raw = is_array($row) ? WeatherValues::text($row['rawOb'] ?? null, 4096) : null;
            $kind = is_array($row) ? ($row['metarType'] ?? null) : null;
            if ($code === null || ! preg_match('/\A[A-Z][A-Z0-9]{3}\z/', $code) || $at === null || $raw === null
                || ! in_array($kind, ['METAR', 'SPECI'], true)) {
                $invalid++;

                continue;
            }
            $observations[] = [
                'stationCode' => $code, 'observedAt' => $at, 'raw' => $raw, 'kind' => $kind, 'kindInferred' => false,
                'temperatureC' => WeatherValues::number($row['temp'] ?? null, -100, 65),
                'dewPointC' => WeatherValues::number($row['dewp'] ?? null, -100, 65),
                'directionDeg' => WeatherValues::number($row['wdir'] ?? null, 0, 360),
                'windKmh' => self::knots($row['wspd'] ?? null), 'gustKmh' => self::knots($row['wgst'] ?? null),
                'visibilityKm' => self::miles($row['visib'] ?? null),
                'pressureHpa' => WeatherValues::number($row['altim'] ?? null, 800, 1100),
                'weather' => WeatherValues::text($row['wxString'] ?? null, 300),
            ];
        }

        return compact('observations', 'invalid');
    }

    public static function archive(array $response): array
    {
        $lines = preg_split('/\r\n|\n|\r/', $response['body']);
        $header = null;
        $observations = [];
        $invalid = 0;
        foreach ($lines as $line) {
            if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
                continue;
            }
            $cells = str_getcsv($line, ',', '"', '');
            if ($header === null) {
                $header = array_map(fn ($value): string => strtolower(trim((string) $value, "\xEF\xBB\xBF \t")), $cells);
                if (array_diff(['station', 'valid', 'metar'], $header) !== [] || count(array_unique($header)) !== count($header)) {
                    throw new IntegrationException('O arquivo METAR do IEM não contém o cabeçalho esperado.');
                }

                continue;
            }
            $rawIndex = array_search('metar', $header, true);
            $extra = count($cells) - count($header);
            if ($extra > 0) {
                $cells = [...array_slice($cells, 0, $rawIndex),
                    implode(',', array_slice($cells, $rawIndex, $extra + 1)), ...array_slice($cells, $rawIndex + $extra + 1)];
            }
            if (count($cells) !== count($header)) {
                $invalid++;

                continue;
            }
            $row = array_combine($header, $cells);
            $code = WeatherValues::text($row['station'], 4);
            $at = WeatherValues::instant($row['valid'], 'UTC');
            $raw = WeatherValues::text($row['metar'], 4096);
            if ($code === null || ! preg_match('/\A[A-Z][A-Z0-9]{3}\z/', $code) || $at === null || $raw === null) {
                $invalid++;

                continue;
            }
            $explicitKind = preg_match('/\A(METAR|SPECI)\b/', $raw, $kind) === 1;
            $minute = (int) substr($at, 14, 2);
            $inches = WeatherValues::number($row['alti'] ?? null, 20, 35);
            $observations[] = [
                'stationCode' => $code, 'observedAt' => $at, 'raw' => $raw,
                'kind' => $explicitKind ? $kind[1] : (in_array($minute, [0, 30], true) ? 'METAR' : 'SPECI'),
                'kindInferred' => ! $explicitKind,
                'temperatureC' => self::fahrenheit($row['tmpf'] ?? null), 'dewPointC' => self::fahrenheit($row['dwpf'] ?? null),
                'directionDeg' => WeatherValues::number($row['drct'] ?? null, 0, 360),
                'windKmh' => self::knots($row['sknt'] ?? null), 'gustKmh' => self::knots($row['gust'] ?? null),
                'visibilityKm' => self::miles($row['vsby'] ?? null),
                'pressureHpa' => $inches === null ? WeatherValues::number($row['mslp'] ?? null, 800, 1100) : round($inches * 33.8638866667, 1),
                'weather' => WeatherValues::text($row['wxcodes'] ?? null, 300),
            ];
        }
        if ($header === null) {
            throw new IntegrationException('O arquivo METAR do IEM está vazio ou inválido.');
        }

        return compact('observations', 'invalid');
    }

    public static function merge(array $primary, array $archive): array
    {
        $reports = [];
        foreach ([...$primary, ...$archive] as $entry) {
            $key = $entry['stationCode'].'|'.substr($entry['observedAt'], 0, 16);
            $previous = $reports[$key] ?? null;
            $corrected = in_array('COR', array_slice(explode(' ', $entry['raw']), 0, 5), true);
            $previousCorrected = $previous !== null && in_array('COR', array_slice(explode(' ', $previous['raw']), 0, 5), true);
            if ($previous === null || $corrected || (! $previousCorrected && $entry['observedAt'] > $previous['observedAt'])) {
                if ($previous !== null && ! $previous['kindInferred']) {
                    $entry['kind'] = $previous['kind'];
                    $entry['kindInferred'] = false;
                }
                $reports[$key] = $entry;
            }
        }
        $reports = array_values($reports);
        usort($reports, fn (array $left, array $right): int => strcmp($left['observedAt'], $right['observedAt']));

        return $reports;
    }

    private static function knots(mixed $value): ?float
    {
        $number = WeatherValues::number($value, 0, 300);

        return $number === null ? null : round($number * 1.852, 1);
    }

    private static function miles(mixed $value): ?float
    {
        $number = WeatherValues::number($value, 0, 200);

        return $number === null ? null : round($number * 1.609344, 1);
    }

    private static function fahrenheit(mixed $value): ?float
    {
        $number = WeatherValues::number($value, -148, 149);

        return $number === null ? null : round(($number - 32) * 5 / 9, 1);
    }
}
