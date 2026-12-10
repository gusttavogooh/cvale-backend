<?php

namespace App\Services\Weather;

use App\Exceptions\IntegrationException;
use App\Models\User;
use App\Services\Proagro\OpenMeteoBudget;
use App\Services\Proagro\WeatherForecastData;
use App\Services\Proagro\WeatherForecastException;
use App\Services\ProviderHttp;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use JsonException;

class ForecastIntelligence
{
    public const HORIZONS = [7, 14, 16, 30, 60, 90];

    public const MAX_AREAS = 250;

    public const MAX_CELLS = 10;

    public function __construct(
        private WeatherAreas $areas,
        private OpenMeteoBudget $budget,
        private WeatherForecastData $data,
        private ProviderHttp $http,
        private CurrentWeather $official,
        private OpenWeather $openWeather,
    ) {}

    /** @return array{status: int, body: array, retryAfter: ?int} */
    public function forecast(User $user, array $ids, int $days): array
    {
        $deadline = microtime(true) + 55;
        if ($ids === [] || count($ids) > self::MAX_AREAS || ! in_array($days, self::HORIZONS, true)) {
            throw new WeatherForecastException('Informe de 1 a 250 áreas e um horizonte suportado.', 422);
        }
        $settings = $this->budget->settings();
        if ($settings === null) {
            throw new WeatherForecastException(OpenMeteoBudget::UNAVAILABLE);
        }
        $snapshots = $this->areas->many($user, $ids);
        $cells = $this->cells($snapshots);
        if (count($cells) > self::MAX_CELLS) {
            $this->areas->revalidateMany($user, $snapshots);
            $partitions = [];
            foreach (array_chunk($cells, self::MAX_CELLS) as $partition) {
                $partitionIds = [];
                foreach ($partition as $cell) {
                    array_push($partitionIds, ...array_column($cell['areas'], 'id'));
                }
                $partitions[] = $partitionIds;
            }

            return [
                'status' => 422,
                'body' => [
                    'code' => 'FORECAST_CELL_LIMIT',
                    'message' => 'As áreas abrangem mais de 10 agrupamentos meteorológicos. Reenvie os lotes autorizados indicados.',
                    'partitions' => $partitions,
                ],
                'retryAfter' => null,
            ];
        }
        $mode = $days <= 16 ? 'daily' : 'seasonal';
        $results = $this->forecasts($cells, $settings, $days, $mode, $deadline - 10);
        $forecasts = [];
        $unavailable = [];
        $risks = [];
        $expires = [];
        foreach ($cells as $id => $cell) {
            $result = $results[$id];
            foreach ($cell['areas'] as $area) {
                if ($result['data'] === null) {
                    $unavailable[] = ['id' => $area['id'], 'name' => $area['name'], 'reason' => $result['error']];

                    continue;
                }
                $model = $result['data'];
                unset($model['cachePayload']);
                $model['risks'] = array_map(fn (array $risk): array => [
                    'id' => $risk['type'].'-'.$risk['date'], ...$risk,
                ], $model['risks']);
                usort($model['risks'], $this->compareRisks(...));
                $forecasts[] = [...$model, ...$area, 'weatherCell' => $cell['point']];
                $expires[] = $model['validUntil'];
                foreach ($model['risks'] as $risk) {
                    $risks[] = [...$risk, 'areaId' => $area['id'], 'areaName' => $area['name']];
                }
            }
        }
        $coverage = [
            'requestedAreas' => count($snapshots), 'availableAreas' => count($forecasts),
            'weatherCells' => count($cells), 'unavailableAreas' => $unavailable,
        ];
        if ($forecasts === []) {
            $this->areas->revalidateMany($user, $snapshots);
            $reasons = array_values(array_unique(array_column($unavailable, 'reason')));
            $limited = count(array_filter($results, fn (array $result): bool => $result['status'] === 429)) === count($results);

            return [
                'status' => $limited ? 429 : 503,
                'body' => [
                    'message' => 'Nenhuma área retornou previsão meteorológica. '.(count($reasons) === 1 ? $reasons[0] : 'Verifique as falhas por área.'),
                    'coverage' => $coverage,
                ],
                'retryAfter' => max(1, max(array_column($results, 'retryAfter'))),
            ];
        }
        $inmet = $mode === 'daily' ? $this->warnings($snapshots, $deadline) : [
            'alerts' => [], 'status' => 'not_applicable', 'coveredAreas' => 0, 'detail' => null, 'uncoveredAreas' => [],
        ];
        $openWeather = $mode === 'daily' ? $this->openWeatherAlerts($cells, $deadline) : [
            'alerts' => [], 'status' => 'not_applicable', 'coveredAreas' => 0, 'detail' => null,
        ];
        $this->areas->revalidateMany($user, $snapshots);
        usort($risks, $this->compareRisks(...));
        if ($mode === 'daily') {
            $expires[] = now('UTC')->addMinutes(5)->toISOString();
        }
        sort($expires, SORT_STRING);
        $body = [
            'generatedAt' => now('UTC')->toISOString(), 'validUntil' => $expires[0],
            'horizonDays' => $days, 'mode' => $mode,
            'confidence' => $days <= 7 ? 'high' : ($days <= 16 ? 'moderate' : ($days <= 46 ? 'trend' : 'seasonal')),
            'source' => $mode === 'daily' ? 'Open-Meteo Forecast API; avisos oficiais INMET' : 'Open-Meteo Seasonal Forecast API (ECMWF ensemble)',
            'providers' => [
                'openMeteo' => ['status' => $unavailable === [] ? 'available' : 'limited', 'product' => $mode === 'daily' ? 'Forecast API' : 'Seasonal Forecast API'],
                'openWeather' => ['product' => 'One Call 3.0 government alerts', ...array_diff_key($openWeather, ['alerts' => true])],
                'inmetWarnings' => ['product' => 'Avisos meteorológicos ativos', ...array_diff_key($inmet, ['alerts' => true])],
            ],
            'officialAlerts' => [...$inmet['alerts'], ...$openWeather['alerts']], 'coverage' => $coverage,
            'summary' => [
                'monitoredAreas' => count($forecasts),
                'affectedAreas' => count(array_filter($forecasts, fn (array $area): bool => WeatherForecastData::LEVELS[$area['severity']] >= WeatherForecastData::LEVELS['high'])),
                'criticalAlerts' => count(array_filter($risks, fn (array $risk): bool => $risk['severity'] === 'critical')),
                'highAlerts' => count(array_filter($risks, fn (array $risk): bool => $risk['severity'] === 'high')),
                'lowestTemperature' => min(array_map(fn (array $area) => $area['metrics']['minTemp'], $forecasts)),
                'highestRain24h' => $mode === 'daily' ? max(array_map(fn (array $area) => max(array_column($area['timeline'], 'rainMm')), $forecasts)) : null,
                'averageWaterBalance' => array_sum(array_map(fn (array $area) => $area['metrics']['waterBalance'], $forecasts)) / count($forecasts),
            ],
            'risks' => $risks, 'areas' => $forecasts,
        ];

        return ['status' => 200, 'body' => $body, 'retryAfter' => null];
    }

