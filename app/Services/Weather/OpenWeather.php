<?php

namespace App\Services\Weather;

use App\Exceptions\IntegrationException;
use App\Services\ProviderHttp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use JsonException;

class OpenWeather
{
    private const URLS = [
        'onecall' => 'https://api.openweathermap.org/data/3.0/onecall',
        'overview' => 'https://api.openweathermap.org/data/3.0/onecall/overview',
        'geocode' => 'https://api.openweathermap.org/geo/1.0/reverse',
    ];

    public function __construct(private ProviderHttp $http) {}

    /** @return array<string, bool> Local checks only; does not read remote subscription or usage. */
    public function configurationChecks(): array
    {
        $key = config('services.openweather.key');
        $seconds = config('services.openweather.cache_seconds');
        $overviewSeconds = config('services.openweather.overview_cache_seconds');
        $decimals = config('services.openweather.snap_decimals');

        return [
            'debugDisabled' => config('app.debug') === false,
            'keyPresent' => is_string($key) && trim($key) !== '',
            'keyFormatAcceptedByGate' => is_string($key) && preg_match('/\A[A-Za-z0-9_-]{10,256}\z/', trim($key)) === 1,
            'cacheLifetimeValid' => is_numeric($seconds) && $seconds >= 1 && $seconds <= 86400,
            'overviewCacheLifetimeValid' => is_numeric($overviewSeconds) && $overviewSeconds >= 1 && $overviewSeconds <= 86400,
            'coordinatePrecisionValid' => is_int($decimals) && $decimals >= 0 && $decimals <= 4,
        ];
    }

    public function get(array $input): array
    {
        if (config('services.openweather.enabled') !== true) {
            throw new IntegrationException('A consulta OpenWeather está desabilitada no backend.');
        }
        if (in_array(false, $this->configurationChecks(), true)) {
            throw new IntegrationException('Revise a configuração OpenWeather e mantenha APP_DEBUG=false.');
        }
        $key = trim(config('services.openweather.key'));
        $seconds = config('services.openweather.cache_seconds');
        $overviewSeconds = config('services.openweather.overview_cache_seconds');
        $decimals = config('services.openweather.snap_decimals');
        $type = $input['type'] ?? 'onecall';
        $query = [
            'lat' => round((float) $input['lat'], $decimals),
            'lon' => round((float) $input['lon'], $decimals),
            'appid' => $key,
        ];
        if ($type === 'geocode') {
            $query['limit'] = 1;
        } else {
            $query['units'] = $input['units'] ?? 'metric';
            $query['lang'] = $input['lang'] ?? 'pt_br';
            if ($type === 'onecall') {
                $query['exclude'] = 'minutely';
            }
        }
        $ttl = match ($type) {
            'geocode' => 86400,
            'overview' => (int) $overviewSeconds,
            default => (int) $seconds,
        };
        $scope = 'openweather:'.hash('sha256', $key);
        $cacheKey = $scope.':'.hash('sha256', json_encode([$type, $query], JSON_THROW_ON_ERROR));
        $cached = Cache::get($cacheKey);
        if ($cached !== null) {
            return $this->cached($cached);
        }
        $lock = Cache::lock($cacheKey.':lock', 20);
        if (! $lock->get()) {
            throw new IntegrationException('A consulta meteorológica já está em andamento.', retryAfterSeconds: 3);
        }
        try {
            $cached = Cache::get($cacheKey);
            if ($cached !== null) {
                return $this->cached($cached);
            }
            $this->quota($scope);
            $result = $this->http->get(self::URLS[$type], $query);
            if ($result['status'] === 429) {
                $retry = is_string($result['retryAfter']) && ctype_digit($result['retryAfter'])
                    ? max(1, min(3600, (int) $result['retryAfter'])) : 60;
                Cache::put($scope.':pause', now('UTC')->timestamp + $retry, $retry);
                throw new IntegrationException('A OpenWeather limitou as consultas. Aguarde antes de tentar novamente.', 429, $retry);
            }
            if ($result['status'] < 200 || $result['status'] >= 300) {
                Log::warning('Consulta OpenWeather recusada.', ['status' => $result['status'], 'type' => $type]);
                throw new IntegrationException('A OpenWeather não disponibilizou os dados. Confira a configuração e a assinatura.');
            }
            $data = $this->normalize($type, $result['body']);
            if (str_contains(json_encode($data, JSON_THROW_ON_ERROR), $key)) {
                throw new IntegrationException('A OpenWeather devolveu uma resposta inconsistente.');
            }
            $entry = ['data' => $data, 'expires' => now('UTC')->timestamp + $ttl];
            Cache::put($cacheKey, $entry, $ttl);

            return ['data' => $data, 'cache' => 'MISS', 'remainingMs' => $ttl * 1000];
        } finally {
            $lock->release();
        }
    }

