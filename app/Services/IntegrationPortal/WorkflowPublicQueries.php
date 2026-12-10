<?php

namespace App\Services\IntegrationPortal;

use App\Exceptions\IntegrationException;
use App\Services\Integrations\SicorPublicReference;
use App\Services\Integrations\ZarcPublicCatalog;
use App\Services\Weather\OpenWeather;
use App\Services\ZarcRisks\ZarcRiskContract;
use App\Services\ZarcRisks\ZarcRiskException;
use App\Services\ZarcRisks\ZarcRiskQuery;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\RateLimiter;

class WorkflowPublicQueries
{
    public const FIELDS = [
        'zarc' => ['year'],
        'sicor' => ['year', 'municipalityCode', 'month', 'productCode'],
        'weather' => ['lat', 'lon'],
        'weather_summary' => ['lat', 'lon'],
        'weather_location' => ['lat', 'lon'],
        'zarc_risk' => ['seasonStart', 'municipalityCode', 'cropCode', 'soilCode', 'cycleCode', 'decendio', 'snapshotId', 'climateCode', 'managementCode', 'managementLevelCode', 'afterRow', 'limit'],
        'zarc_snapshots' => ['seasonStart', 'afterId', 'limit'],
    ];

    public const TYPES = ['zarc', 'sicor', 'weather', 'weather_summary', 'weather_location', 'zarc_risk', 'zarc_snapshots'];

    public static function parametersValid(string $type, mixed $parameters, mixed $bindings): bool
    {
        if (! is_array($parameters) || ! is_array($bindings)) {
            return false;
        }
        if ($bindings === []) {
            return self::selection($type, $parameters) !== null;
        }
        $keys = array_unique([...array_keys($parameters), ...array_keys($bindings)]);
        $fields = self::FIELDS[$type];
        $required = match ($type) {
            'zarc_snapshots' => [],
            'zarc_risk' => ['seasonStart', 'municipalityCode', 'cropCode', 'soilCode', 'cycleCode', 'decendio'],
            default => array_diff($fields, ['productCode']),
        };

        return ! array_diff($required, $keys) && ! array_diff($keys, $fields)
            && array_filter($parameters, fn ($value) => ! is_string($value) || strlen($value) > 64) === [];
    }

    public function __construct(
        private ZarcPublicCatalog $zarc,
        private SicorPublicReference $sicor,
        private OpenWeather $weather,
        private ZarcRiskQuery $zarcRisk,
    ) {}

    public static function selection(string $type, mixed $parameters): ?array
    {
        if (! is_array($parameters)) {
            return null;
        }
        if ($type === 'zarc_risk' || $type === 'zarc_snapshots') {
            return self::riskSelection($type, $parameters);
        }
        if (in_array($type, ['weather', 'weather_summary', 'weather_location'], true)) {
            $lat = self::coordinate($parameters['lat'] ?? null, 90);
            $lon = self::coordinate($parameters['lon'] ?? null, 180);

            return count($parameters) === 2 && $lat !== null && $lon !== null ? compact('lat', 'lon') : null;
        }
        $year = $parameters['year'] ?? null;
        if (! is_string($year) || ! preg_match('/\A[0-9]{4}\z/', $year) || (int) $year > now()->year) {
            return null;
        }
        if ($type === 'zarc') {
            return array_keys($parameters) === ['year'] && (int) $year >= 2016 ? ['season' => (int) $year] : null;
        }
        $municipality = $parameters['municipalityCode'] ?? null;
        $month = $parameters['month'] ?? null;
        $product = $parameters['productCode'] ?? '';
        if ($type !== 'sicor' || array_diff(array_keys($parameters), ['year', 'municipalityCode', 'month', 'productCode'])
            || (int) $year < max(2013, now()->year - 5)
            || ! is_string($municipality) || ! preg_match('/\A(?:1[1-7]|2[1-9]|3[1-3]|4[1-3]|5[0-3])[0-9]{5}\z/', $municipality)
            || ! is_string($month) || ! preg_match('/\A(?:0[1-9]|1[0-2])\z/', $month)
            || ! is_string($product) || ($product !== '' && ! preg_match('/\A[0-9]{4}\z/', $product))) {
            return null;
        }

        return ['year' => (int) $year, 'municipalityCode' => $municipality, 'month' => $month, 'productCode' => $product ?: null];
    }

