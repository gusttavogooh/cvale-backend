<?php

namespace App\Services\Proagro;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WeatherForecast
{
    public function __construct(
        private AreaValidation $geometry,
        private OpenMeteoTransport $transport,
        private PortfolioAccess $access,
        private OpenMeteoBudget $budget,
        private WeatherForecastData $data,
    ) {}

    public function show(User $user, string $plotId): array
    {
        $snapshot = $this->snapshot($user, $plotId);
        $settings = $this->budget->settings();

        return [
            'available' => $settings !== null,
            'message' => $settings === null ? OpenMeteoBudget::UNAVAILABLE : null,
            'forecast' => $settings === null ? null : $this->cached($this->cacheKey($user, $plotId, $snapshot->geometry_wkt)),
        ];
    }

    public function update(User $user, string $plotId, ?string $expectedGeometryHash = null): array
    {
        $snapshot = $this->snapshot($user, $plotId);
        if ($expectedGeometryHash !== null && ! hash_equals($expectedGeometryHash, hash('sha256', $snapshot->geometry_wkt ?? ''))) {
            throw new WeatherForecastException('A geometria mudou. Inicie outra verificação para a área atual.', 409);
        }
        $settings = $this->budget->settings();
        if ($settings === null) {
            throw new WeatherForecastException(OpenMeteoBudget::UNAVAILABLE);
        }

        $key = $this->cacheKey($user, $plotId, $snapshot->geometry_wkt);
        $lock = Cache::lock("{$key}:lock", 75);
        if (! $lock->get()) {
            throw new WeatherForecastException('Já há uma consulta para esta gleba em andamento.', retryAfterSeconds: 5);
        }
        try {
            $this->budget->ensureNotPaused();
            $point = $this->geometry->representativePoint($snapshot->geometry_wkt);
            $slot = $this->budget->acquireSlot();
            try {
                $this->budget->reserveQuota($settings['perMinute'], $settings['perDay']);
                $response = $this->transport->forecast($settings['key'], $point);
            } finally {
                $slot->release();
            }
            if ($response['status'] === 429) {
                $seconds = $this->budget->retryAfter($response['retryAfter']);
                $this->budget->pause($seconds);
                throw new WeatherForecastException(
                    'O fornecedor limitou as consultas meteorológicas. Aguarde antes de tentar novamente.',
                    429,
                    $seconds,
                );
            }
            if ($response['status'] < 200 || $response['status'] >= 300) {
                Log::warning('Previsão meteorológica indisponível.', ['stage' => 'provider_status', 'status' => $response['status']]);
                throw new WeatherForecastException('O fornecedor da previsão meteorológica está indisponível.');
            }
            $forecast = $this->parse($response['body'], $plotId);

            DB::transaction(function () use ($user, $plotId, $snapshot, $key, $forecast): void {
                $owner = $this->access->lockImporter($user);
                $current = $this->access->plotSnapshot($owner, $plotId);
                if ($current === null || $current->geometry_wkt !== $snapshot->geometry_wkt) {
                    throw new WeatherForecastException(
                        'A gleba ou o acesso mudou durante a consulta. Atualize a operação e tente novamente.',
                        409,
                    );
                }
                $expires = CarbonImmutable::parse($forecast['validUntil'])->timestamp;
                $ttl = $expires - now('UTC')->timestamp;
                if ($ttl <= 0) {
                    throw new WeatherForecastException('A previsão recebida venceu durante a consulta. Tente novamente.');
                }
                Cache::put($key, ['expires' => $expires, 'forecast' => $forecast], $ttl);
            });

            return ['available' => true, 'message' => null, 'forecast' => $forecast];
        } finally {
            $lock->release();
        }
    }

    private function snapshot(User $user, string $plotId): object
    {
        $plot = $this->access->plotSnapshot($user, $plotId);
        abort_if($plot === null, 404, 'Gleba não encontrada para este perfil.');

        return $plot;
    }

    private function cacheKey(User $user, string $plotId, string $geometry): string
    {
        return 'weather:forecast:'.hash('sha256', $user->getKey().'|'.$plotId.'|'.hash('sha256', $geometry));
    }

    private function cached(string $key): ?array
    {
        $value = Cache::get($key);
        if ($value === null) {
            return null;
        }
        if (! is_array($value) || ! is_int($value['expires'] ?? null) || ! is_array($value['forecast'] ?? null)) {
            Log::error('Previsão meteorológica indisponível.', ['stage' => 'invalid_cache']);
            Cache::forget($key);
            throw new WeatherForecastException('A previsão salva está inconsistente. Consulte novamente.');
        }
        if ($value['expires'] <= now('UTC')->timestamp) {
            Cache::forget($key);

            return null;
        }

        return $value['forecast'];
    }

    private function parse(string $body, string $plotId): array
    {
        $forecast = $this->data->read($body, 7, 'daily', true);
        $days = array_map(fn (array $day): array => [
            'date' => $day['date'], 'weatherCode' => $day['weatherCode'],
            'minimumC' => $day['minTemp'], 'maximumC' => $day['maxTemp'],
            'rainMm' => $day['rainMm'], 'rainProbability' => $day['rainProbability'], 'windKmh' => $day['windKmh'],
            'gustKmh' => $day['gustKmh'], 'evapotranspirationMm' => $day['evapotranspirationMm'],
        ], $forecast['timeline']);

        return [
            'version' => 'weather-forecast/1',
            'plotId' => $plotId,
            'retrievedAt' => $forecast['retrievedAt'],
            'validUntil' => $forecast['validUntil'],
            'timezone' => 'UTC',
            'sourceIssuedAt' => null,
            'riskLevel' => $forecast['severity'] === 'low' ? 'none' : $forecast['severity'],
            'risks' => $forecast['risks'],
            'days' => $days,
        ];
    }
}
