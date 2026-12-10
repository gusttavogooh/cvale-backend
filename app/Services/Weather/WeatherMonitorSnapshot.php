<?php

namespace App\Services\Weather;

use App\Services\Proagro\WeatherForecastData;
use App\Services\Proagro\WeatherForecastException;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Facades\Log;
use JsonException;

class WeatherMonitorSnapshot
{
    public const FORMAT = 'weather-monitor-result/1.0.0-laravel';

    public function read(object $row): array
    {
        if (! is_string($row->result_payload) || strlen($row->result_payload) > 65536
            || ! is_string($row->integrity_hash) || ! hash_equals($row->integrity_hash, hash('sha256', $row->result_payload))) {
            $this->inconsistent();
        }
        try {
            $result = json_decode($row->result_payload, true, 32, JSON_THROW_ON_ERROR);
            if (! is_array($result) || ($result['version'] ?? null) !== self::FORMAT
                || ! is_string($result['retrievedAt'] ?? null) || ! is_string($result['validUntil'] ?? null)
                || ! array_key_exists('sourceIssuedAt', $result) || $result['sourceIssuedAt'] !== null
                || ! is_array($result['risks'] ?? null) || ! array_is_list($result['risks']) || count($result['risks']) > 100
                || ($result['missingFields'] ?? null) !== [] || $row->status !== 'completed'
                || ($result['riskLevel'] ?? null) !== $row->risk_level || $row->checked_at === null || $row->valid_until === null) {
                $this->inconsistent();
            }
            $retrieved = CarbonImmutable::parse($result['retrievedAt']);
            $expires = CarbonImmutable::parse($result['validUntil']);
            if ($retrieved->toISOString() !== CarbonImmutable::parse($row->checked_at, 'UTC')->toISOString()
                || $expires->toISOString() !== CarbonImmutable::parse($row->valid_until, 'UTC')->toISOString()
                || $retrieved->greaterThan(CarbonImmutable::now('UTC')) || ! $expires->equalTo($retrieved->addHour())) {
                $this->inconsistent();
            }
            $level = 'none';
            foreach ($result['risks'] as $risk) {
                if (! is_array($risk) || ! is_string($risk['type'] ?? null) || trim($risk['type']) === ''
                    || ! is_string($risk['title'] ?? null) || trim($risk['title']) === '' || strlen($risk['title']) > 640
                    || ! is_string($risk['description'] ?? null) || trim($risk['description']) === '' || strlen($risk['description']) > 4000
                    || ! is_string($risk['severity'] ?? null) || ! isset(WeatherForecastData::LEVELS[$risk['severity']])
                    || ! is_string($risk['startsAt'] ?? null) || ! is_string($risk['endsAt'] ?? null)) {
                    $this->inconsistent();
                }
                $start = CarbonImmutable::parse($risk['startsAt']);
                $end = CarbonImmutable::parse($risk['endsAt']);
                if ($start->greaterThanOrEqualTo($end) || $start->lessThan($retrieved->startOfDay())
                    || $end->greaterThan($retrieved->startOfDay()->addDays(7))) {
                    $this->inconsistent();
                }
                if ($level === 'none' || WeatherForecastData::LEVELS[$risk['severity']] > WeatherForecastData::LEVELS[$level]) {
                    $level = $risk['severity'];
                }
            }
            if ($level !== $result['riskLevel']) {
                $this->inconsistent();
            }
        } catch (JsonException|InvalidFormatException) {
            $this->inconsistent();
        }

        return $result;
    }

    private function inconsistent(): never
    {
        Log::error('Monitoramento meteorológico indisponível.', ['stage' => 'inconsistent_snapshot']);
        throw new WeatherForecastException('O retrato do monitoramento está inconsistente. Inicie outra verificação.');
    }
}
