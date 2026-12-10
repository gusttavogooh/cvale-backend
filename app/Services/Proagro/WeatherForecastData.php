<?php

namespace App\Services\Proagro;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Log;
use JsonException;

class WeatherForecastData
{
    public const DAILY_FIELDS = [
        'weather_code' => 'wmo code', 'temperature_2m_min' => '°C', 'temperature_2m_max' => '°C',
        'precipitation_sum' => 'mm', 'precipitation_probability_max' => '%',
        'wind_speed_10m_max' => 'km/h', 'wind_gusts_10m_max' => 'km/h', 'et0_fao_evapotranspiration' => 'mm',
    ];

    public const SEASONAL_FIELDS = [
        'temperature_2m_min' => '°C', 'temperature_2m_max' => '°C', 'temperature_2m_mean' => '°C',
        'precipitation_sum' => 'mm', 'et0_fao_evapotranspiration' => 'mm',
    ];

    public const LEVELS = ['low' => 0, 'moderate' => 1, 'high' => 2, 'critical' => 3];

    private const WEATHER_CODES = [
        0, 1, 2, 3, 45, 48, 51, 53, 55, 56, 57, 61, 63, 65, 66, 67, 71, 73, 75, 77,
        80, 81, 82, 85, 86, 95, 96, 97, 99,
    ];

    public function read(string $body, int $days, string $mode = 'daily', bool $utcOnly = false, ?CarbonImmutable $retrievedAt = null): array
    {
        if (strlen($body) > 262144 || ! mb_check_encoding($body, 'UTF-8')) {
            $this->invalidResponse();
        }
        try {
            $payload = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->invalidResponse();
        }
        $retrievedAt ??= CarbonImmutable::now('UTC');
        $timezone = $utcOnly ? 'UTC' : (is_array($payload) ? ($payload['timezone'] ?? null) : null);
        if (! is_array($payload) || ! is_string($timezone)
            || ! in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)
            || ! is_int($payload['utc_offset_seconds'] ?? null)
            || $payload['utc_offset_seconds'] !== $retrievedAt->setTimezone($timezone)->getOffset()
            || ! is_array($payload['daily_units'] ?? null) || ! is_array($payload['daily'] ?? null)
            || ($payload['daily_units']['time'] ?? null) !== 'iso8601') {
            $this->invalidResponse();
        }
        $start = $retrievedAt->setTimezone($timezone)->startOfDay();
        $daily = $payload['daily'];
        $count = is_array($daily['time'] ?? null) ? count($daily['time']) : 0;
        if (! is_array($daily['time'] ?? null) || ! array_is_list($daily['time'])
            || $count < $days || $count > 366 || ($utcOnly && $count !== $days)) {
            $this->invalidResponse();
        }
        $fields = $mode === 'seasonal' ? self::SEASONAL_FIELDS : self::DAILY_FIELDS;
        foreach ($fields as $field => $unit) {
            if (($payload['daily_units'][$field] ?? null) !== $unit || ! is_array($daily[$field] ?? null)
                || ! array_is_list($daily[$field]) || count($daily[$field]) !== $count) {
                $this->invalidResponse();
            }
        }
        $timeline = [];
        for ($index = 0; $index < $days; $index++) {
            $date = $start->addDays($index)->toDateString();
            $minimum = $daily['temperature_2m_min'][$index];
            $maximum = $daily['temperature_2m_max'][$index];
            $rain = $daily['precipitation_sum'][$index];
            $evaporation = $daily['et0_fao_evapotranspiration'][$index];
            if ($daily['time'][$index] !== $date || ! $this->number($minimum, -100, 70)
                || ! $this->number($maximum, -100, 70) || $minimum > $maximum
                || ! $this->number($rain, 0, 3000) || ! $this->number($evaporation, 0, 100)) {
                $this->invalidResponse();
            }
            $day = [
                'date' => $date, 'minTemp' => $minimum, 'maxTemp' => $maximum,
                'rainMm' => $rain, 'evapotranspirationMm' => $evaporation,
            ];
            if ($mode === 'seasonal') {
                $mean = $daily['temperature_2m_mean'][$index];
                if (! $this->number($mean, $minimum, $maximum)) {
                    $this->invalidResponse();
                }
                $day += ['meanTemp' => $mean, 'weatherCode' => null, 'rainProbability' => null, 'windKmh' => null, 'gustKmh' => null];
            } else {
                $code = $daily['weather_code'][$index];
                $probability = $daily['precipitation_probability_max'][$index];
                $wind = $daily['wind_speed_10m_max'][$index];
                $gust = $daily['wind_gusts_10m_max'][$index];
                if (! is_int($code) || ! in_array($code, self::WEATHER_CODES, true)
                    || ! $this->number($probability, 0, 100) || ! $this->number($wind, 0, 500)
                    || ! $this->number($gust, 0, 500)) {
                    $this->invalidResponse();
                }
                $day += ['weatherCode' => $code, 'rainProbability' => $probability, 'windKmh' => $wind, 'gustKmh' => $gust];
            }
            $timeline[] = $day;
        }
        $trendPeriods = $mode === 'seasonal' ? $this->periods($timeline, $days) : [];
        $risks = $mode === 'seasonal' ? $this->seasonalRisks($trendPeriods) : $this->dailyRisks($timeline);
        $severity = 'low';
        foreach ($risks as $risk) {
            if (self::LEVELS[$risk['severity']] > self::LEVELS[$severity]) {
                $severity = $risk['severity'];
            }
        }
        $rain = array_sum(array_column($timeline, 'rainMm'));
        $evaporation = array_sum(array_column($timeline, 'evapotranspirationMm'));
        $expires = $retrievedAt->addHour();
        if (! $utcOnly && $start->addDay()->lessThan($expires)) {
            $expires = $start->addDay();
        }

