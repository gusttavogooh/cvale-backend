<?php

namespace App\Services\Weather;

use App\Services\Proagro\WeatherForecastException;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Generator;
use JsonException;

class WeatherArchiveData
{
    public const CATEGORIES = ['frost', 'waterlogging', 'wind', 'rain', 'drought', 'disease', 'other'];

    public const FIELDS = [
        'temperature_2m_min' => ['minTemp', '°C', -100, 65],
        'temperature_2m_max' => ['maxTemp', '°C', -100, 65],
        'precipitation_sum' => ['rainMm', 'mm', 0, 3000],
        'precipitation_hours' => ['precipitationHours', 'h', 0, 24],
        'wind_speed_10m_max' => ['maxWindKmh', 'km/h', 0, 500],
    ];

    public function period(string $from, string $to): array
    {
        if (! $this->day($from) || ! $this->day($to) || $from < '2000-01-01'
            || $to > now('UTC')->toDateString() || $from > $to) {
            throw new WeatherForecastException('Informe um período válido entre 01/01/2000 e hoje.', 422);
        }
        $days = (int) CarbonImmutable::parse($from, 'UTC')->diffInDays(CarbonImmutable::parse($to, 'UTC')) + 1;
        if ($days > 20000) {
            throw new WeatherForecastException('O período excede o limite de 20.000 dias por consulta.', 422);
        }

        return ['fromDate' => $from, 'toDate' => $to, 'requestedDays' => $days];
    }

    public function read(string $body, array $period): array
    {
        if (strlen($body) > 4194304 || ! str_starts_with(ltrim($body), '{')) {
            throw new WeatherForecastException('O histórico retornou uma série inválida ou excessiva.');
        }
        try {
            $payload = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new WeatherForecastException('O histórico retornou JSON inválido.');
        }
        $zone = is_array($payload) ? ($payload['timezone'] ?? null) : null;
        $offset = $payload['utc_offset_seconds'] ?? null;
        $daily = $payload['daily'] ?? null;
        $units = $payload['daily_units'] ?? null;
        $dates = is_array($daily) ? ($daily['time'] ?? null) : null;
        if (! is_string($zone) || ! in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)
            || ! is_int($offset) || $offset < -43200 || $offset > 50400 || $offset % 60 !== 0
            || ! is_array($dates) || ! array_is_list($dates) || $dates === []
            || count($dates) > $period['requestedDays'] || ! is_array($units) || ($units['time'] ?? null) !== 'iso8601') {
            throw new WeatherForecastException('O histórico retornou calendário, fuso ou unidades inválidos.');
        }
        foreach (self::FIELDS as $field => [, $unit]) {
            if (($units[$field] ?? null) !== $unit || ! is_array($daily[$field] ?? null)
                || ! array_is_list($daily[$field]) || count($daily[$field]) !== count($dates)) {
                throw new WeatherForecastException('O histórico retornou unidades ou variáveis incompletas.');
            }
        }
        $days = [];
        $previous = null;
        $complete = 0;
        $missingVariables = 0;
        foreach ($dates as $index => $date) {
            if (! $this->day($date) || $date < $period['fromDate'] || $date > $period['toDate']
                || ($previous !== null && $date <= $previous)) {
                throw new WeatherForecastException('O histórico retornou datas inválidas, repetidas ou fora do período.');
            }
            $row = ['date' => $date];
            foreach (self::FIELDS as $field => [$name, , $minimum, $maximum]) {
                $value = $daily[$field][$index];
                if ($value !== null && ((! is_int($value) && ! is_float($value))
                    || ! is_finite((float) $value) || $value < $minimum || $value > $maximum)) {
                    throw new WeatherForecastException('O histórico retornou uma medição modelada inválida.');
                }
                $row[$name] = $value;
            }
            if ($row['minTemp'] !== null && $row['maxTemp'] !== null && $row['minTemp'] > $row['maxTemp']) {
                throw new WeatherForecastException('O histórico retornou temperaturas inconsistentes.');
            }
            if ($row['minTemp'] !== null && $row['maxTemp'] !== null && $row['rainMm'] !== null) {
                $complete++;
                if ($row['precipitationHours'] === null || $row['maxWindKmh'] === null) {
                    $missingVariables++;
                }
            }
            $days[] = $row;
            $previous = $date;
        }
        if ($complete === 0) {
            throw new WeatherForecastException('O histórico não retornou nenhum dia com temperatura e chuva utilizáveis.');
        }