    private function cells(array $snapshots): array
    {
        $groups = [];
        foreach ($snapshots as $snapshot) {
            $area = $snapshot['area'];
            $key = sprintf('%.2F,%.2F', $area['latitude'], $area['longitude']);
            $groups[$key][] = $area;
        }
        $cells = [];
        foreach ($groups as $key => $areas) {
            $cells[$key] = [
                'areas' => $areas,
                'point' => [
                    'latitude' => array_sum(array_column($areas, 'latitude')) / count($areas),
                    'longitude' => array_sum(array_column($areas, 'longitude')) / count($areas),
                ],
            ];
        }

        return $cells;
    }

    private function forecasts(array $cells, array $settings, int $days, string $mode, float $deadline): array
    {
        $results = [];
        $remaining = count($cells);
        foreach (array_chunk($cells, 3, true) as $wave) {
            $leases = [];
            $requests = [];
            $keys = [];
            $timeout = min(15, (int) floor(($deadline - microtime(true) - 1) / max(1, ceil($remaining / 3))));
            try {
                foreach ($wave as $id => $cell) {
                    try {
                        $key = 'weather:outlook:v1:'.hash('sha256', json_encode([$settings['key'], $days, $cell['point']], JSON_THROW_ON_ERROR));
                        $keys[$id] = $key;
                        $cached = $this->cached($key, $days, $mode);
                        if ($cached !== null) {
                            $results[$id] = $this->success($cached);

                            continue;
                        }
                        if ($timeout < 1) {
                            throw new WeatherForecastException('O tempo total da consulta meteorológica foi esgotado.');
                        }
                        $this->budget->ensureNotPaused();
                        $lock = Cache::lock($key.':lock', 65);
                        if (! $lock->get()) {
                            throw new WeatherForecastException('Uma consulta desta célula meteorológica está em andamento. Tente novamente.', retryAfterSeconds: 5);
                        }
                        $leases[] = $lock;
                        $cached = $this->cached($key, $days, $mode);
                        if ($cached !== null) {
                            $results[$id] = $this->success($cached);

                            continue;
                        }
                        $leases[] = $this->budget->acquireSlot();
                        $this->budget->reserveQuota($settings['perMinute'], $settings['perDay']);
                        $query = [
                            'apikey' => $settings['key'], ...$cell['point'], 'timezone' => 'auto', 'forecast_days' => $days,
                            'temperature_unit' => 'celsius', 'precipitation_unit' => 'mm',
                            'daily' => implode(',', array_keys($mode === 'daily' ? WeatherForecastData::DAILY_FIELDS : WeatherForecastData::SEASONAL_FIELDS)),
                        ];
                        if ($mode === 'daily') {
                            $query['wind_speed_unit'] = 'kmh';
                        } else {
                            $query['models'] = 'ecmwf_seasonal_ensemble_mean_seamless';
                        }
                        $requests[$id] = [
                            'url' => $mode === 'daily' ? 'https://customer-api.open-meteo.com/v1/forecast' : 'https://customer-seasonal-api.open-meteo.com/v1/seasonal',
                            'query' => $query, 'timeout' => $timeout, 'maxBytes' => 262144,
                        ];
                    } catch (WeatherForecastException $error) {
                        $results[$id] = $this->failure($error);
                    }
                }
                try {
                    $responses = $this->http->many($requests);
                } catch (IntegrationException $error) {
                    foreach ($requests as $id => $request) {
                        $results[$id] = $this->failure(new WeatherForecastException($error->getMessage()));
                    }

                    continue;
                }
                foreach ($requests as $id => $request) {
                    try {
                        $outcome = $responses[$id];
                        if ($outcome['error'] !== null) {
                            throw new WeatherForecastException($outcome['error']);
                        }
                        $response = $outcome['response'];
                        if ($response['status'] === 429) {
                            $retry = $this->budget->retryAfter($response['retryAfter']);
                            $this->budget->pause($retry);
                            throw new WeatherForecastException('A Open-Meteo limitou as consultas. Aguarde antes de tentar novamente.', 429, $retry);
                        }
                        if ($response['status'] < 200 || $response['status'] >= 300) {
                            Log::warning('Previsão meteorológica recusada.', ['stage' => 'provider_status', 'status' => $response['status'], 'product' => $mode]);
                            throw new WeatherForecastException($mode === 'seasonal' && in_array($response['status'], [401, 403], true)
                                ? 'A Open-Meteo não autorizou a previsão sazonal. Verifique a credencial e o plano Professional ou superior.'
                                : 'A Open-Meteo não disponibilizou a previsão. Confira a configuração e a assinatura.');
                        }
                        $model = $this->data->read($response['body'], $days, $mode);
                        if (str_contains($model['cachePayload'], $settings['key'])) {
                            throw new WeatherForecastException('O fornecedor retornou uma previsão inconsistente.');
                        }
                        $ttl = CarbonImmutable::parse($model['validUntil'])->timestamp - now('UTC')->timestamp;
                        if ($ttl <= 0) {
                            throw new WeatherForecastException('A previsão recebida venceu durante a consulta. Tente novamente.');
                        }
                        Cache::put($keys[$id], json_encode([
                            'retrievedAt' => $model['retrievedAt'], 'body' => $model['cachePayload'],
                        ], JSON_THROW_ON_ERROR), $ttl);
                        $results[$id] = $this->success($model);
                    } catch (WeatherForecastException $error) {
                        $results[$id] = $this->failure($error);
                    }
                }
            } finally {
                foreach ($leases as $lease) {
                    $lease->release();
                }
                $remaining -= count($wave);
            }
        }

        return $results;
    }

