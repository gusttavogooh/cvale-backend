<?php

namespace App\Services\Satellite;

use App\Exceptions\IntegrationException;
use App\Services\Weather\WeatherValues;
use Carbon\CarbonImmutable;

class CopernicusPolygonStatistics
{
    public function read(array $response, array $range, int $maximumPixels, bool $daily): array
    {
        $from = CarbonImmutable::parse($range['from'])->utc();
        $to = CarbonImmutable::parse($range['to'])->utc();
        $maximumIntervals = $daily ? (int) $from->diffInDays($to) : 1;
        $geometryPixels = $response['geometryPixelCount'] ?? null;
        if (($response['status'] ?? null) !== 'OK' || ! is_array($response['data'] ?? null)
            || ! array_is_list($response['data']) || count($response['data']) > $maximumIntervals
            || ! is_int($geometryPixels) || $geometryPixels < 0 || $geometryPixels > $maximumPixels) {
            $this->invalid();
        }
        $rows = [];
        foreach ($response['data'] as $entry) {
            $interval = is_array($entry) ? ($entry['interval'] ?? null) : null;
            if (! is_array($interval) || WeatherValues::instant($interval['from'] ?? null) === null
                || WeatherValues::instant($interval['to'] ?? null) === null) {
                $this->invalid();
            }
            $start = CarbonImmutable::parse($interval['from'])->utc();
            $end = CarbonImmutable::parse($interval['to'])->utc();
            if ($daily
                ? (! $start->equalTo($start->startOfDay()) || ! $end->equalTo($start->addDay()) || $start->lessThan($from) || $end->greaterThan($to))
                : (! $start->equalTo($from) || ! $end->equalTo($to))) {
                $this->invalid();
            }
            $date = $start->toDateString();
            if (isset($rows[$date])) {
                $this->invalid();
            }
            $stats = $entry['outputs']['index']['bands']['B0']['stats'] ?? null;
            $samples = is_array($stats) ? ($stats['sampleCount'] ?? null) : null;
            $noData = is_array($stats) ? ($stats['noDataCount'] ?? null) : null;
            if (! is_int($samples) || ! is_int($noData) || $samples < $geometryPixels || $samples > $maximumPixels
                || $noData < 0 || $noData > $samples || $samples - $noData > $geometryPixels) {
                $this->invalid();
            }
            $valid = $samples - $noData;
            $values = null;
            if ($valid > 0) {
                $mean = WeatherValues::number($stats['mean'] ?? null, -1, 1);
                $minimum = WeatherValues::number($stats['min'] ?? null, -1, 1);
                $maximum = WeatherValues::number($stats['max'] ?? null, -1, 1);
                if ($mean === null || $minimum === null || $maximum === null || $minimum > $mean || $mean > $maximum) {
                    $this->invalid();
                }
                $sourcePercentiles = $stats['percentiles'] ?? [];
                if (! is_array($sourcePercentiles)) {
                    $this->invalid();
                }
                $percentiles = [];
                foreach ([5, 25, 50, 75, 95] as $percentile) {
                    $value = null;
                    foreach ($sourcePercentiles as $key => $candidate) {
                        if (is_numeric($key) && (float) $key === (float) $percentile) {
                            if ($value !== null) {
                                $this->invalid();
                            }
                            $value = WeatherValues::number($candidate, -1, 1);
                            if ($value === null) {
                                $this->invalid();
                            }
                        }
                    }
                    $percentiles[$percentile] = $value;
                }
                $previous = $minimum;
                foreach ([...array_values($percentiles), $maximum] as $value) {
                    if ($value !== null) {
                        if ($value + 0.000001 < $previous) {
                            $this->invalid();
                        }
                        $previous = $value;
                    }
                }
                $deviation = isset($stats['stDev']) ? WeatherValues::number($stats['stDev'], 0, 2) : null;
                if (isset($stats['stDev']) && $deviation === null) {
                    $this->invalid();
                }
                $values = [
                    'mean' => $mean, 'median' => $percentiles[50], 'min' => $minimum, 'max' => $maximum,
                    'stdDev' => $deviation, 'p5' => $percentiles[5], 'p25' => $percentiles[25],
                    'p75' => $percentiles[75], 'p95' => $percentiles[95], 'validPixels' => $valid,
                    'totalPixels' => $geometryPixels, 'validCoverage' => $valid / $geometryPixels,
                ];
            }
            $rows[$date] = ['date' => $date, 'stats' => $values];
        }
        ksort($rows);

        return array_values($rows);
    }

    private function invalid(): never
    {
        throw new IntegrationException('A fonte orbital retornou estatísticas poligonais incompletas ou inconsistentes.');
    }
}
