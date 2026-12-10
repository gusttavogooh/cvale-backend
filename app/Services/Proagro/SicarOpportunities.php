<?php

namespace App\Services\Proagro;

use Illuminate\Support\Facades\Cache;

class SicarOpportunities
{
    public const STATES = BrazilianStates::ALL;

    public const MAX_OFFSET = 5_000_000;

    public function __construct(private readonly SicarWfs $wfs) {}

    public function page(string $state, int $page, int $limit): array
    {
        $key = "sicar:opportunities:v1:{$state}:{$page}:{$limit}";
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
            $result = $this->parse($this->wfs->fetch([
                'typeNames' => 'sicar:sicar_imoveis_'.strtolower($state),
                'count' => $limit,
                'startIndex' => ($page - 1) * $limit,
                'sortBy' => 'area D,cod_imovel A',
                'CQL_FILTER' => "status_imovel='AT'",
                'propertyName' => 'cod_imovel,status_imovel,dat_criacao,area,condicao,uf,municipio,m_fiscal,tipo_imovel',
            ]), $state, $page, $limit);
            Cache::put($key, $result, 300);

            return $result;
        } finally {
            $lock->release();
        }
    }

    private function parse(array $data, string $state, int $page, int $limit): array
    {
        $features = $data['features'] ?? null;
        $matched = $this->wfs->countValue($data['numberMatched'] ?? null);
        $returned = $this->wfs->countValue($data['numberReturned'] ?? null);
        if (($data['type'] ?? null) !== 'FeatureCollection' || ! is_array($features)
            || ! array_is_list($features) || count($features) > $limit
            || $matched === null || $returned !== count($features) || $matched < $returned) {
            throw new SicarProviderException('O SICAR retornou uma página incompleta ou inválida.');
        }

        $rows = [];
        $codes = [];
        $municipalities = [];
        $areaTotal = 0.0;
        $areaReported = 0;
        $conditionReported = 0;
        $analyzed = 0;
        foreach ($features as $feature) {
            if (! is_array($feature) || ($feature['type'] ?? null) !== 'Feature'
                || ! is_array($feature['properties'] ?? null)) {
                throw new SicarProviderException('O SICAR retornou um imóvel inválido.');
            }
            $properties = $this->wfs->properties($feature['properties']);
            $code = $properties['cod_imovel'];
            if ($properties['status_imovel'] !== 'AT' || $properties['uf'] !== $state || isset($codes[$code])) {
                throw new SicarProviderException('O SICAR retornou imóveis inconsistentes com a consulta.');
            }
            $codes[$code] = true;
            $condition = $properties['condicao'];
            $municipality = $properties['municipio'];
            $area = $properties['area'];
            if ($area !== null) {
                $areaTotal += $area;
                $areaReported++;
            }
            if ($condition !== null) {
                $conditionReported++;
                if (preg_match('/\Aanalisad[oa]\b/iu', $condition) === 1) {
                    $analyzed++;
                }
            }
            if ($municipality !== null) {
                $municipalities[mb_strtolower($municipality, 'UTF-8')] = true;
            }
            unset($properties['cod_municipio_ibge']);
            $rows[] = [
                'id' => $code,
                'type' => 'Feature',
                'properties' => $properties,
            ];
        }

        return [
            'type' => 'FeatureCollection',
            'features' => $rows,
            'numberMatched' => $matched,
            'numberReturned' => $returned,
            'page' => $page,
            'limit' => $limit,
            'uf' => $state,
            'source' => 'Serviço Florestal Brasileiro - SICAR',
            'qualificationRequired' => true,
            'summary' => [
                'potentialAreaHa' => round($areaTotal, 2),
                'averageAreaHa' => $areaReported > 0 ? round($areaTotal / $areaReported, 2) : null,
                'areaReported' => $areaReported,
                'municipalities' => count($municipalities),
                'active' => count($rows),
                'analyzed' => $analyzed,
                'conditionReported' => $conditionReported,
            ],
        ];
    }
}