    private function cached(mixed $entry): array
    {
        if (! is_array($entry) || ! is_array($entry['data'] ?? null) || ! is_int($entry['expires'] ?? null)) {
            throw new IntegrationException('O cache meteorológico está inconsistente.');
        }

        return [
            'data' => $entry['data'], 'cache' => 'HIT',
            'remainingMs' => max(0, $entry['expires'] - now('UTC')->timestamp) * 1000,
        ];
    }

    private function quota(string $scope): void
    {
        $lock = Cache::lock($scope.':quota-lock', 5);
        if (! $lock->get()) {
            throw new IntegrationException('A cota meteorológica está sendo atualizada.', retryAfterSeconds: 3);
        }
        try {
            $pause = Cache::get($scope.':pause');
            if ($pause !== null && ! is_int($pause)) {
                throw new IntegrationException('O controle de consultas OpenWeather está inconsistente.');
            }
            if (is_int($pause) && $pause > now('UTC')->timestamp) {
                throw new IntegrationException('As consultas OpenWeather estão temporariamente pausadas.', 429, $pause - now('UTC')->timestamp);
            }
            foreach ([['minute', 20], ['day', 1000]] as [$period, $maximum]) {
                if (RateLimiter::tooManyAttempts($scope.':'.$period, $maximum)) {
                    throw new IntegrationException('O limite local de consultas OpenWeather foi atingido.', 429, max(1, RateLimiter::availableIn($scope.':'.$period)));
                }
            }
            RateLimiter::hit($scope.':minute', 60);
            RateLimiter::hit($scope.':day', 86400);
        } finally {
            $lock->release();
        }
    }