    private function cached(string $key, int $days, string $mode): ?array
    {
        $value = Cache::get($key);
        if ($value === null) {
            return null;
        }
        if (! is_string($value) || strlen($value) > 524288) {
            $this->invalidCache($key);
        }
        try {
            $entry = json_decode($value, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->invalidCache($key);
        }
        if (! is_array($entry) || ! is_string($entry['body'] ?? null)
            || ! is_string($entry['retrievedAt'] ?? null) || WeatherValues::instant($entry['retrievedAt']) === null) {
            $this->invalidCache($key);
        }
        $retrieved = CarbonImmutable::parse($entry['retrievedAt']);
        if ($retrieved->greaterThan(now('UTC')->addSeconds(5))) {
            $this->invalidCache($key);
        }
        try {
            $model = $this->data->read($entry['body'], $days, $mode, retrievedAt: $retrieved);
        } catch (WeatherForecastException) {
            $this->invalidCache($key);
        }
        if (CarbonImmutable::parse($model['validUntil'])->lessThanOrEqualTo(now('UTC'))) {
            Cache::forget($key);

            return null;
        }

        return $model;
    }

    private function invalidCache(string $key): never
    {
        Cache::forget($key);
        Log::error('Previsão meteorológica indisponível.', ['stage' => 'invalid_outlook_cache']);
        throw new WeatherForecastException('O cache de previsão está inconsistente. Consulte novamente.');
    }

    private function warnings(array $snapshots, float $deadline): array
    {
        $results = $this->official->inmetWarningsFor($snapshots, $deadline);
        $alerts = [];
        $uncovered = [];
        $covered = 0;
        $partial = false;
        foreach ($snapshots as $snapshot) {
            $result = $results[$snapshot['id']];
            $status = $result['source']['status'];
            $partial = $partial || $status !== 'available';
            if (in_array($status, ['available', 'partial'], true)) {
                $covered++;
            } else {
                $uncovered[] = ['id' => $snapshot['id'], 'name' => $snapshot['name'], 'reason' => $result['source']['detail']];
            }
            foreach ($result['warnings'] as $warning) {
                $key = $warning['identifier'] !== '' ? $warning['identifier'] : $warning['id'];
                if (isset($alerts[$key])) {
                    $alerts[$key]['areaNames'] = array_values(array_unique([...$alerts[$key]['areaNames'], $snapshot['name']]));
                } else {
                    $alerts[$key] = [
                        'id' => $key, 'provider' => 'INMET', 'severity' => $warning['severity'], 'url' => $warning['url'],
                        'sender' => 'INMET', 'event' => $warning['event'], 'start' => $warning['onset'], 'end' => $warning['expires'],
                        'description' => $warning['description'], 'areaNames' => [$snapshot['name']],
                    ];
                }
            }
        }

        return [
            'alerts' => array_values($alerts), 'status' => $partial ? 'limited' : 'available', 'coveredAreas' => $covered,
            'detail' => $partial ? 'Consulta municipal parcial ou indisponível; não confirma ausência de avisos INMET.' : null,
            'uncoveredAreas' => $uncovered,
        ];
    }

    private function openWeatherAlerts(array $cells, float $deadline): array
    {
        if (config('services.openweather.forecast_alerts_enabled') !== true) {
            return ['alerts' => [], 'coveredAreas' => 0, 'status' => 'not_monitored', 'detail' => 'Consulta de avisos OpenWeather não habilitada.'];
        }
        $alerts = [];
        $covered = 0;
        $failures = [];
        foreach ($cells as $cell) {
            try {
                if ($deadline - microtime(true) < 9) {
                    throw new IntegrationException('O tempo disponível para os avisos OpenWeather foi esgotado.');
                }
                $result = $this->openWeather->get([
                    'type' => 'onecall', 'lat' => $cell['point']['latitude'], 'lon' => $cell['point']['longitude'],
                    'units' => 'metric', 'lang' => 'pt_br',
                ]);
                $entries = $result['data']['alerts'] ?? [];
                if (! is_array($entries) || ! array_is_list($entries)) {
                    throw new IntegrationException('A OpenWeather retornou avisos inconsistentes.');
                }
                $group = [];
                foreach ($entries as $entry) {
                    if (! is_array($entry) || ! is_int($entry['start'] ?? null) || ! is_int($entry['end'] ?? null)
                        || $entry['start'] <= 0 || $entry['end'] < $entry['start'] || $entry['end'] >= 7258118400
                        || ! is_string($entry['sender_name'] ?? null) || trim($entry['sender_name']) === ''
                        || ! is_string($entry['event'] ?? null) || trim($entry['event']) === '' || ! is_string($entry['description'] ?? null)) {
                        throw new IntegrationException('A OpenWeather retornou avisos incompletos ou inconsistentes.');
                    }
                    if ($entry['end'] <= now('UTC')->timestamp) {
                        continue;
                    }
                    $key = hash('sha256', json_encode([$entry['sender_name'], $entry['event'], $entry['start'], $entry['end']], JSON_THROW_ON_ERROR));
                    $group[$key] = [
                        'id' => $key, 'provider' => 'OpenWeather', 'severity' => null, 'url' => null,
                        'sender' => $entry['sender_name'], 'event' => $entry['event'],
                        'start' => CarbonImmutable::createFromTimestampUTC($entry['start'])->toISOString(),
                        'end' => CarbonImmutable::createFromTimestampUTC($entry['end'])->toISOString(),
                        'description' => $entry['description'], 'areaNames' => array_values(array_unique(array_column($cell['areas'], 'name'))),
                    ];
                }
                foreach ($group as $key => $alert) {
                    if (isset($alerts[$key])) {
                        $alerts[$key]['areaNames'] = array_values(array_unique([...$alerts[$key]['areaNames'], ...$alert['areaNames']]));
                    } else {
                        $alerts[$key] = $alert;
                    }
                }
                $covered += count($cell['areas']);
            } catch (IntegrationException $error) {
                $failures[] = $error->getMessage();
            }
        }

        return [
            'alerts' => array_values($alerts), 'coveredAreas' => $covered, 'status' => $failures === [] ? 'available' : 'limited',
            'detail' => $failures === [] ? null : implode(' ', array_unique($failures)),
        ];
    }

    private function success(array $data): array
    {
        return ['data' => $data, 'error' => null, 'status' => 200, 'retryAfter' => 0];
    }

    private function failure(WeatherForecastException $error): array
    {
        return ['data' => null, 'error' => $error->getMessage(), 'status' => $error->status, 'retryAfter' => $error->retryAfterSeconds];
    }

    private function compareRisks(array $left, array $right): int
    {
        return WeatherForecastData::LEVELS[$right['severity']] <=> WeatherForecastData::LEVELS[$left['severity']]
            ?: strcmp($left['date'], $right['date']);
    }
}
