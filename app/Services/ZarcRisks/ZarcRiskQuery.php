<?php

namespace App\Services\ZarcRisks;

use App\Services\Integrations\ZarcPublicCatalog;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JsonException;

class ZarcRiskQuery
{
    public function run(array $selection): array
    {
        $snapshot = null;
        if ($this->initialized()) {
            $id = $selection['snapshotId'] ?? DB::table('zarc_risk_publications')
                ->where('season_start', $selection['seasonStart'])->value('snapshot_id');
            if ($id !== null) {
                $snapshot = DB::table('zarc_risk_snapshots')->where('id', $id)
                    ->where('season_start', $selection['seasonStart'])->first();
            }
        }
        if ($selection['snapshotId'] !== null && $snapshot === null) {
            throw new ZarcRiskException('ZARC_SNAPSHOT_NOT_FOUND', 'Este snapshot publicado não existe para a safra informada. Nenhuma outra versão foi usada.');
        }
        $envelope = [
            'schema' => 'zarc-risks/query/1',
            'selection' => $selection,
            'queriedAt' => now()->toISOString(),
            'period' => ZarcRiskContract::period($selection['decendio']),
            'limits' => ['maxPageSize' => ZarcRiskContract::MAX_PAGE_SIZE, 'readScope' => 'local_published_snapshot_only'],
            'limitations' => ZarcRiskContract::limitations(),
        ];
        if ($snapshot === null) {
            return $envelope + [
                'status' => 'snapshot_unavailable', 'snapshot' => null, 'rows' => [],
                'absenceReason' => 'no_published_local_snapshot',
                'pagination' => ['limit' => $selection['limit'], 'hasMore' => false, 'nextAfterRow' => null],
            ];
        }
        $description = $this->describe($snapshot);
        $query = DB::table('zarc_risk_rows')->where('import_id', $snapshot->import_id)
            ->where('municipality_code', $selection['municipalityCode'])->where('crop_code', $selection['cropCode'])
            ->where('soil_code', (int) $selection['soilCode'])->where('cycle_code', (int) $selection['cycleCode'])
            ->where('source_row', '>', $selection['afterRow']);
        foreach (['climateCode' => 'climate_code', 'managementCode' => 'management_code', 'managementLevelCode' => 'management_level_code'] as $key => $column) {
            if ($selection[$key] !== null) {
                $query->where($column, (int) $selection[$key]);
            }
        }
        $records = $query->orderBy('source_row')->limit($selection['limit'] + 1)->get();
        $hasMore = $records->count() > $selection['limit'];
        $rows = $records->take($selection['limit'])->map(fn ($row): array => $this->record($row, $selection['decendio'], $description['rowCount']))->all();

        return $envelope + [
            'status' => $rows === [] ? 'no_data' : 'records', 'snapshot' => $description, 'rows' => $rows,
            'absenceReason' => $rows === [] ? ($selection['afterRow'] === 0 ? 'selection_not_present_in_snapshot' : 'no_more_rows_in_snapshot') : null,
            'pagination' => [
                'limit' => $selection['limit'], 'hasMore' => $hasMore,
                'nextAfterRow' => $hasMore ? $rows[array_key_last($rows)]['sourceRow'] : null,
            ],
        ];
    }

    public function snapshots(?int $season, ?string $afterId, int $limit): array
    {
        $base = [
            'schema' => 'zarc-risks/snapshots/1',
            'selection' => ['seasonStart' => $season, 'afterId' => $afterId, 'limit' => $limit],
            'queriedAt' => now()->toISOString(),
        ];
        if (! $this->initialized()) {
            return $base + [
                'status' => 'not_initialized', 'snapshots' => [],
                'pagination' => ['limit' => $limit, 'hasMore' => false, 'nextAfterId' => null],
            ];
        }
        $query = DB::table('zarc_risk_snapshots as snapshots')
            ->leftJoin('zarc_risk_publications as publications', 'publications.snapshot_id', '=', 'snapshots.id')
            ->select('snapshots.*', 'publications.snapshot_id as active_id');
        $this->scopeSnapshots($query, $season, $afterId);
        $records = $query->orderByDesc('snapshots.id')->limit($limit + 1)->get();
        $hasMore = $records->count() > $limit;
        $snapshots = $records->take($limit)->map(fn ($snapshot): array => $this->describe($snapshot) + ['active' => $snapshot->active_id === $snapshot->id])->all();

        return $base + [
            'status' => $snapshots === [] ? 'no_published_snapshots' : 'ready', 'snapshots' => $snapshots,
            'pagination' => [
                'limit' => $limit, 'hasMore' => $hasMore,
                'nextAfterId' => $hasMore ? $snapshots[array_key_last($snapshots)]['id'] : null,
            ],
        ];
    }

    private function scopeSnapshots(Builder $query, ?int $season, ?string $afterId): void
    {
        if ($season !== null) {
            $query->where('snapshots.season_start', $season);
        }
        if ($afterId !== null) {
            $query->where('snapshots.id', '<', $afterId);
        }
    }

    private function initialized(): bool
    {
        return Schema::hasTable('zarc_risk_publications') && Schema::hasTable('zarc_risk_snapshots');
    }

