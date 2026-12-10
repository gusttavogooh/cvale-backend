<?php

namespace App\Services\Integrations;

class SicorPublicReference
{
    public const DOCUMENTATION_URL = 'https://olinda.bcb.gov.br/olinda/servico/SICOR/versao/v2/swagger-ui3';

    public const LIMIT = 100;

    public function __construct(private PublicIntegrationHttp $http, private PublicIntegrationCache $cache) {}

    public function custeio(array $selection): array
    {
        $this->validateSelection($selection);

        return $this->cache->remember('sicor', $selection, 3600, function () use ($selection): array {
            $filter = "codIbge eq '{$selection['municipalityCode']}' and AnoEmissao eq '{$selection['year']}' and MesEmissao eq '{$selection['month']}'";
            if ($selection['productCode'] !== null) {
                $filter .= " and cdProduto eq '{$selection['productCode']}'";
            }
            $result = $this->http->json(PublicIntegrationHttp::SICOR_CUSTEIO, [
                '$format' => 'json',
                '$filter' => $filter,
                '$top' => self::LIMIT + 1,
                '$orderby' => 'cdProduto,cdPrograma,cdSubPrograma,cdFonteRecurso,cdTipoSeguro,Atividade,cdModalidade',
            ]);
            $payload = $result['payload'];
            $rows = $payload['value'] ?? null;
            $context = $payload['@odata.context'] ?? null;
            $next = $payload['@odata.nextLink'] ?? null;
            if (! is_string($context) || strlen($context) > 2048 || ! str_ends_with($context, '#CusteioMunicipioProduto')
                || ! is_array($rows) || ! array_is_list($rows) || count($rows) > self::LIMIT + 1
                || ($next !== null && (! is_string($next) || trim($next) === '' || $rows === []))) {
                throw PublicProviderException::contract();
            }
            $items = array_map(fn (mixed $row): array => $this->row($row, $selection), $rows);

            return [
                'schema' => 'public-integrations/sicor-custeio/1',
                'selection' => $selection,
                'source' => [
                    'id' => 'bcb-sicor-mdcr-v2',
                    'url' => PublicIntegrationHttp::SICOR_CUSTEIO,
                    'documentationUrl' => self::DOCUMENTATION_URL,
                    'license' => 'ODbL',
                    'responseSha256' => $result['sha256'],
                ],
                'status' => $items === [] ? 'no_data' : 'records',
                'rows' => array_slice($items, 0, self::LIMIT),
                'limit' => self::LIMIT,
                'truncated' => count($items) > self::LIMIT || $next !== null,
                'providerUpdatedAt' => null,
                'scope' => 'public_aggregates_only',
            ];
        });
    }

    private function validateSelection(array $selection): void
    {
        $keys = array_keys($selection);
        sort($keys);
        if ($keys !== ['month', 'municipalityCode', 'productCode', 'year']
            || ! is_string($selection['municipalityCode'])
            || ! preg_match('/\A(?:1[1-7]|2[1-9]|3[1-3]|4[1-3]|5[0-3])[0-9]{5}\z/', $selection['municipalityCode'])
            || ! is_int($selection['year']) || $selection['year'] < max(2013, now()->year - 5) || $selection['year'] > now()->year
            || ! is_string($selection['month']) || ! preg_match('/\A(?:0[1-9]|1[0-2])\z/', $selection['month'])
            || ($selection['productCode'] !== null && (! is_string($selection['productCode'])
                || ! preg_match('/\A[0-9]{4}\z/', $selection['productCode'])))) {
            throw new \InvalidArgumentException('A consulta SICOR aceita apenas uma seleção pública validada.');
        }
    }

    private function row(mixed $row, array $selection): array
    {
        if (! is_array($row) || ($row['codIbge'] ?? null) !== $selection['municipalityCode']
            || ($row['AnoEmissao'] ?? null) !== (string) $selection['year'] || ($row['MesEmissao'] ?? null) !== $selection['month']
            || ($selection['productCode'] !== null && ($row['cdProduto'] ?? null) !== $selection['productCode'])) {
            throw PublicProviderException::contract();
        }
        $fields = [
            'municipalityName' => 'Municipio', 'productName' => 'nomeProduto', 'productCode' => 'cdProduto',
            'programCode' => 'cdPrograma', 'subprogramCode' => 'cdSubPrograma', 'fundingSourceCode' => 'cdFonteRecurso',
            'insuranceTypeCode' => 'cdTipoSeguro', 'activityCode' => 'Atividade', 'modalityCode' => 'cdModalidade',
        ];
        $item = [];
        foreach ($fields as $key => $field) {
            $value = $row[$field] ?? null;
            if (! is_string($value) || trim($value) === '' || mb_strlen($value) > 200
                || preg_match('/[\x00-\x1f\x7f]/', $value)
                || (str_ends_with($key, 'Code') && ! preg_match('/\A[0-9]{1,12}\z/', $value))) {
                throw PublicProviderException::contract();
            }
            $item[$key] = $value;
        }
        $amount = $row['VlCusteio'] ?? null;
        if ((! is_int($amount) && ! is_float($amount)) || ! is_finite((float) $amount) || $amount < 0 || $amount > 1_000_000_000_000_000) {
            throw PublicProviderException::contract();
        }

        return $item + [
            'municipalityCode' => $selection['municipalityCode'], 'year' => $selection['year'],
            'month' => $selection['month'], 'amountBrl' => $amount,
        ];
    }
}
