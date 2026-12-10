<?php

namespace App\Services\Weather;

use App\Exceptions\IntegrationException;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Str;

class OfficialWeatherHistoryData
{
    public const FIELDS = [
        'temperatureC' => ['TEMPERATURA DO AR', '°C', -50, 60, 1],
        'rainMm' => ['PRECIPITACAO TOTAL', 'mm', 0, 500, 1],
        'humidityPct' => ['UMIDADE RELATIVA DO AR', '%', 0, 100, 1],
        'windKmh' => ['VENTO, VELOCIDADE HORARIA', 'km/h', 0, 150, 3.6],
        'gustKmh' => ['VENTO, RAJADA MAXIMA', 'km/h', 0, 150, 3.6],
        'pressureHpa' => ['PRESSAO ATMOSFERICA AO NIVEL DA ESTACAO', 'hPa', 300, 1100, 1],
    ];

    private const HEADER_UNITS = [
        'temperatureC' => '/\(C\)\z/', 'rainMm' => '/\(MM\)\z/', 'humidityPct' => '/\(%\)\z/',
        'windKmh' => '~\(M/S\)\z~', 'gustKmh' => '~\(M/S\)\z~', 'pressureHpa' => '/\((?:MB|HPA)\)\z/',
    ];

    public function read(array $acquired, array $area, array $selection): array
    {
        $body = $acquired['body'];
        $text = mb_check_encoding($body, 'UTF-8') ? $body : mb_convert_encoding($body, 'UTF-8', 'ISO-8859-1');
        if (substr_count($text, "\n") > 20000 || substr_count($text, "\r") > 20000) {
            throw new IntegrationException('O CSV INMET excede o limite de linhas para um ano de registros horários.');
        }
        $lines = preg_split('/\r\n|\n|\r/', $text);
        $metadata = [];
        $columns = [];
        $headerIndex = null;
        foreach (array_slice($lines, 0, 30, true) as $index => $line) {
            $cells = str_getcsv($line, ';', '"', '');
            $key = $this->key($cells[0] ?? '');
            if (str_starts_with($key, 'DATA') && str_starts_with($this->key($cells[1] ?? ''), 'HORA')) {
                $headerIndex = $index;
                foreach (self::FIELDS as $field => $definition) {
                    $matches = array_keys(array_filter($cells, fn (?string $cell): bool => str_starts_with($this->key($cell ?? ''), $definition[0])
                        && preg_match(self::HEADER_UNITS[$field], $this->key($cell ?? '')) === 1));
                    if (count($matches) === 1) {
                        $columns[$field] = $matches[0];
                    }
                }
                break;
            }
            if (str_ends_with($key, ':')) {
                $metadata[rtrim($key, ':')] = trim($cells[1] ?? '');
            }
        }
        $latitude = $this->decimal($metadata['LATITUDE'] ?? '', -90, 90)[0];
        $longitude = $this->decimal($metadata['LONGITUDE'] ?? '', -180, 180)[0];
        $code = $metadata['CODIGO (WMO)'] ?? '';
        $name = WeatherValues::text($metadata['ESTACAO'] ?? null, 300);
        if ($headerIndex === null || count($columns) !== count(self::FIELDS)
            || $code !== $acquired['stationCode'] || $name === null || $latitude === null || $longitude === null) {
            throw new IntegrationException('O CSV INMET não contém os cabeçalhos e a identificação de estação esperados.');
        }
        $nearby = WeatherValues::nearby([[
            'code' => $code, 'name' => $name, 'latitude' => $latitude, 'longitude' => $longitude,
            'elevationM' => $this->decimal($metadata['ALTITUDE'] ?? '', -500, 9000)[0],
        ]], $area['latitude'], $area['longitude'], 60, 1);
        if ($nearby === []) {
            throw new IntegrationException('As coordenadas do CSV INMET não confirmam uma estação em até 60 km da gleba.', 422);
        }
        $from = new DateTimeImmutable($selection['fromDate'].'T00:00:00Z');
        $until = (new DateTimeImmutable($selection['toDate'].'T00:00:00Z'))->modify('+1 day');
        $records = [];
        $duplicateRows = 0;
        $invalidRows = 0;
        foreach (array_slice($lines, $headerIndex + 1) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = str_getcsv($line, ';', '"', '');
            $at = $this->instant($cells[0] ?? '', $cells[1] ?? '');
            if ($at === null) {
                $invalidRows++;

                continue;
            }
            if ($at < $from || $at >= $until) {
                continue;
            }
            $stamp = $at->format('Y-m-d\TH:i:s\Z');
            $values = [];
            $quality = [];
            foreach (self::FIELDS as $field => $definition) {
                [$value, $state] = $this->decimal($cells[$columns[$field]] ?? '', $definition[2], $definition[3]);
                $values[$field] = $value === null ? null : round($value * $definition[4], 3);
                $quality[$field] = $state;
            }
            if (isset($records[$stamp])) {
                $duplicateRows++;
                foreach (self::FIELDS as $field => $_) {
                    if ($records[$stamp]['values'][$field] !== $values[$field] || $records[$stamp]['quality'][$field] !== $quality[$field]) {
                        $records[$stamp]['values'][$field] = null;
                        $records[$stamp]['quality'][$field] = 'conflict';
                    }
                }
            } else {
                $records[$stamp] = ['at' => $stamp, 'recorded' => true, 'values' => $values, 'quality' => $quality];
            }
        }
        $hours = [];
        $gaps = [];
        $counts = ['expectedHours' => 0, 'receivedHours' => count($records), 'usableHours' => 0, 'missingHours' => 0,
            'missingValues' => 0, 'invalidValues' => 0, 'conflictValues' => 0, 'duplicateRows' => $duplicateRows, 'invalidRows' => $invalidRows];
        $gapIndex = null;
        for ($at = $from; $at < $until; $at = $at->modify('+1 hour')) {
            $stamp = $at->format('Y-m-d\TH:i:s\Z');
            $row = $records[$stamp] ?? [
                'at' => $stamp, 'recorded' => false, 'values' => array_fill_keys(array_keys(self::FIELDS), null),
                'quality' => array_fill_keys(array_keys(self::FIELDS), 'missing'),
            ];
            $counts['expectedHours']++;
            $counts['usableHours'] += count(array_filter($row['quality'], fn (string $quality): bool => $quality === 'reported')) > 0 ? 1 : 0;
            foreach ($row['quality'] as $quality) {
                if ($quality !== 'reported') {
                    $counts['missingValues']++;
                }
                $counts['invalidValues'] += $quality === 'invalid' ? 1 : 0;
                $counts['conflictValues'] += $quality === 'conflict' ? 1 : 0;
            }
            if (! $row['recorded']) {
                $counts['missingHours']++;
                if ($gapIndex === null) {
                    $gaps[] = ['from' => $stamp, 'to' => $stamp, 'hours' => 1];
                    $gapIndex = array_key_last($gaps);
                } else {
                    $gaps[$gapIndex]['to'] = $stamp;
                    $gaps[$gapIndex]['hours']++;
                }
            } else {
                $gapIndex = null;
            }
            $hours[] = $row;
        }
        $publishedThrough = null;
        if (preg_match('/_A_([0-9]{2})-([0-9]{2})-([0-9]{4})\.CSV\z/i', $acquired['source']['fileName'], $match)) {
            $publishedThrough = $this->instant($match[3].'-'.$match[2].'-'.$match[1], '0000')?->format('Y-m-d');
        }

        return [
            'status' => $counts['usableHours'] === 0 ? 'no_data' : ($counts['missingValues'] === 0 ? 'available' : 'partial'),
            'area' => $area, 'timezone' => 'UTC',
            'source' => [...$acquired['source'], 'publishedThrough' => $publishedThrough,
                'qualityNote' => 'CSV horário observado; sem certificação de controle de qualidade. Verificações locais de formato, limites físicos e duplicidade; nulos não são zero.',
                'selectionNote' => 'Estação próxima com CSV no ano, entre as dez mais próximas do catálogo automático atual, até 60 km. Não representa medição na gleba nem garante a rede histórica completa.',
                'intervalNote' => 'Seleção pelos horários UTC do registro. Chuva e rajada referem-se à hora anterior ao horário registrado; não há agregação diária nem estimativa de dano.'],
            'station' => [...$nearby[0], 'distanceKm' => round($nearby[0]['distanceKm'], 3)],
            'units' => array_map(fn (array $definition): string => $definition[1], self::FIELDS),
            'coverage' => $counts, 'gaps' => $gaps, 'hours' => $hours,
        ];
    }