    private function normalize(string $type, string $body): array
    {
        try {
            $payload = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new IntegrationException('A OpenWeather não retornou JSON válido.');
        }
        if (! is_array($payload)) {
            throw new IntegrationException('A OpenWeather não retornou os dados esperados.');
        }
        if ($type === 'geocode') {
            $rules = [
                'locations' => ['present', 'array', 'list', 'max:1'],
                'locations.*.name' => ['required', 'string', 'max:200'],
                'locations.*.state' => ['sometimes', 'nullable', 'string', 'max:200'],
                'locations.*.country' => ['sometimes', 'nullable', 'string', 'size:2'],
                'locations.*.local_names' => ['sometimes', 'array'],
                'locations.*.local_names.pt' => ['sometimes', 'nullable', 'string', 'max:200'],
            ];
            $data = $this->validated(['locations' => $payload], $rules)['locations'];
            $location = $data[0] ?? null;

            return [
                'name' => $location['local_names']['pt'] ?? $location['name'] ?? null,
                'state' => $location['state'] ?? null, 'country' => $location['country'] ?? null,
            ];
        }
        $rules = [
            'lat' => ['required', 'numeric:strict', 'between:-90,90'],
            'lon' => ['required', 'numeric:strict', 'between:-180,180'],
        ];
        if ($type === 'overview') {
            return $this->validated($payload, [
                ...$rules, 'tz' => ['required', 'string', 'max:128'],
                'date' => ['required', 'date_format:Y-m-d'],
                'units' => ['required', 'string', 'max:32'],
                'weather_overview' => ['required', 'string', 'max:20000'],
            ]);
        }
        $rules += [
            'timezone' => ['required', 'string', 'max:128'],
            'timezone_offset' => ['required', 'integer:strict', 'between:-50400,50400'],
            'current' => ['required', 'array'],
            'hourly' => ['required', 'array', 'list', 'min:1', 'max:120'],
            'daily' => ['required', 'array', 'list', 'min:1', 'max:16'],
            'alerts' => ['sometimes', 'array', 'list', 'max:100'],
            'alerts.*.sender_name' => ['required', 'string', 'max:500'],
            'alerts.*.event' => ['required', 'string', 'max:500'],
            'alerts.*.start' => ['required', 'integer:strict', 'min:1'],
            'alerts.*.end' => ['required', 'integer:strict', 'min:1'],
            'alerts.*.description' => ['required', 'string', 'max:20000'],
            'alerts.*.tags' => ['sometimes', 'array', 'list', 'max:50'],
            'alerts.*.tags.*' => ['string', 'max:200'],
        ];
        foreach (['current', 'hourly.*', 'daily.*'] as $prefix) {
            $rules[$prefix.'.dt'] = ['required', 'integer:strict', 'min:1'];
            $rules[$prefix.'.weather'] = ['required', 'array', 'list', 'min:1', 'max:10'];
            foreach (['main', 'description', 'icon'] as $field) {
                $rules[$prefix.'.weather.*.'.$field] = ['required', 'string', 'max:300'];
            }
            $rules[$prefix.'.weather.*.id'] = ['required', 'integer:strict', 'between:0,10000'];
            foreach (['pressure', 'humidity', 'dew_point', 'uvi', 'clouds', 'wind_speed', 'wind_deg'] as $field) {
                $rules[$prefix.'.'.$field] = ['required', 'numeric:strict', 'between:-1000,1000000'];
            }
            $rules[$prefix.'.wind_gust'] = ['sometimes', 'numeric:strict', 'between:0,10000'];
            if ($prefix === 'daily.*') {
                $rules[$prefix.'.temp'] = ['required', 'array'];
                $rules[$prefix.'.feels_like'] = ['required', 'array'];
                foreach (['day', 'night', 'eve', 'morn'] as $field) {
                    $rules[$prefix.'.temp.'.$field] = ['required', 'numeric:strict', 'between:-1000,2000'];
                    $rules[$prefix.'.feels_like.'.$field] = ['required', 'numeric:strict', 'between:-1000,2000'];
                }
                foreach (['min', 'max'] as $field) {
                    $rules[$prefix.'.temp.'.$field] = ['required', 'numeric:strict', 'between:-1000,2000'];
                }
                $rules[$prefix.'.summary'] = ['sometimes', 'string', 'max:2000'];
                foreach (['rain', 'snow'] as $field) {
                    $rules[$prefix.'.'.$field] = ['sometimes', 'numeric:strict', 'between:0,100000'];
                }
            } else {
                foreach (['temp', 'feels_like', 'visibility'] as $field) {
                    $rules[$prefix.'.'.$field] = ['required', 'numeric:strict', 'between:-1000,1000000'];
                }
                foreach (['rain', 'snow'] as $field) {
                    $rules[$prefix.'.'.$field] = ['sometimes', 'array'];
                    $rules[$prefix.'.'.$field.'.1h'] = ['required_with:'.$prefix.'.'.$field, 'numeric:strict', 'between:0,100000'];
                }
            }
            if ($prefix !== 'hourly.*') {
                foreach (['sunrise', 'sunset'] as $field) {
                    // One Call 3.0 omits solar times during polar day/night.
                    $rules[$prefix.'.'.$field] = ['sometimes', 'integer:strict', 'min:1'];
                }
            }
            if ($prefix !== 'current') {
                $rules[$prefix.'.pop'] = ['required', 'numeric:strict', 'between:0,1'];
            }
            if ($prefix === 'daily.*') {
                foreach (['moonrise', 'moonset'] as $field) {
                    $rules[$prefix.'.'.$field] = ['required', 'integer:strict', 'min:0'];
                }
                $rules[$prefix.'.moon_phase'] = ['required', 'numeric:strict', 'between:0,1'];
            }
        }

        return $this->validated($payload, $rules);
    }

    private function validated(array $payload, array $rules): array
    {
        $validator = Validator::make($payload, $rules);
        if ($validator->fails()) {
            throw new IntegrationException('A OpenWeather retornou dados incompletos ou inconsistentes.');
        }

        return $validator->validated();
    }
}
