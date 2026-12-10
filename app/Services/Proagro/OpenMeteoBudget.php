<?php

namespace App\Services\Proagro;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

class OpenMeteoBudget
{
    public const UNAVAILABLE = 'A previsão meteorológica não está habilitada neste ambiente.';

    /** @return array<string, bool> Local checks only; never reads usage or contacts the provider. */
    public function configurationChecks(): array
    {
        $rawKey = config('services.open_meteo.key');
        $key = is_string($rawKey) ? trim($rawKey) : '';

        return [
            'debugDisabled' => config('app.debug') === false,
            'commercialMode' => config('services.open_meteo.mode') === 'commercial',
            'supportedPlan' => in_array(config('services.open_meteo.plan'), ['standard', 'professional', 'enterprise'], true),
            'keyPresent' => $key !== '',
            'keyFormatAcceptedByGate' => $key !== '' && strlen($key) <= 512
                && ! preg_match('/[\x00-\x1f\x7f]/', (string) $rawKey)
                && ! preg_match('/\A<[^<>]*>\z/', $key),
            'perMinuteValid' => $this->limit(config('services.open_meteo.per_minute'), 6000) !== null,
            'perDayValid' => $this->limit(config('services.open_meteo.per_day'), 100000) !== null,
        ];
    }

    /** @return array{key: string, plan: string, perMinute: int, perDay: int}|null */
    public function settings(): ?array
    {
        $enabled = config('services.open_meteo.enabled');
        if ($enabled === false) {
            return null;
        }
        if ($enabled !== true || in_array(false, $this->configurationChecks(), true)) {
            Log::error('Previsão meteorológica indisponível.', ['stage' => 'configuration']);
            throw new WeatherForecastException('A previsão meteorológica está indisponível neste ambiente.');
        }

        return [
            'key' => trim(config('services.open_meteo.key')),
            'plan' => config('services.open_meteo.plan'),
            'perMinute' => (int) config('services.open_meteo.per_minute'),
            'perDay' => (int) config('services.open_meteo.per_day'),
        ];
    }

    public function acquireSlot(): Lock
    {
        for ($index = 0; $index < 3; $index++) {
            $slot = Cache::lock("weather:forecast:slot:{$index}", 30);
            if ($slot->get()) {
                return $slot;
            }
        }

        throw new WeatherForecastException('Há consultas meteorológicas em andamento. Tente novamente.', retryAfterSeconds: 5);
    }

    public function ensureNotPaused(): void
    {
        $until = Cache::get('weather:forecast:pause');
        if ($until !== null && ! is_int($until)) {
            Log::error('Previsão meteorológica indisponível.', ['stage' => 'invalid_pause']);
            throw new WeatherForecastException('O estado das consultas meteorológicas está inconsistente.');
        }
        if (is_int($until) && $until > now('UTC')->timestamp) {
            throw new WeatherForecastException(
                'As consultas meteorológicas estão temporariamente pausadas.',
                429,
                $until - now('UTC')->timestamp,
            );
        }
    }

    public function reserveQuota(int $perMinute, int $perDay): void
    {
        $lock = Cache::lock('weather:forecast:quota-lock', 5);
        if (! $lock->get()) {
            throw new WeatherForecastException('A cota meteorológica está sendo atualizada. Tente novamente.', retryAfterSeconds: 5);
        }
        try {
            $this->ensureNotPaused();
            foreach ([['weather:forecast:minute', $perMinute], ['weather:forecast:day', $perDay]] as [$key, $maximum]) {
                if (RateLimiter::tooManyAttempts($key, $maximum)) {
                    throw new WeatherForecastException(
                        'O limite local de consultas meteorológicas foi atingido.',
                        429,
                        max(1, RateLimiter::availableIn($key)),
                    );
                }
            }
            RateLimiter::hit('weather:forecast:minute', 60);
            RateLimiter::hit('weather:forecast:day', 86400);
        } finally {
            $lock->release();
        }
    }

    public function pause(int $seconds): void
    {
        $lock = Cache::lock('weather:forecast:quota-lock', 5);
        try {
            $lock->block(3);
        } catch (LockTimeoutException) {
            Log::warning('Previsão meteorológica indisponível.', ['stage' => 'pause_lock']);
            throw new WeatherForecastException('Não foi possível registrar a pausa das consultas meteorológicas.');
        }
        try {
            $until = max((int) Cache::get('weather:forecast:pause', 0), now('UTC')->timestamp + $seconds);
            Cache::put('weather:forecast:pause', $until, max(1, $until - now('UTC')->timestamp));
        } finally {
            $lock->release();
        }
    }

    public function retryAfter(?string $value): int
    {
        if ($value === null || trim($value) === '') {
            return 60;
        }
        $value = trim($value);
        if (ctype_digit($value)) {
            return max(1, min(86400, (int) $value));
        }
        $time = strtotime($value);

        return $time === false ? 60 : max(1, min(86400, $time - now('UTC')->timestamp));
    }

    private function limit(mixed $value, int $maximum): ?int
    {
        if ((! is_int($value) && ! is_string($value))
            || ! preg_match('/\A[1-9][0-9]{0,5}\z/', (string) $value)
            || (int) $value > $maximum) {
            return null;
        }

        return (int) $value;
    }
}
