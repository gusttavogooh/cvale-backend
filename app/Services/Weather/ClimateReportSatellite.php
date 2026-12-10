<?php

namespace App\Services\Weather;

use App\Models\User;
use App\Services\Proagro\WeatherForecastException;
use App\Services\Satellite\CopernicusCache;
use App\Services\Satellite\CopernicusInsights;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

class ClimateReportSatellite
{
    private const PRODUCT = 'Sentinel2L2A';

    private const LAYER = '3_NDVI';

    private const MINIMUM_VALID_COVERAGE = 0.5;

    private const CACHE_KIND = 'climate-ndvi';

    public function __construct(
        private CopernicusInsights $copernicus,
        private CopernicusCache $cache,
    ) {}

    public function build(User $user, string $areaId, array $period): array
    {
        $period = $this->period($areaId, $period);
        $catalog = $this->copernicus->search($user, [
            'areaId' => $areaId, 'itemType' => self::PRODUCT,
            'fromDate' => $period['fromDate'], 'toDate' => $period['toDate'],
        ]);
        $scenes = $catalog['features'];
        if ($scenes === []) {
            throw new WeatherForecastException(
                'O relatório exige evidência orbital, mas nenhuma cena Sentinel-2 L2A foi encontrada no período.'
            );
        }

        $selection = $this->copernicus->selection(
            $user, $catalog['queryId'], $scenes[0]['id'], self::LAYER
        );
        $key = hash('sha256', json_encode([
            'climate-report-satellite-v1', $selection['context']['hash'], $period,
            self::PRODUCT, self::LAYER, $scenes,
        ], JSON_THROW_ON_ERROR));
        $cached = $this->cache->get($key, $user->id, self::CACHE_KIND);
        if ($cached !== null) {
            $this->copernicus->currentSelection($user, $selection);

            return $cached['data'];
        }

        $statistics = $this->copernicus->polygonStatistics(
            $user,
            $selection,
            ['from' => $period['fromDate'], 'to' => $period['toDate']],
            [$selection['entry']['key']],
        );
        if (isset($statistics['processing'])) {
            throw new WeatherForecastException(
                'A série NDVI do relatório ainda está em processamento.', 202, 1
            );
        }

        $readings = [];
        $discarded = [];
        foreach ($statistics['rows'] as $row) {
            $stats = $row['stats'];
            if ($stats === null || $stats['validCoverage'] < self::MINIMUM_VALID_COVERAGE) {
                $discarded[] = $row['date'];

                continue;
            }
            $readings[] = [
                'date' => $row['date'], 'mean' => $stats['mean'], 'min' => $stats['min'], 'max' => $stats['max'],
                'sampleCount' => $stats['validPixels'], 'validRatio' => $stats['validCoverage'],
            ];
        }
        if ($readings === []) {
            throw new WeatherForecastException(
                'O relatório exige uma leitura NDVI utilizável, mas nuvens, sombras ou cobertura insuficiente impediram todas as leituras do período.'
            );
        }

        $byDate = array_column($readings, null, 'date');
        $reportScenes = array_map(fn (array $scene): array => [
            'id' => $scene['id'], 'queryId' => $catalog['queryId'], 'acquired' => $scene['acquired'],
            'cloud_cover' => $scene['cloud_cover'], 'itemType' => self::PRODUCT,
            'ndvi' => $byDate[substr($scene['acquired'], 0, 10)]['mean'] ?? null,
        ], $scenes);
        $evidenceDate = $readings[array_key_last($readings)]['date'];
        $evidence = current(array_filter(
            $scenes, fn (array $scene): bool => substr($scene['acquired'], 0, 10) === $evidenceDate
        ));
        if (! is_array($evidence)) {
            throw new WeatherForecastException(
                'A leitura NDVI utilizável não possui uma cena Sentinel-2 correspondente no catálogo do relatório.'
            );
        }

        $payload = [
            'scenes90d' => count($scenes),
            'clearScenes90d' => count(array_filter(
                $scenes, fn (array $scene): bool => $scene['cloud_cover'] !== null && $scene['cloud_cover'] <= 0.2
            )),
            'latestSceneAt' => $scenes[0]['acquired'],
            'latestCloudCover' => $scenes[0]['cloud_cover'],
            'interpretation' => 'NDVI Sentinel-2 L2A calculado na geometria da gleba; leituras com menos de 50% de cobertura válida foram descartadas.',
            'scenes' => $reportScenes,
            'evidenceScene' => [
                'id' => $evidence['id'], 'acquired' => $evidence['acquired'], 'cloudCover' => $evidence['cloud_cover'],
                'itemType' => self::PRODUCT, 'rule' => 'latest_valid_ndvi',
            ],
            'ndvi' => ['status' => 'available', 'readings' => $readings, 'discardedDates' => $discarded, 'error' => null],
        ];
        $stored = $this->cache->put(
            $key, $user->id, self::CACHE_KIND, $selection['context']['hash'], $payload,
            fn () => $this->copernicus->currentSelection($user, $selection),
            pinnedKeys: [$selection['entry']['key']],
        );

        return $stored['data'];
    }

    private function period(string $areaId, array $period): array
    {
        $plotId = str_starts_with($areaId, 'proagro-') ? substr($areaId, strlen('proagro-')) : '';
        if (! Str::isUuid($plotId) || count($period) !== 2
            || ! array_key_exists('fromDate', $period) || ! array_key_exists('toDate', $period)) {
            throw new WeatherForecastException('Informe uma gleba Proagro e um período orbital válidos.', 422);
        }
        foreach (['fromDate', 'toDate'] as $key) {
            if (! is_string($period[$key]) || ! preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $period[$key])) {
                throw new WeatherForecastException('Informe uma gleba Proagro e um período orbital válidos.', 422);
            }
        }
        try {
            $from = CarbonImmutable::createFromFormat('!Y-m-d', $period['fromDate'], 'UTC');
            $to = CarbonImmutable::createFromFormat('!Y-m-d', $period['toDate'], 'UTC');
        } catch (\Throwable) {
            throw new WeatherForecastException('Informe uma gleba Proagro e um período orbital válidos.', 422);
        }
        if ($from->toDateString() !== $period['fromDate'] || $to->toDateString() !== $period['toDate']
            || $from->greaterThan($to) || $from->lessThan(CarbonImmutable::parse('2015-06-23', 'UTC'))
            || $to->greaterThan(now('UTC')->startOfDay()) || $from->diffInDays($to) > 400) {
            throw new WeatherForecastException('Informe um período orbital válido de até 401 dias.', 422);
        }

        return ['fromDate' => $period['fromDate'], 'toDate' => $period['toDate']];
    }
}
