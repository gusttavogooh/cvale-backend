<?php

namespace App\Services\Proagro;

use Illuminate\Support\Facades\Cache;

class SicarMap
{
    public const FORMAT = 'sicar-map/1.0.0-laravel';

    public const FEATURE_LIMIT = 300;

    public const MAX_BBOX_AREA = 40;

    private const MAX_BYTES = 4_000_000;

    private const MAX_VERTICES = 40_000;

    public function __construct(private readonly SicarWfs $wfs, private readonly Geometry $geometry) {}

    public function viewport(array $bounds, int $limit): array
    {
        $key = 'sicar:map:v2:'.hash('sha256', json_encode([$bounds, $limit], JSON_THROW_ON_ERROR));
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        $this->wfs->ensureNotPaused();
        $lock = Cache::lock("{$key}:lock", 45);
        if (! $lock->get()) {
            throw new SicarProviderException('Esta consulta ao SICAR já está em andamento. Tente novamente.');
        }
        try {
            $cached = Cache::get($key);
            if (is_array($cached)) {
                return $cached;
            }
            $properties = 'cod_imovel,status_imovel,dat_criacao,area,condicao,uf,municipio,cod_municipio_ibge,m_fiscal,tipo_imovel,geo_area_imovel';
            $data = $this->wfs->fetch([
                // Parenthesized queries avoid GeoServer treating the state layers as a spatial join.
                'typeNames' => implode('', array_map(fn (string $state): string => '(sicar:sicar_imoveis_'.strtolower($state).')', BrazilianStates::ALL)),
                'propertyName' => str_repeat("({$properties})", count(BrazilianStates::ALL)),
                'count' => $limit, 'srsName' => 'CRS:84', 'bbox' => implode(',', $bounds).',CRS:84',
            ], self::MAX_BYTES);
            $result = $this->parse($data, $bounds, $limit);
            Cache::put($key, $result, 300);

            return $result;
        } finally {
            $lock->release();
        }
    }

    private function parse(array $data, array $bounds, int $limit): array
    {
        $features = $data['features'] ?? null;
        $matched = $this->wfs->countValue($data['numberMatched'] ?? null);
        $returned = $this->wfs->countValue($data['numberReturned'] ?? null);
        if (($data['type'] ?? null) !== 'FeatureCollection' || ! is_array($features) || ! array_is_list($features)
            || count($features) > $limit || $matched === null || $returned !== count($features)
            || $matched < $returned || ($returned === 0 && $matched !== 0)
            || ($returned > 0 && ! in_array($data['crs']['properties']['name'] ?? null, [
                'urn:ogc:def:crs:EPSG::4326', 'urn:ogc:def:crs:OGC:1.3:CRS84',
            ], true))) {
            throw new SicarProviderException('O SICAR retornou uma coleção espacial incompleta ou inválida.');
        }
        $rows = [];
        $codes = [];
        $vertices = 0;
        foreach ($features as $feature) {
            if (! is_array($feature) || ($feature['type'] ?? null) !== 'Feature' || ! is_array($feature['properties'] ?? null)) {
                throw new SicarProviderException('O SICAR retornou um imóvel inválido.');
            }
            $properties = $this->wfs->properties($feature['properties']);
            $code = $properties['cod_imovel'];
            $geometry = $this->geometry->fromGeoJson($feature['geometry'] ?? null);
            if ($geometry === null || isset($codes[$code])) {
                throw new SicarProviderException('O SICAR retornou geometrias ou códigos de imóveis inválidos.');
            }
            $codes[$code] = true;
            $polygons = $geometry['type'] === 'Polygon' ? [$geometry['coordinates']] : $geometry['coordinates'];
            $west = $south = INF;
            $east = $north = -INF;
            foreach ($polygons as $polygon) {
                foreach ($polygon as $ring) {
                    $vertices += count($ring);
                    if ($vertices > self::MAX_VERTICES) {
                        throw new SicarProviderException('Os limites do CAR possuem coordenadas demais. Aproxime o mapa.');
                    }
                    foreach ($ring as $point) {
                        $west = min($west, $point[0]);
                        $east = max($east, $point[0]);
                        $south = min($south, $point[1]);
                        $north = max($north, $point[1]);
                    }
                }
            }
            if ($west > $bounds[2] || $east < $bounds[0] || $south > $bounds[3] || $north < $bounds[1]) {
                throw new SicarProviderException('O SICAR retornou um imóvel fora da região consultada.');
            }
            $rows[] = ['type' => 'Feature', 'id' => $code, 'geometry' => $geometry, 'properties' => [...$properties, 'source' => 'SICAR']];
        }

        return [
            'format' => self::FORMAT, 'type' => 'FeatureCollection', 'features' => $rows,
            'queryBbox' => $bounds, 'limit' => $limit, 'numberMatched' => $matched, 'numberReturned' => $returned,
            'truncated' => $matched > $returned, 'portfolioCompared' => false,
            'source' => 'Serviço Florestal Brasileiro - SICAR', 'fetchedAt' => now('UTC')->toISOString(),
        ];
    }
}
