<?php

namespace App\Services\IntegrationPortal;

use App\Exceptions\IntegrationException;
use App\Http\Controllers\OfficialWeatherController;
use App\Http\Controllers\OfficialWeatherHistoryController;
use App\Http\Controllers\ProagroOperationController;
use App\Models\User;
use App\Services\Proagro\Portfolio;
use App\Services\Weather\CurrentWeather;
use App\Services\Weather\OfficialWeatherHistory;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class WorkflowPortfolio
{
    public const FIELDS = [
        'portfolio_operations' => ['uf', 'cultura', 'cooperativa', 'status', 'id', 'q', 'refBacen', 'geometry', 'limit'],
        'portfolio_map' => ['cursor', 'operationId', 'limit'],
        'portfolio_geometry' => ['id'],
        'portfolio_update_status' => ['id', 'status'],
        'official_weather_current' => ['areaId'],
        'official_weather_saved' => ['areaId', 'fromDate', 'toDate'],
        'official_weather_acquire' => ['areaId', 'fromDate', 'toDate'],
        ...WorkflowWeatherAndSatellite::FIELDS,
    ];

    public const WRITE = 'portfolio_update_status';

    public const WRITES = [self::WRITE, 'official_weather_acquire', 'proagro_forecast_refresh'];

    public function __construct(
        private ProagroOperationController $controller,
        private Portfolio $portfolio,
        private OfficialWeatherController $currentController,
        private OfficialWeatherHistoryController $historyController,
        private CurrentWeather $current,
        private OfficialWeatherHistory $history,
        private ThrottleRequests $throttle,
        private WorkflowWeatherAndSatellite $weatherAndSatellite,
    ) {}

    public static function acceptsStructuredBinding(string $type, string $field): bool
    {
        return $type === 'forecast_intelligence' && $field === 'areas';
    }

    public static function valid(array $node): bool
    {
        $type = $node['type'];
        $config = $node['config'];
        $parameters = $config['parameters'] ?? [];
        $bindings = $config['bindings'] ?? [];
        if (! is_array($parameters) || ! is_array($bindings)
            || array_diff(array_keys($parameters), self::FIELDS[$type])
            || array_filter($parameters, fn ($value, $field) => ! is_string($value)
                || strlen($value) > (self::acceptsStructuredBinding($type, $field) ? WorkflowWeatherAndSatellite::AREAS_JSON_LIMIT : 1020), ARRAY_FILTER_USE_BOTH)) {
            return false;
        }
        $required = match ($type) {
            'portfolio_geometry' => ['id'],
            self::WRITE => ['id', 'status'],
            'official_weather_current', 'official_weather_saved', 'official_weather_acquire' => self::FIELDS[$type],
            default => WorkflowWeatherAndSatellite::FIELDS[$type] ?? [],
        };
        $available = array_keys(array_filter($parameters, fn ($value) => trim($value) !== '') + $bindings);

        return array_diff($required, $available) === []
            && (! array_key_exists('approvedOperation', $config) || (in_array($type, self::WRITES, true) && $config['approvedOperation'] === $type));
    }

    public function execute(array $node, array $parameters, string $owner, string $trigger): array
    {
        $type = $node['type'];
        $actor = User::query()->find($owner);
        if (! $actor || ! $actor->isAccountReady()
            || ! in_array($actor->role, User::INTEGRATION_PORTAL_ROLES, true)) {
            throw new IntegrationException('Perfil sem acesso à operação Proagro.', 403);
        }
        if (in_array($type, self::WRITES, true) && (($node['config']['approvedOperation'] ?? null) !== $type || $trigger === 'replay')) {
            throw new IntegrationException('Alteração bloqueada. Autorize esta etapa no editor e inicie uma nova execução.', 403);
        }

        $parameters = array_filter($parameters, fn ($value) => ! is_string($value) || trim($value) !== '');
        if (isset(WorkflowWeatherAndSatellite::FIELDS[$type])) {
            return $this->weatherAndSatellite->execute($type, $parameters, $actor);
        }
        if (str_starts_with($type, 'official_weather_')) {
            return $this->weather($type, $parameters, $actor);
        }
        if ($type === 'portfolio_operations') {
            $parameters['picker'] = 'true';
        }
        $method = $type === self::WRITE ? 'PATCH' : 'GET';
        $request = Request::create('/api/proagro/operations', $method, $parameters);
        $request->setUserResolver(fn (): User => $actor);
        try {
            return RateLimiter::attempt('workflow-proagro:'.$actor->id, 10, function () use ($type, $request, $parameters): array {
                $response = match ($type) {
                    'portfolio_operations' => $this->controller->index($request, $this->portfolio),
                    'portfolio_map' => $this->controller->map($request, $this->portfolio),
                    'portfolio_geometry' => $this->controller->geometry($request, $parameters['id'] ?? '', $this->portfolio),
                    self::WRITE => $this->controller->update($request, $this->portfolio),
                };
                if ($response->getStatusCode() >= 400) {
                    throw new IntegrationException('Parâmetros inválidos para esta operação Proagro.', $response->getStatusCode());
                }

                $data = $response->getData(true);
                if (in_array($type, ['portfolio_map', 'portfolio_geometry'], true)) {
                    $data['plots'] = array_map(fn (array $plot) => $plot + ['areaId' => 'proagro-'.$plot['plotId']], $data['plots']);
                }

                return $data;
            }, 60) ?: throw new IntegrationException('Limite de operações Proagro no workflow atingido.', 429);
        } catch (ValidationException $error) {
            throw new IntegrationException($error->validator->errors()->first(), 422);
        }
    }

    private function weather(string $type, array $parameters, User $actor): array
    {
        [$path, $method, $limit] = match ($type) {
            'official_weather_current' => ['/api/official-weather/current', 'POST', 'official-weather'],
            'official_weather_saved' => ['/api/official-weather-history', 'GET', 'official-history-read'],
            'official_weather_acquire' => ['/api/official-weather-history', 'POST', 'official-history-write'],
        };
        $request = Request::create($path, $method, $method === 'GET' ? $parameters : [], server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_EXPECTED_USER_ID' => (string) $actor->getKey(),
        ], content: $method === 'POST' ? json_encode($parameters, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) : null);
        $request->setUserResolver(fn (): User => $actor);
        try {
            $response = $this->throttle->handle($request, fn (Request $request) => match ($type) {
                'official_weather_current' => ($this->currentController)($request, $this->current),
                'official_weather_saved' => $this->historyController->show($request, $this->history),
                'official_weather_acquire' => $this->historyController->store($request, $this->history),
            }, $limit);
        } catch (ValidationException $error) {
            throw new IntegrationException($error->validator->errors()->first(), 422);
        }
        $data = $response->getData(true);
        if ($response->getStatusCode() >= 400) {
            throw new IntegrationException($data['message'] ?? 'A fonte de observações oficiais não retornou dados.', $response->getStatusCode());
        }

        return $data;
    }
}
