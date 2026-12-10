<?php

namespace App\Services\Weather;

use App\Exceptions\IntegrationException;
use App\Services\Proagro\OpenMeteoBudget;
use App\Services\Proagro\WeatherForecastException;
use App\Services\ProviderHttp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class WeatherArchive
{
    public function __construct(private WeatherArchiveData $data, private OpenMeteoBudget $budget, private ProviderHttp $http) {}

    public function snapshot(array $settings, array $point, array $period, array $partialSnapshots = []): object
    {
        $this->assertSupportedPeriod($settings, $period);
        $point = ['latitude' => round($point['latitude'], 1), 'longitude' => round($point['longitude'], 1)];
        $standard = $settings['plan'] === 'standard';
        $queryHash = hash('sha256', json_encode([$settings['key'], $point, $period, $standard ? 'standard-past-days-v1' : 'archive-v1'], JSON_THROW_ON_ERROR));
        $lock = Cache::lock('weather:archive:'.$queryHash, 60);
        if (! $lock->get()) {
            throw new WeatherForecastException('Uma consulta deste histórico está em andamento. Tente novamente.', retryAfterSeconds: 5);
        }
        try {
            $cached = DB::table('climate_archive_snapshots')->where('query_hash', $queryHash)
                ->where('expires_at', '>', now('UTC'))->where(function ($query) use ($partialSnapshots): void {
                    $query->where(fn ($complete) => $complete->where('missing_days', 0)->where('missing_variables', 0));
                    if ($partialSnapshots !== []) {
                        $query->orWhereIn('id', $partialSnapshots);
                    }
                })
                ->orderByDesc('retrieved_at')->first();
            if ($cached !== null) {
                $this->validate($cached, $period);

                return $cached;
            }
            $this->budget->ensureNotPaused();
            $slot = $this->budget->acquireSlot();
            try {
                $this->budget->reserveQuota($settings['perMinute'], $settings['perDay']);
                try {
                    $response = $this->http->get('https://customer-api.open-meteo.com'.($standard ? '/v1/forecast' : '/v1/archive'), [
                        ...$point, 'apikey' => $settings['key'], 'start_date' => $period['fromDate'], 'end_date' => $period['toDate'],
                        'timezone' => 'auto', 'temperature_unit' => 'celsius', 'precipitation_unit' => 'mm', 'wind_speed_unit' => 'kmh',
                        'daily' => implode(',', array_keys(WeatherArchiveData::FIELDS)),
                    ], maxBytes: 4194304, timeout: 15);
                } catch (IntegrationException $error) {
                    throw new WeatherForecastException($error->getMessage());
                }
            } finally {
                $slot->release();
            }
            if ($response['status'] === 429) {
                $seconds = $this->budget->retryAfter($response['retryAfter']);
                $this->budget->pause($seconds);
                throw new WeatherForecastException('A Open-Meteo limitou o histórico. Aguarde antes de retomar.', 429, $seconds);
            }
            if ($response['status'] < 200 || $response['status'] >= 300) {
                Log::warning('Histórico meteorológico recusado.', ['stage' => 'provider_status', 'status' => $response['status']]);
                throw new WeatherForecastException(in_array($response['status'], [401, 403], true)
                    ? 'A Open-Meteo não autorizou o arquivo comercial. Verifique a credencial e a cobertura do plano.'
                    : 'A Open-Meteo não disponibilizou o histórico meteorológico.');
            }
            $model = $this->data->read($response['body'], $period);
            if (str_contains($model['payload'], $settings['key'])) {
                throw new WeatherForecastException('O fornecedor retornou um histórico inconsistente.');
            }
            $findings = $this->data->findings($model['days']);
            unset($model['days'], $response);
            $snapshot = [
                'id' => (string) Str::uuid(), 'query_hash' => $queryHash,
                'source_model' => $standard ? 'open-meteo-forecast/past-days-best_match' : 'open-meteo-archive/best_match',
                'from_date' => $period['fromDate'], 'to_date' => $period['toDate'],
                'requested_latitude' => $point['latitude'], 'requested_longitude' => $point['longitude'],
                'timezone' => $model['timezone'], 'missing_days' => $model['missingDays'],
                'missing_variables' => $model['daysWithMissingVariables'], 'payload' => $model['payload'],
                'integrity_hash' => hash('sha256', $model['payload']), 'retrieved_at' => now('UTC')->format('Y-m-d H:i:s.u'),
                'expires_at' => now('UTC')->addHours(6),
            ];
            DB::transaction(function () use ($snapshot, $findings): void {
                DB::table('climate_archive_snapshots')->insert($snapshot);
                foreach (array_chunk($findings, 250) as $chunk) {
                    DB::table('climate_archive_findings')->insert(array_map(fn (array $finding): array => [
                        ...$finding, 'snapshot_id' => $snapshot['id'],
                    ], $chunk));
                }
            });

            return (object) $snapshot;
        } finally {
            $lock->release();
        }
    }

    public function assertSupportedPeriod(array $settings, array $period): void
    {
        if ($settings['plan'] !== 'standard') {
            return;
        }
        $earliest = now('America/Sao_Paulo')->startOfDay()->subDays(59)->toDateString();
        if ($period['fromDate'] < $earliest) {
            throw new WeatherForecastException(
                "O plano Open-Meteo Standard está configurado para consultar até 60 dias, a partir de {$earliest}.",
                422,
            );
        }
    }

    public function validate(object $snapshot, array $period): array
    {
        if (! is_string($snapshot->payload) || ! hash_equals($snapshot->integrity_hash, hash('sha256', $snapshot->payload))) {
            DB::table('climate_archive_snapshots')->where('id', $snapshot->id)->update(['expires_at' => now('UTC')]);
            Log::error('Histórico meteorológico inconsistente.', ['stage' => 'snapshot_integrity']);
            throw new WeatherForecastException('A evidência meteorológica salva está inconsistente. Inicie outra consulta.');
        }
        $model = $this->data->read($snapshot->payload, $period);
        if ($model['missingDays'] !== (int) $snapshot->missing_days || $model['daysWithMissingVariables'] !== (int) $snapshot->missing_variables) {
            Log::error('Histórico meteorológico inconsistente.', ['stage' => 'snapshot_coverage']);
            throw new WeatherForecastException('A cobertura meteorológica salva está inconsistente.');
        }

        return $model;
    }
}