    private function key(string $value): string
    {
        return strtoupper(Str::ascii(trim(preg_replace('/\s+/u', ' ', ltrim($value, "\xEF\xBB\xBF")) ?? '')));
    }

    private function decimal(string $value, float $minimum, float $maximum): array
    {
        $value = trim($value);
        if ($value === '' || in_array(strtoupper($value), ['NULL', 'NAN'], true) || preg_match('/\A-9999(?:[.,]0+)?\z/', $value)) {
            return [null, 'missing'];
        }
        $number = WeatherValues::number(str_replace(',', '.', $value), $minimum, $maximum);

        return [$number, $number === null ? 'invalid' : 'reported'];
    }

    private function instant(string $date, string $hour): ?DateTimeImmutable
    {
        $date = trim($date);
        if (preg_match('~\A([0-9]{2})/([0-9]{2})/([0-9]{4})\z~', $date, $match)) {
            $date = $match[3].'-'.$match[2].'-'.$match[1];
        } else {
            $date = str_replace('/', '-', $date);
        }
        if (! preg_match('/\A([0-9]{2}):?00(?: UTC)?\z/', trim($hour), $match) || (int) $match[1] > 23
            || ! preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $date)) {
            return null;
        }
        $at = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date.' '.$match[1].':00', new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();

        return $at !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) ? $at : null;
    }
}