        return [
            'retrievedAt' => $retrievedAt->toISOString(), 'validUntil' => $expires->toISOString(),
            'cachePayload' => json_encode([
                'timezone' => $timezone, 'utc_offset_seconds' => $payload['utc_offset_seconds'],
                'daily_units' => ['time' => 'iso8601', ...$fields],
                'daily' => array_map(fn (array $values): array => array_slice($values, 0, $days),
                    array_intersect_key($daily, array_flip(['time', ...array_keys($fields)]))),
            ], JSON_THROW_ON_ERROR),
            'timezone' => $timezone, 'severity' => $severity, 'timeline' => $timeline,
            'risks' => $risks, 'trendPeriods' => $trendPeriods,
            'metrics' => [
                'rainTotal' => $rain, 'rain72h' => $mode === 'daily' ? array_sum(array_column(array_slice($timeline, 0, 3), 'rainMm')) : null,
                'waterBalance' => $rain - $evaporation, 'minTemp' => min(array_column($timeline, 'minTemp')),
                'maxTemp' => max(array_column($timeline, 'maxTemp')), 'maxGustKmh' => $mode === 'daily' ? max(array_column($timeline, 'gustKmh')) : null,
            ],
        ];
    }

    private function dailyRisks(array $days): array
    {
        $risks = [];
        foreach ($days as $day) {
            $date = $day['date'];
            if ($day['minTemp'] <= 3) {
                $risks[] = $this->risk('frost', 'Risco de geada', $day['minTemp'] <= 0 ? 'critical' : 'high', $date,
                    'Temperatura mínima prevista de '.$this->decimal($day['minTemp']).' °C.',
                    'Acompanhe as atualizações e considere a sensibilidade da cultura.');
            }
            if ($day['rainMm'] >= 30) {
                $severity = $day['rainMm'] >= 80 ? 'critical' : ($day['rainMm'] >= 50 ? 'high' : 'moderate');
                $risks[] = $this->risk('flood', 'Chuva excessiva e possível alagamento', $severity, $date,
                    $this->decimal($day['rainMm']).' mm previstos em 24 h, com probabilidade de '.$this->decimal($day['rainProbability'], 0).'%.',
                    'Acompanhe as condições locais e os avisos oficiais.');
            }
            if ($day['maxTemp'] >= 35) {
                $severity = $day['maxTemp'] >= 40 ? 'critical' : ($day['maxTemp'] >= 38 ? 'high' : 'moderate');
                $risks[] = $this->risk('heat', 'Calor intenso', $severity, $date,
                    'Temperatura máxima prevista de '.$this->decimal($day['maxTemp']).' °C.',
                    'Acompanhe as condições locais e as atualizações.');
            }
            if ($day['gustKmh'] >= 45) {
                $severity = $day['gustKmh'] >= 80 ? 'critical' : ($day['gustKmh'] >= 60 ? 'high' : 'moderate');
                $risks[] = $this->risk('wind', 'Rajadas de vento', $severity, $date,
                    'Rajadas previstas de até '.$this->decimal($day['gustKmh'], 0).' km/h.',
                    'Acompanhe os avisos oficiais e as condições locais.');
            }
            if ($day['weatherCode'] >= 95) {
                $description = match ($day['weatherCode']) {
                    96, 99 => 'trovoadas e granizo',
                    97 => 'trovoadas fortes',
                    default => 'trovoadas',
                };
                $risks[] = $this->risk('storm', 'Tempestade', $day['weatherCode'] >= 96 ? 'high' : 'moderate', $date,
                    'Código meteorológico '.$day['weatherCode'].', compatível com '.$description.'.',
                    'Acompanhe os avisos oficiais e as condições locais.');
            }
        }
        $rain = array_sum(array_column($days, 'rainMm'));
        $evaporation = array_sum(array_column($days, 'evapotranspirationMm'));
        $dryDays = count(array_filter($days, fn (array $day): bool => $day['rainMm'] < 1));
        if ($dryDays >= 5 && $rain <= 15 && $evaporation - $rain >= 10) {
            $severity = $dryDays >= 10 && $evaporation - $rain >= 25 ? 'high' : 'moderate';
            $risks[] = $this->risk('drought', 'Estiagem e déficit hídrico', $severity, $days[array_key_last($days)]['date'],
                $dryDays.' dias com menos de 1 mm; saldo chuva − ET₀ de '.$this->decimal($rain - $evaporation).' mm no período.',
                'Confira a umidade do solo e o estádio da cultura.');
        }

        return $risks;
    }

    private function periods(array $timeline, int $days): array
    {
        $periods = [];
        foreach (array_chunk($timeline, (int) ceil($days / 3)) as $group) {
            $rain = array_sum(array_column($group, 'rainMm'));
            $evaporation = array_sum(array_column($group, 'evapotranspirationMm'));
            $periods[] = [
                'from' => $group[0]['date'], 'to' => $group[array_key_last($group)]['date'], 'days' => count($group),
                'meanTemp' => array_sum(array_column($group, 'meanTemp')) / count($group),
                'minTemp' => min(array_column($group, 'minTemp')), 'maxTemp' => max(array_column($group, 'maxTemp')),
                'rainTotal' => $rain, 'evapotranspirationTotal' => $evaporation, 'waterBalance' => $rain - $evaporation,
            ];
        }

        return $periods;
    }

    private function seasonalRisks(array $periods): array
    {
        $risks = [];
        foreach ($periods as $period) {
            $date = $period['from'];
            $dailyRain = $period['rainTotal'] / $period['days'];
            $note = 'Confirme a tendência na previsão de curto prazo e com análise técnica local.';
            if ($period['waterBalance'] <= -20 && $dailyRain < 1.5) {
                $risks[] = $this->risk('drought', 'Tendência de déficit hídrico', $period['waterBalance'] <= -50 ? 'high' : 'moderate', $date,
                    'Balanço chuva − ET₀ de '.$this->decimal($period['waterBalance']).' mm entre '.$date.' e '.$period['to'].'.', $note);
            }
            if ($dailyRain >= 6) {
                $risks[] = $this->risk('flood', 'Tendência de período muito chuvoso', $dailyRain >= 10 ? 'high' : 'moderate', $date,
                    'Média do ensemble de '.$this->decimal($period['rainTotal']).' mm entre '.$date.' e '.$period['to'].'.', $note);
            }
            if ($period['maxTemp'] >= 35) {
                $risks[] = $this->risk('heat', 'Tendência de calor', $period['maxTemp'] >= 39 ? 'high' : 'moderate', $date,
                    'Máxima média do ensemble de '.$this->decimal($period['maxTemp']).' °C no período.', $note);
            }
            if ($period['minTemp'] <= 3) {
                $risks[] = $this->risk('frost', 'Tendência de frio intenso', 'moderate', $date,
                    'Mínima média do ensemble de '.$this->decimal($period['minTemp']).' °C no período.', $note);
            }
        }

        return $risks;
    }

    private function number(mixed $value, float $minimum, float $maximum): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= $minimum && $value <= $maximum;
    }

    private function invalidResponse(): never
    {
        Log::warning('Previsão meteorológica indisponível.', ['stage' => 'invalid_response']);
        throw new WeatherForecastException('O fornecedor retornou uma previsão incompleta ou inconsistente.');
    }

    private function risk(string $type, string $title, string $severity, string $date, string $evidence, string $recommendation): array
    {
        return compact('type', 'title', 'severity', 'date', 'evidence', 'recommendation');
    }

    private function decimal(float $value, int $digits = 1): string
    {
        return number_format($value, $digits, ',', '.');
    }
}