        return [
            'timezone' => $zone, 'utcOffsetSeconds' => $offset, 'days' => $days,
            'missingDays' => $period['requestedDays'] - $complete, 'daysWithMissingVariables' => $missingVariables,
            'payload' => $this->encode($days, $zone, $offset),
        ];
    }

    public function encode(array $days, string $zone, int $offset): string
    {
        $sanitized = [
            'timezone' => $zone, 'utc_offset_seconds' => $offset,
            'daily_units' => ['time' => 'iso8601'], 'daily' => ['time' => array_column($days, 'date')],
        ];
        foreach (self::FIELDS as $field => [$name, $unit]) {
            $sanitized['daily_units'][$field] = $unit;
            $sanitized['daily'][$field] = array_column($days, $name);
        }

        return json_encode($sanitized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    public function findings(array $days): array
    {
        return iterator_to_array($this->iterateFindings($days), false);
    }

    public function iterateFindings(array $days): Generator
    {
        $start = null;
        $length = 0;
        $previous = null;
        $flush = static function () use (&$start, &$length, &$previous): ?array {
            $finding = null;
            if ($length >= 10) {
                $finding = [
                    'date' => $previous, 'category' => 'drought', 'severity' => $length >= 60 ? 'critical' : ($length >= 30 ? 'high' : 'medium'),
                    'title' => 'Seca', 'detail' => "{$length} dia(s) consecutivos com chuva diária ≤ 1 mm, de {$start} a {$previous}.",
                ];
            }
            $start = null;
            $length = 0;

            return $finding;
        };
        foreach ($days as $day) {
            if ($day['minTemp'] === null || $day['maxTemp'] === null || $day['rainMm'] === null) {
                if (($finding = $flush()) !== null) {
                    yield $finding;
                }
                $previous = null;

                continue;
            }
            $date = $day['date'];
            if ($previous !== null && CarbonImmutable::parse($previous, 'UTC')->addDay()->toDateString() !== $date) {
                if (($finding = $flush()) !== null) {
                    yield $finding;
                }
            }
            if ($day['rainMm'] <= 1) {
                $start ??= $date;
                $length++;
            } else {
                if (($finding = $flush()) !== null) {
                    yield $finding;
                }
            }
            $previous = $date;
            if ($day['minTemp'] <= 4) {
                yield $this->finding($date, 'frost', $day['minTemp'] <= 0 ? 'critical' : ($day['minTemp'] <= 2 ? 'high' : 'medium'),
                    'Geada', sprintf('Temperatura mínima de %.1F °C.', $day['minTemp']));
            }
            if ($day['rainMm'] >= 50) {
                yield $this->finding($date, 'waterlogging', $day['rainMm'] >= 120 ? 'critical' : ($day['rainMm'] >= 80 ? 'high' : 'medium'),
                    'Encharcamento', sprintf('Chuva diária de %.1F mm.', $day['rainMm']));
            } elseif ($day['rainMm'] >= 25) {
                yield $this->finding($date, 'rain', 'medium', 'Chuva forte', sprintf('Chuva diária de %.1F mm.', $day['rainMm']));
            }
            if ($day['maxWindKmh'] !== null && $day['maxWindKmh'] >= 40) {
                yield $this->finding($date, 'wind', $day['maxWindKmh'] >= 80 ? 'critical' : ($day['maxWindKmh'] >= 60 ? 'high' : 'medium'),
                    'Vento forte', sprintf('Vento máximo de %.0F km/h.', $day['maxWindKmh']));
            }
            if ($day['rainMm'] >= 5 && $day['precipitationHours'] !== null && $day['precipitationHours'] >= 6) {
                yield $this->finding($date, 'disease', 'medium', 'Risco de doenças',
                    sprintf('%.0Fh de chuva (%.1F mm), condição favorável a fungos e bactérias.', $day['precipitationHours'], $day['rainMm']));
            }
        }
        if (($finding = $flush()) !== null) {
            yield $finding;
        }
    }

    private function finding(string $date, string $category, string $severity, string $title, string $detail): array
    {
        return compact('date', 'category', 'severity', 'title', 'detail');
    }

    private function day(mixed $value): bool
    {
        if (! is_string($value) || ! preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts)) {
            return false;
        }

        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }
}
