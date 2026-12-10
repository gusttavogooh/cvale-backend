<?php

namespace App\Services\ZarcRisks;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class ZarcRiskSnapshotImporter
{
    public function __construct(private ZarcRiskFiles $files, private ZarcRiskCsv $csv) {}

    public function resume(string $snapshotId): array
    {
        return $this->import($this->files->readManifest($snapshotId));
    }

    public function import(array $manifest): array
    {
        ZarcRiskManifest::validate($manifest);

        return $this->files->withLock('import-'.$manifest['seasonStart'], function () use ($manifest): array {
            $path = $this->files->object($manifest['csvSha256'].'.csv');
            $existing = DB::table('zarc_risk_snapshots')->where('id', $manifest['snapshotId'])->first();
            if ($existing !== null) {
                if (! is_file($path) || filesize($path) !== $manifest['csvBytes']
                    || ! hash_equals($manifest['csvSha256'], (string) hash_file('sha256', $path))) {
                    throw new ZarcRiskException('ZARC_OBJECT_CORRUPTED', 'O CSV privado não corresponde ao objeto completo já publicado.');
                }

                return ['snapshotId' => $existing->id, 'rows' => (int) $existing->row_count, 'reused' => true];
            }

            $this->files->assertCapacity($manifest['csvBytes']);
            $attempt = (string) Str::uuid();
            DB::table('zarc_risk_imports')->insert([
                'id' => $attempt, 'snapshot_id' => $manifest['snapshotId'], 'season_start' => $manifest['seasonStart'],
                'state' => 'staging', 'started_at' => now(),
            ]);
            $count = 0;
            try {
                $rows = $this->csv->rows($path, $manifest);
                $batch = [];
                foreach ($rows as $record) {
                    $batch[] = ['import_id' => $attempt, ...$record];
                    $count++;
                    if (count($batch) === 500) {
                        if ($count % 5000 === 0) {
                            $this->files->assertCapacity($manifest['csvBytes']);
                        }
                        DB::table('zarc_risk_rows')->insert($batch);
                        $batch = [];
                    }
                }
                if ($batch !== []) {
                    DB::table('zarc_risk_rows')->insert($batch);
                }
                $integrity = $rows->getReturn();
                if ($integrity['rows'] !== $count
                    || (int) DB::table('zarc_risk_rows')->where('import_id', $attempt)->count() !== $count) {
                    throw new ZarcRiskException('ZARC_STAGING_INCOMPLETE', 'O staging não contém todas as linhas verificadas do CSV.');
                }
                DB::transaction(function () use ($manifest, $attempt, $count): void {
                    DB::table('zarc_risk_snapshots')->insert([
                        'id' => $manifest['snapshotId'], 'import_id' => $attempt,
                        'season_start' => $manifest['seasonStart'], 'season_end' => $manifest['seasonEnd'],
                        'contract_version' => ZarcRiskContract::VERSION,
                        'csv_bytes' => $manifest['csvBytes'], 'csv_sha256' => $manifest['csvSha256'],
                        'row_count' => $count, 'provenance' => json_encode($manifest, JSON_THROW_ON_ERROR),
                        'published_at' => now(),
                    ]);
                    DB::table('zarc_risk_publications')->updateOrInsert(
                        ['season_start' => $manifest['seasonStart']],
                        ['snapshot_id' => $manifest['snapshotId']],
                    );
                    DB::table('zarc_risk_imports')->where('id', $attempt)->update([
                        'state' => 'published', 'row_count' => $count, 'finished_at' => now(),
                    ]);
                });

                return ['snapshotId' => $manifest['snapshotId'], 'rows' => $count, 'reused' => false];
            } catch (Throwable $error) {
                $reason = $error instanceof ZarcRiskException ? $error->reason : 'ZARC_IMPORT_FAILED';
                DB::table('zarc_risk_imports')->where('id', $attempt)->update([
                    'state' => 'failed', 'row_count' => $count, 'failure_code' => $reason, 'finished_at' => now(),
                ]);
                if ($error instanceof ZarcRiskException) {
                    throw $error;
                }
                throw new ZarcRiskException('ZARC_IMPORT_FAILED', 'A importação falhou. Nenhum snapshot parcial substituiu a versão publicada.');
            }
        });
    }
}
