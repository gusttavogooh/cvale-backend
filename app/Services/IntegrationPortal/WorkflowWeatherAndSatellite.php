<?php

namespace App\Services\IntegrationPortal;

use App\Exceptions\IntegrationException;
use App\Http\Controllers\CopernicusInsightsController;
use App\Http\Controllers\ProagroWeatherForecastController;
use App\Http\Controllers\WeatherForecastIntelligenceController;
use App\Models\User;
use App\Services\Proagro\OpenMeteoBudget;
use App\Services\Proagro\WeatherForecast;
use App\Services\Satellite\CopernicusClient;
use App\Services\Satellite\CopernicusInsights;
use App\Services\Satellite\CopernicusLayers;
use App\Services\Weather\ForecastIntelligence;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Validation\ValidationException;
use JsonException;

class WorkflowWeatherAndSatellite
{
    public const FIELDS = [
        'proagro_forecast_saved' => ['plotId'],
        'proagro_forecast_refresh' => ['plotId'],
        'forecast_configuration' => [],
        'forecast_intelligence' => ['days', 'areas'],
        'copernicus_configuration' => [],
        'copernicus_index_legend' => ['itemType', 'layerId'],
        'copernicus_search_scenes' => ['areaId', 'itemType', 'fromDate', 'toDate'],
        'copernicus_pixel_inspect' => ['queryId', 'sceneId', 'layerId', 'lat', 'lon'],
    ];

    public const AREAS_JSON_LIMIT = 16384;

    public function __construct(
        private ProagroWeatherForecastController $proagro,
        private WeatherForecastIntelligenceController $forecast,
        private CopernicusInsightsController $copernicus,
        private ThrottleRequests $throttle,
    ) {}

    public function execute(string $type, array $parameters, User $actor): array
    {
        [$path, $method, $limit, $input] = match ($type) {
            'proagro_forecast_saved' => ['/api/proagro/weather/forecast', 'GET', 'weather-forecast', $parameters],
            'proagro_forecast_refresh' => ['/api/proagro/weather/forecast', 'POST', 'weather-forecast', $parameters],
            'forecast_configuration' => ['/api/weather-forecast-intelligence', 'GET', 'forecast-configuration', []],
            'forecast_intelligence' => ['/api/weather-forecast-intelligence', 'POST', 'forecast-intelligence', $this->forecastInput($parameters)],
            'copernicus_configuration' => ['/api/copernicus', 'GET', 'copernicus-read', ['action' => 'configuration']],
            'copernicus_index_legend' => ['/api/copernicus', 'GET', 'copernicus-read', ['action' => 'index-legend'] + $parameters],
            'copernicus_search_scenes' => ['/api/copernicus', 'GET', 'copernicus-read', ['action' => 'search-scenes'] + $parameters],
            'copernicus_pixel_inspect' => ['/api/copernicus', 'GET', 'copernicus-read', ['action' => 'pixel-inspect'] + $parameters],
        };
        $request = Request::create($path, $method, $method === 'GET' ? $input : [], server: [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_EXPECTED_USER_ID' => (string) $actor->getKey(),
        ], content: $method === 'POST' ? json_encode($input, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) : null);
        $request->setUserResolver(fn (): User => $actor);

        try {
            $response = $this->throttle->handle($request, fn (Request $request) => match ($type) {
                'proagro_forecast_saved' => $this->proagro->show($request, app(WeatherForecast::class)),
                'proagro_forecast_refresh' => $this->proagro->store($request, app(WeatherForecast::class)),
                'forecast_configuration' => $this->forecast->show($request, app(OpenMeteoBudget::class)),
                'forecast_intelligence' => ($this->forecast)($request, app(ForecastIntelligence::class)),
                'copernicus_configuration', 'copernicus_index_legend', 'copernicus_search_scenes', 'copernicus_pixel_inspect' => ($this->copernicus)(
                    $request, app(CopernicusInsights::class), app(CopernicusClient::class), app(CopernicusLayers::class)
                ),
            }, $limit);
        } catch (ValidationException $error) {
            throw new IntegrationException($error->validator->errors()->first(), 422);
        }
        if (! $response instanceof JsonResponse) {
            throw new IntegrationException('A etapa não retornou uma resposta JSON.');
        }
        $data = $response->getData(true);
        if ($response->getStatusCode() >= 400) {
            throw new IntegrationException($data['message'] ?? 'A consulta não retornou dados.', $response->getStatusCode());
        }

        return $data;
    }

    private function forecastInput(array $parameters): array
    {
        $days = $parameters['days'] ?? '';
        $areas = $parameters['areas'] ?? null;
        if (! is_string($days) || ! preg_match('/\A[1-9][0-9]?\z/', $days)) {
            throw new IntegrationException('Informe o horizonte da previsão em dias inteiros.', 422);
        }

        if (is_string($areas) && strlen($areas) <= self::AREAS_JSON_LIMIT) {
            try {
                $areas = json_decode($areas, false, 4, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new IntegrationException('Informe uma lista JSON de identificadores de área.', 422);
            }
        }
        if (! is_array($areas) || ! array_is_list($areas) || count($areas) > ForecastIntelligence::MAX_AREAS) {
            throw new IntegrationException('Informe de 1 a 250 áreas em uma lista JSON.', 422);
        }
        foreach ($areas as $area) {
            $record = is_object($area) ? (array) $area : $area;
            if (! is_array($record) || array_keys($record) !== ['id'] || ! is_string($record['id']) || strlen($record['id']) > 100) {
                throw new IntegrationException('Cada área deve conter apenas o identificador id.', 422);
            }
        }

        return ['days' => (int) $days, 'areas' => $areas];
    }
}
