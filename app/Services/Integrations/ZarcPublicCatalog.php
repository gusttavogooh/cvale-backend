<?php

namespace App\Services\Integrations;

class ZarcPublicCatalog
{
    public const DATASET_ID = '6d3d141c-885e-41a4-ab7f-dc8ff323b96f';

    public const DATASET_URL = 'https://dados.agricultura.gov.br/dataset/tabua-de-risco-zoneamento-agricola-de-risco-climatico';

    private const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    public function __construct(private PublicIntegrationHttp $http, private PublicIntegrationCache $cache) {}

    public function catalog(int $season, bool $requireDictionary = true): array
    {
        $catalog = $this->cache->remember('zarc', ['dataset' => self::DATASET_ID], 900, function (): array {
            $result = $this->http->json(PublicIntegrationHttp::ZARC_CATALOG, ['id' => self::DATASET_ID]);
            $payload = $result['payload'];
            $package = $payload['result'] ?? null;
            if (($payload['success'] ?? null) !== true || ! is_array($package)
                || ($package['id'] ?? null) !== self::DATASET_ID || ($package['private'] ?? null) !== false
                || ($package['state'] ?? null) !== 'active' || ($package['license_id'] ?? null) !== 'cc-by'
                || ! is_array($package['resources'] ?? null) || ! array_is_list($package['resources'])
                || count($package['resources']) > 100 || ! $this->timestamp($package['metadata_modified'] ?? null)) {
                throw PublicProviderException::contract();
            }
            $seasons = [];
            $dictionary = null;
            $ids = [];
            foreach ($package['resources'] as $resource) {
                if (! is_array($resource) || ! is_string($resource['id'] ?? null)
                    || ! preg_match('/\A'.self::UUID.'\z/', $resource['id']) || isset($ids[$resource['id']])) {
                    throw PublicProviderException::contract();
                }
                $ids[$resource['id']] = true;
                if (($resource['state'] ?? null) !== 'active') {
                    continue;
                }
                $name = $resource['name'] ?? null;
                if (! is_string($name)) {
                    throw PublicProviderException::contract();
                }
                if (preg_match('/\ATábua de risco - Safra ([0-9]{4})\/([0-9]{4})\z/u', $name, $match)) {
                    $start = (int) $match[1];
                    if ((int) $match[2] !== $start + 1 || isset($seasons[$start])
                        || strtoupper((string) ($resource['format'] ?? '')) !== 'CSV') {
                        throw PublicProviderException::contract();
                    }
                    $seasons[$start] = $this->resource($resource, 'csv') + ['seasonStart' => $start, 'seasonEnd' => $start + 1];
                } elseif ($name === 'Dicionário de Dados - Tábua de Risco') {
                    if ($dictionary !== null || strtoupper((string) ($resource['format'] ?? '')) !== 'PDF') {
                        throw PublicProviderException::contract();
                    }
                    $dictionary = $this->resource($resource, 'pdf');
                }
            }
            if ($seasons === []) {
                throw PublicProviderException::contract();
            }

            return [
                'source' => [
                    'id' => 'mapa-zarc-ckan',
                    'url' => PublicIntegrationHttp::ZARC_CATALOG.'?id='.self::DATASET_ID,
                    'documentationUrl' => self::DATASET_URL,
                    'license' => 'CC-BY',
                    'responseSha256' => $result['sha256'],
                ],
                'metadataModifiedAt' => $package['metadata_modified'],
                'seasons' => $seasons,
                'dictionary' => $dictionary,
            ];
        });
        if ($requireDictionary && $catalog['dictionary'] === null) {
            throw PublicProviderException::contract();
        }
        if (! isset($catalog['seasons'][$season])) {
            abort(404, 'Esta safra não consta no catálogo oficial consultado. Isso não significa ausência de risco.');
        }

        return [
            'schema' => 'public-integrations/zarc-catalog/1',
            'selection' => ['seasonStart' => $season],
            'source' => $catalog['source'],
            'fetchedAt' => $catalog['fetchedAt'],
            'expiresAt' => $catalog['expiresAt'],
            'metadataModifiedAt' => $catalog['metadataModifiedAt'],
            'resource' => $catalog['seasons'][$season],
            'dictionary' => $catalog['dictionary'],
            'status' => 'catalog_only',
            'riskQueryAvailable' => false,
            'riskQueryBlocker' => 'VERSIONED_BULK_SNAPSHOT_REQUIRED',
            'fileDownloadAllowed' => false,
        ];
    }

    private function resource(array $resource, string $extension): array
    {
        $id = $resource['id'];
        $url = $resource['url'] ?? null;
        $revision = $resource['revision_id'] ?? null;
        $modified = $resource['last_modified'] ?? null;
        $size = $resource['size'] ?? null;
        $pattern = '~\Ahttps://dados\.agricultura\.gov\.br/dataset/'.self::DATASET_ID
            .'/resource/'.$id.'/download/[a-z0-9._-]+\.'.$extension.'\z~D';
        if (! is_string($url) || ! preg_match($pattern, $url)
            || ! is_string($revision) || ! preg_match('/\A'.self::UUID.'\z/', $revision)
            || ($modified !== null && ! $this->timestamp($modified))
            || ($size !== null && (! is_int($size) || $size < 1))) {
            throw PublicProviderException::contract();
        }

        return ['id' => $id, 'revisionId' => $revision, 'url' => $url, 'lastModified' => $modified, 'declaredBytes' => $size];
    }

    private function timestamp(mixed $value): bool
    {
        return is_string($value) && (bool) preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?\z/', $value)
            && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))
            && (int) substr($value, 11, 2) <= 23 && (int) substr($value, 14, 2) <= 59 && (int) substr($value, 17, 2) <= 59;
    }
}