    public function execute(string $type, array $parameters, string $owner): array
    {
        $selection = self::selection($type, $parameters);
        abort_if($selection === null, 422, 'Parâmetros públicos inválidos ou fora do período aceito. Revise as propriedades do nó.');

        $account = 'workflow-public-queries:'.$owner;
        $global = 'workflow-public-queries:global';
        abort_if(RateLimiter::tooManyAttempts($account, 10) || RateLimiter::tooManyAttempts($global, 30), 429, 'Limite de consultas do workflow atingido. Aguarde um minuto antes de repetir.');
        RateLimiter::hit($account, 60);
        RateLimiter::hit($global, 60);

        return match ($type) {
            'zarc' => $this->zarc->catalog($selection['season'], requireDictionary: false),
            'sicor' => $this->sicor->custeio($selection),
            'weather' => $this->forecast($selection),
            'weather_summary' => $this->weather->get($selection + ['type' => 'overview', 'units' => 'metric', 'lang' => 'pt_br'])['data'],
            'weather_location' => $this->weather->get($selection + ['type' => 'geocode'])['data'],
            'zarc_risk', 'zarc_snapshots' => $this->risk($type, $selection),
        };
    }

    private static function riskSelection(string $type, array $parameters): ?array
    {
        if (array_diff(array_keys($parameters), self::FIELDS[$type])) {
            return null;
        }
        $values = array_filter($parameters, fn ($value) => $value !== '');
        $selection = [];
        $ranges = [
            'seasonStart' => [2016, now()->year, null],
            'limit' => [1, ZarcRiskContract::MAX_PAGE_SIZE, 50],
            ...($type === 'zarc_risk' ? ['decendio' => [1, 36, null], 'afterRow' => [0, 4_294_967_295, 0]] : []),
        ];
        foreach ($ranges as $key => [$min, $max, $default]) {
            $value = $values[$key] ?? null;
            if (array_key_exists($key, $values) && (! is_string($value) || ! preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', $value)
                || (int) $value < $min || (int) $value > $max)) {
                return null;
            }
            $selection[$key] = $value === null ? $default : (int) $value;
        }
        $hashKey = $type === 'zarc_risk' ? 'snapshotId' : 'afterId';
        $selection[$hashKey] = $values[$hashKey] ?? null;
        if (array_key_exists($hashKey, $values) && ! ZarcRiskContract::validHash($selection[$hashKey])) {
            return null;
        }
        if ($type === 'zarc_snapshots') {
            return $selection;
        }
        if ($selection['seasonStart'] === null || $selection['decendio'] === null
            || ! ZarcRiskContract::validMunicipality($values['municipalityCode'] ?? null)
            || ! ZarcRiskContract::validCode($values['cropCode'] ?? null)) {
            return null;
        }
        $selection += ['municipalityCode' => $values['municipalityCode'], 'cropCode' => $values['cropCode']];
        foreach ([
            'soilCode' => array_map('strval', array_keys(ZarcRiskContract::SOILS)),
            'cycleCode' => array_map('strval', array_keys(ZarcRiskContract::CYCLES)),
            'climateCode' => [null, ...ZarcRiskContract::CLIMATES],
            'managementCode' => [null, ...ZarcRiskContract::MANAGEMENTS],
            'managementLevelCode' => [null, ...ZarcRiskContract::MANAGEMENT_LEVELS],
        ] as $key => $allowed) {
            $value = $values[$key] ?? null;
            if (! in_array($value, $allowed, true) || ($value === null && array_key_exists($key, $values))) {
                return null;
            }
            $selection[$key] = $value;
        }

        return $selection;
    }

    private function risk(string $type, array $selection): array
    {
        try {
            return $type === 'zarc_risk'
                ? $this->zarcRisk->run($selection)
                : $this->zarcRisk->snapshots($selection['seasonStart'], $selection['afterId'], $selection['limit']);
        } catch (ZarcRiskException $error) {
            throw new IntegrationException($error->getMessage(), $error->reason === 'ZARC_SNAPSHOT_NOT_FOUND' ? 404 : 503);
        } catch (QueryException) {
            throw new IntegrationException('A consulta ao snapshot local falhou. Isso não significa ausência de risco.');
        }
    }

    private static function coordinate(mixed $value, int $limit): ?float
    {
        return is_string($value) && preg_match('/\A-?[0-9]{1,3}(?:\.[0-9]{1,6})?\z/', $value)
            && abs((float) $value) <= $limit ? (float) $value : null;
    }

    private function forecast(array $point): array
    {
        $forecast = $this->weather->get($point + ['type' => 'onecall', 'units' => 'metric', 'lang' => 'pt_br'])['data'];

        return [
            'source' => 'OpenWeather',
            'units' => 'metric',
            'location' => ['lat' => $forecast['lat'], 'lon' => $forecast['lon'], 'timezone' => $forecast['timezone']],
            'daily' => $forecast['daily'],
        ];
    }
}
