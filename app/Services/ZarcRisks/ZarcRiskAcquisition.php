<?php

namespace App\Services\ZarcRisks;

use App\Services\Integrations\ZarcPublicCatalog;

class ZarcRiskAcquisition
{
    public function __construct(
        private ZarcPublicCatalog $catalog,
        private ZarcRiskDownload $download,
        private ZarcRiskFiles $files,
        private ZarcRiskSnapshotImporter $importer,
    ) {}

    public function run(int $season, int $approvedBytes, int $expectedBytes, string $revision, ?string $expectedSha256 = null, bool $downloadOnly = false): array
    {
        if ($season < 2016 || $season > now()->year || $approvedBytes < 1 || $approvedBytes > ZarcRiskContract::MAX_CSV_BYTES
            || $expectedBytes < 1 || $expectedBytes > $approvedBytes || ! ZarcRiskContract::validUuid($revision)
            || ($expectedSha256 !== null && ! ZarcRiskContract::validHash($expectedSha256))) {
            throw new ZarcRiskException('ZARC_ACQUISITION_NOT_APPROVED', 'A aquisição manual exige safra, revisão pública, tamanho integral verificado e teto aprovado de até 300 MiB.');
        }

        return $this->files->withLock('acquire-'.$season, function () use ($season, $approvedBytes, $expectedBytes, $revision, $expectedSha256, $downloadOnly): array {
            $this->files->assertCapacity($expectedBytes);
            $catalog = $this->catalog->catalog($season);
            if ($catalog['resource']['revisionId'] !== $revision
                || ($catalog['resource']['declaredBytes'] !== null && $catalog['resource']['declaredBytes'] !== $expectedBytes)
                || $catalog['dictionary']['id'] !== ZarcRiskContract::DICTIONARY_ID
                || $catalog['dictionary']['revisionId'] !== ZarcRiskContract::DICTIONARY_REVISION) {
                throw new ZarcRiskException('ZARC_SOURCE_REVISION_CHANGED', 'O catálogo mudou em relação à revisão ou ao dicionário verificado. Reavalie o contrato antes de adquirir.');
            }
            $existing = $this->files->acquired($catalog['resource']['id'], $revision, $expectedBytes);
            if ($existing !== null) {
                ZarcRiskManifest::validate($existing);
                $path = $this->files->object($existing['csvSha256'].'.csv');
                if (! is_file($path) || filesize($path) !== $expectedBytes
                    || ! hash_equals($existing['csvSha256'], (string) hash_file('sha256', $path))
                    || ($expectedSha256 !== null && ! hash_equals($expectedSha256, $existing['csvSha256']))) {
                    throw new ZarcRiskException('ZARC_OBJECT_CORRUPTED', 'A aquisição já existe, mas sua integridade não foi confirmada. Nenhum novo download foi iniciado.');
                }

                return $downloadOnly
                    ? ['snapshotId' => $existing['snapshotId'], 'rows' => null, 'reused' => true, 'downloadOnly' => true]
                    : $this->importer->import($existing);
            }
            $dictionaryPath = $this->files->object(ZarcRiskContract::DICTIONARY_SHA256.'.pdf');
            $dictionary = is_file($dictionaryPath) && hash_equals(ZarcRiskContract::DICTIONARY_SHA256, (string) hash_file('sha256', $dictionaryPath))
                ? ['bytes' => filesize($dictionaryPath), 'sha256' => ZarcRiskContract::DICTIONARY_SHA256]
                : $this->download->fetch($catalog['dictionary'], 'pdf', ZarcRiskContract::MAX_METADATA_BYTES, null, ZarcRiskContract::DICTIONARY_SHA256);
            $csv = $this->download->fetch($catalog['resource'], 'csv', $approvedBytes, $expectedBytes, $expectedSha256);
            $manifest = ZarcRiskManifest::make($catalog, $csv, $dictionary);
            $this->files->saveManifest($manifest);

            return $downloadOnly
                ? ['snapshotId' => $manifest['snapshotId'], 'rows' => null, 'reused' => false, 'downloadOnly' => true]
                : $this->importer->import($manifest);
        });
    }
}
