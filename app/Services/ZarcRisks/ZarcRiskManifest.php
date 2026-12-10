<?php

namespace App\Services\ZarcRisks;

use App\Services\Integrations\ZarcPublicCatalog;

class ZarcRiskManifest
{
    public static function make(array $catalog, array $csv, array $dictionary): array
    {
        $resource = $catalog['resource'];
        $manifest = [
            'schema' => 'zarc-risks/acquisition/1',
            'contractVersion' => ZarcRiskContract::VERSION,
            'seasonStart' => $resource['seasonStart'],
            'seasonEnd' => $resource['seasonEnd'],
            'datasetId' => ZarcPublicCatalog::DATASET_ID,
            'catalogUrl' => ZarcRiskContract::catalogUrl(),
            'catalogSha256' => $catalog['source']['responseSha256'],
            'catalogFetchedAt' => $catalog['fetchedAt'],
            'metadataModifiedAt' => $catalog['metadataModifiedAt'],
            'license' => 'CC-BY',
            'licenseUrl' => 'http://www.opendefinition.org/licenses/cc-by',
            'resourceId' => $resource['id'],
            'resourceRevisionId' => $resource['revisionId'],
            'sourceUrl' => $resource['url'],
            'sourceModifiedAt' => $resource['lastModified'],
            'declaredBytes' => $resource['declaredBytes'],
            'csvBytes' => $csv['bytes'],
            'csvSha256' => $csv['sha256'],
            'dictionaryId' => $catalog['dictionary']['id'],
            'dictionaryRevisionId' => $catalog['dictionary']['revisionId'],
            'dictionaryUrl' => $catalog['dictionary']['url'],
            'dictionaryBytes' => $dictionary['bytes'],
            'dictionarySha256' => $dictionary['sha256'],
            'acquiredAt' => now()->toISOString(),
            'checksumOrigin' => 'locally_computed_not_provider_signed',
            'encoding' => 'UTF-8-BOM',
            'delimiter' => ';',
            'expectedBytesOrigin' => 'operator_verified_public_resource_length',
        ];
        $manifest['snapshotId'] = self::id($manifest);
        self::validate($manifest);

        return $manifest;
    }

    public static function id(array $manifest): string
    {
        return hash('sha256', implode("\n", [
            $manifest['contractVersion'], (string) $manifest['seasonStart'],
            $manifest['resourceId'], $manifest['resourceRevisionId'],
            $manifest['csvSha256'], $manifest['dictionarySha256'],
        ]));
    }

    public static function validate(array $manifest): void
    {
        $valid = ($manifest['schema'] ?? null) === 'zarc-risks/acquisition/1'
            && ($manifest['contractVersion'] ?? null) === ZarcRiskContract::VERSION
            && is_int($manifest['seasonStart'] ?? null) && $manifest['seasonStart'] >= 2016 && $manifest['seasonStart'] <= 2100
            && ($manifest['seasonEnd'] ?? null) === $manifest['seasonStart'] + 1
            && ($manifest['datasetId'] ?? null) === ZarcPublicCatalog::DATASET_ID
            && ($manifest['catalogUrl'] ?? null) === ZarcRiskContract::catalogUrl()
            && ($manifest['license'] ?? null) === 'CC-BY'
            && ($manifest['licenseUrl'] ?? null) === 'http://www.opendefinition.org/licenses/cc-by'
            && ZarcRiskContract::validHash($manifest['catalogSha256'] ?? null)
            && ZarcRiskContract::validHash($manifest['csvSha256'] ?? null)
            && ZarcRiskContract::validUuid($manifest['resourceId'] ?? null)
            && ZarcRiskContract::validUuid($manifest['resourceRevisionId'] ?? null)
            && ZarcRiskContract::validResourceUrl($manifest['sourceUrl'] ?? null, $manifest['resourceId'], 'csv')
            && ($manifest['dictionaryId'] ?? null) === ZarcRiskContract::DICTIONARY_ID
            && ($manifest['dictionaryRevisionId'] ?? null) === ZarcRiskContract::DICTIONARY_REVISION
            && ZarcRiskContract::validResourceUrl($manifest['dictionaryUrl'] ?? null, ZarcRiskContract::DICTIONARY_ID, 'pdf')
            && ($manifest['dictionarySha256'] ?? null) === ZarcRiskContract::DICTIONARY_SHA256
            && is_int($manifest['dictionaryBytes'] ?? null) && $manifest['dictionaryBytes'] > 0
            && $manifest['dictionaryBytes'] <= ZarcRiskContract::MAX_METADATA_BYTES
            && is_int($manifest['csvBytes'] ?? null) && $manifest['csvBytes'] > 0
            && $manifest['csvBytes'] <= ZarcRiskContract::MAX_CSV_BYTES
            && array_key_exists('declaredBytes', $manifest)
            && ($manifest['declaredBytes'] === null || $manifest['declaredBytes'] === $manifest['csvBytes'])
            && ($manifest['checksumOrigin'] ?? null) === 'locally_computed_not_provider_signed'
            && ($manifest['expectedBytesOrigin'] ?? null) === 'operator_verified_public_resource_length'
            && ($manifest['encoding'] ?? null) === 'UTF-8-BOM' && ($manifest['delimiter'] ?? null) === ';'
            && self::time($manifest['catalogFetchedAt'] ?? null, true)
            && self::time($manifest['acquiredAt'] ?? null, true)
            && self::time($manifest['metadataModifiedAt'] ?? null, false)
            && array_key_exists('sourceModifiedAt', $manifest)
            && ($manifest['sourceModifiedAt'] === null || self::time($manifest['sourceModifiedAt'], false));
        if (! $valid || ! ZarcRiskContract::validHash($manifest['snapshotId'] ?? null)
            || ! hash_equals(self::id($manifest), $manifest['snapshotId'])) {
            throw new ZarcRiskException('ZARC_MANIFEST_INVALID', 'A proveniência não corresponde ao contrato oficial verificado.');
        }
    }

    private static function time(mixed $value, bool $utc): bool
    {
        return is_string($value) && (bool) preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?'.($utc ? 'Z' : '').'\z/', $value)
            && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))
            && (int) substr($value, 11, 2) <= 23 && (int) substr($value, 14, 2) <= 59 && (int) substr($value, 17, 2) <= 59;
    }
}