    private function describe(object $snapshot): array
    {
        try {
            $manifest = json_decode($snapshot->provenance, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ZarcRiskException('ZARC_LOCAL_INTEGRITY', 'A proveniência do snapshot local não pôde ser verificada.');
        }
        if (! is_array($manifest)) {
            throw new ZarcRiskException('ZARC_LOCAL_INTEGRITY', 'A proveniência do snapshot local está incompleta.');
        }
        ZarcRiskManifest::validate($manifest);
        if ($snapshot->id !== $manifest['snapshotId'] || $snapshot->csv_sha256 !== $manifest['csvSha256']
            || (int) $snapshot->csv_bytes !== $manifest['csvBytes'] || (int) $snapshot->season_start !== $manifest['seasonStart']
            || (int) $snapshot->season_end !== $manifest['seasonEnd'] || $snapshot->contract_version !== $manifest['contractVersion']
            || (int) $snapshot->row_count < 1 || (int) $snapshot->row_count > ZarcRiskContract::MAX_ROWS) {
            throw new ZarcRiskException('ZARC_LOCAL_INTEGRITY', 'Os metadados locais não correspondem à proveniência imutável.');
        }

        return [
            'id' => $snapshot->id, 'seasonStart' => (int) $snapshot->season_start, 'seasonEnd' => (int) $snapshot->season_end,
            'contractVersion' => $snapshot->contract_version, 'csvBytes' => (int) $snapshot->csv_bytes,
            'csvSha256' => $snapshot->csv_sha256, 'rowCount' => (int) $snapshot->row_count,
            'publishedAt' => Carbon::parse($snapshot->published_at)->utc()->toISOString(),
            'source' => [
                'datasetId' => $manifest['datasetId'], 'documentationUrl' => ZarcPublicCatalog::DATASET_URL,
                'catalogUrl' => $manifest['catalogUrl'], 'catalogSha256' => $manifest['catalogSha256'],
                'catalogFetchedAt' => $manifest['catalogFetchedAt'], 'metadataModifiedAt' => $manifest['metadataModifiedAt'],
                'license' => $manifest['license'], 'licenseUrl' => $manifest['licenseUrl'],
                'resourceId' => $manifest['resourceId'], 'resourceRevisionId' => $manifest['resourceRevisionId'],
                'url' => $manifest['sourceUrl'], 'modifiedAt' => $manifest['sourceModifiedAt'],
                'declaredBytes' => $manifest['declaredBytes'], 'acquiredAt' => $manifest['acquiredAt'],
                'checksumOrigin' => $manifest['checksumOrigin'], 'expectedBytesOrigin' => $manifest['expectedBytesOrigin'],
                'encoding' => $manifest['encoding'], 'delimiter' => $manifest['delimiter'],
                'dictionary' => [
                    'id' => $manifest['dictionaryId'], 'revisionId' => $manifest['dictionaryRevisionId'],
                    'url' => $manifest['dictionaryUrl'], 'bytes' => $manifest['dictionaryBytes'], 'sha256' => $manifest['dictionarySha256'],
                ],
            ],
        ];
    }

    private function record(object $row, int $period, int $total): array
    {
        try {
            $values = json_decode($row->period_values, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ZarcRiskException('ZARC_LOCAL_INTEGRITY', 'Os decêndios de um registro local estão incompletos.');
        }
        if (! is_array($values) || ! array_is_list($values) || count($values) !== 36
            || count(array_filter($values, fn (mixed $value): bool => is_string($value) && in_array($value, ZarcRiskContract::PERIOD_VALUES, true))) !== 36
            || ! array_key_exists((string) $row->soil_code, ZarcRiskContract::SOILS)
            || ! array_key_exists((string) $row->cycle_code, ZarcRiskContract::CYCLES)
            || (int) $row->source_row < 1 || (int) $row->source_row > $total) {
            throw new ZarcRiskException('ZARC_LOCAL_INTEGRITY', 'Um registro local não corresponde ao contrato de publicação.');
        }

        return [
            'sourceRow' => (int) $row->source_row, 'cropCode' => $row->crop_code, 'cropName' => $row->crop_name,
            'cycleCode' => (string) $row->cycle_code, 'cycleName' => ZarcRiskContract::CYCLES[$row->cycle_code],
            'soilCode' => (string) $row->soil_code, 'soilName' => ZarcRiskContract::SOILS[$row->soil_code],
            'municipalityCode' => $row->municipality_code, 'municipalityName' => $row->municipality_name, 'state' => $row->state,
            'climateCode' => (string) $row->climate_code, 'climateName' => $row->climate_name,
            'managementCode' => (string) $row->management_code, 'managementName' => $row->management_name,
            'productivityClassification' => $row->productivity_classification,
            'managementLevelCode' => $row->management_level_code === null ? null : (string) $row->management_level_code,
            'sicorMunicipalityCode' => $row->sicor_municipality_code,
            'mesoregionCode' => $row->mesoregion_code, 'microregionCode' => $row->microregion_code,
            'ordinance' => $row->ordinance, 'periodValues' => $values,
            'selectedPeriodValue' => $values[$period - 1], 'interpretedRiskPercent' => null,
        ];
    }
}
