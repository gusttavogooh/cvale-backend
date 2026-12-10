<?php

namespace App\Services\Weather;

use App\Services\Proagro\WeatherForecastException;
use Carbon\CarbonImmutable;

/** Describes rules already applied by WeatherForecastData; never reclassifies observations as model risks. */
class WeatherOccurrenceCriteria
{
    public const RULESET = 'WeatherForecastData::dailyRisks/daily-utc-v1-laravel';

    public function forRisk(array $risk): array
    {
        $rules = [
            'frost' => [
                'trigger' => 'Temperatura mínima prevista ≤ 3 °C.',
                'levels' => 'Alta: mínima > 0 e ≤ 3 °C; crítica: mínima ≤ 0 °C.',
                'severities' => ['high', 'critical'],
            ],
            'flood' => [
                'trigger' => 'Precipitação prevista em 24 h ≥ 30 mm.',
                'levels' => 'Moderada: ≥ 30 e < 50 mm; alta: ≥ 50 e < 80 mm; crítica: ≥ 80 mm.',
                'severities' => ['moderate', 'high', 'critical'],
            ],
            'heat' => [
                'trigger' => 'Temperatura máxima prevista ≥ 35 °C.',
                'levels' => 'Moderada: ≥ 35 e < 38 °C; alta: ≥ 38 e < 40 °C; crítica: ≥ 40 °C.',
                'severities' => ['moderate', 'high', 'critical'],
            ],
            'wind' => [
                'trigger' => 'Rajada máxima prevista ≥ 45 km/h.',
                'levels' => 'Moderada: ≥ 45 e < 60 km/h; alta: ≥ 60 e < 80 km/h; crítica: ≥ 80 km/h.',
                'severities' => ['moderate', 'high', 'critical'],
            ],
            'storm' => [
                'trigger' => 'Código meteorológico WMO previsto ≥ 95, entre os códigos aceitos pelo monitoramento.',
                'levels' => 'Moderada: código 95; alta: códigos 96, 97 ou 99. Código compatível não confirma granizo.',
                'severities' => ['moderate', 'high'],
            ],
            'drought' => [
                'trigger' => 'No horizonte completo de 7 dias: ≥ 5 dias com chuva < 1 mm, chuva total ≤ 15 mm e ET₀ − chuva ≥ 10 mm.',
                'levels' => 'Moderada; a regra alta exige ≥ 10 dias secos e ET₀ − chuva ≥ 25 mm, portanto não é atingível no horizonte de 7 dias.',
                'severities' => ['moderate'],
            ],
        ];
        $rule = $rules[$risk['type']] ?? null;
        if ($rule === null || ! in_array($risk['severity'], $rule['severities'], true)) {
            throw new WeatherForecastException('O snapshot local não possui um critério meteorológico reconhecido.');
        }
        $start = CarbonImmutable::parse($risk['startsAt'])->utc();
        $end = CarbonImmutable::parse($risk['endsAt'])->utc();
        if (! $start->isStartOfDay() || ! $end->isStartOfDay()
            || ! $end->equalTo($start->addDays($risk['type'] === 'drought' ? 7 : 1))) {
            throw new WeatherForecastException('O período do indício não corresponde ao contrato diário UTC.');
        }

        return [
            'ruleset' => self::RULESET, 'type' => $risk['type'],
            'trigger' => $rule['trigger'], 'levels' => $rule['levels'],
            'evaluation' => 'Risco já calculado no snapshot local completo; não houve nova aquisição ou confirmação de dano.',
        ];
    }
}
