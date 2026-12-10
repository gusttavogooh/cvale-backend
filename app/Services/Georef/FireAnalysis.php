<?php

namespace App\Services\Georef;

use App\Exceptions\IntegrationException;
use App\Models\User;
use App\Services\Proagro\AreaValidation;
use App\Services\Proagro\Geometry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PDO;
use PDOException;

class FireAnalysis
{
    public function __construct(
        private MapData $map,
        private Geometry $geometry,
        private AreaValidation $engine,
        private Firms $firms,
        private FireSnapshotCache $storage,
    ) {}

    public function forUser(User $user, array $snapshot, int $offset = 0, int $limit = 1000): array
    {
        $data = $this->prepare($user, $snapshot);
        $response = $data;
        unset($response['storageKey'], $response['version']);
        $response['fireAnalysis']['alerts'] = $this->alerts($data, $offset, $limit);
        $response['fireAnalysisPagination'] = [
            'nextOffset' => $offset + $limit < $data['fireAnalysis']['totalAlerts'] ? $offset + $limit : null,
        ];

        return $response;
    }

    private function prepare(User $user, array $snapshot): array
    {
        $coverage = DB::transaction(fn (): array => $this->map->areas($user));
        $areas = [];
        foreach ($coverage['features'] as $feature) {
            $wkt = $this->geometry->toWkt($feature['geometry']);
            if ($wkt === null) {
                throw new IntegrationException('A geometria de uma área mudou. Atualize os dados e tente novamente.', 409);
            }
            $areas[] = ['id' => $feature['id'], 'name' => $feature['properties']['name'], 'wkt' => $wkt];
        }
        $areaVersion = $this->areaVersion($areas, $coverage);
        $scope = 'fire-analysis:v2:'.$user->getKey();
        $version = hash('sha256', $snapshot['pointsVersion'].':'.$areaVersion);
        $cached = $this->storage->get($scope, $version);
        if ($cached !== null) {
            if (! is_array($cached) || ! is_array($cached['fireAnalysis'] ?? null)
                || ! is_int($cached['fireAnalysis']['totalAlerts'] ?? null)
                || ($cached['areaVersion'] ?? null) !== $areaVersion) {
                throw new IntegrationException('A análise salva está inconsistente. Solicite uma nova atualização.');
            }

            return $cached;
        }
        $lock = Cache::lock($scope.':build:'.$version, 120);
        if (! $lock->get()) {
            throw new IntegrationException('A análise de focos está em andamento. Aguarde e tente novamente.', retryAfterSeconds: 5);
        }
        try {
            $cached = $this->storage->get($scope, $version);
            if ($cached !== null) {
                return $cached;
            }
            [$database, $temporary] = $this->storage->temporary();
            try {
                $database->exec('CREATE TABLE alerts (
                    id TEXT PRIMARY KEY, distance REAL NOT NULL, payload TEXT NOT NULL
                ) WITHOUT ROWID');
                $database = null;
                $analysis = [
                    'alerts' => [], 'totalAreas' => $coverage['vectorPointCoverage']['total'],
                    'invalidAreas' => $coverage['vectorPointCoverage']['invalid'], 'invalidAreaDetails' => [],
                    'invalidPoints' => 0, 'missingDetectionTimes' => 0, 'geometryValidation' => 'topological',
                ];
                foreach (array_chunk($areas, 250) ?: [[]] as $index => $chunk) {
                    $result = $this->engine->analyzeFireSnapshot($chunk, $this->firms->databasePath($snapshot), $temporary);
                    array_push($analysis['invalidAreaDetails'], ...$result['invalidAreaDetails']);
                    $analysis['invalidAreas'] += $result['invalidAreas'];
                    $coverage['vectorPointCoverage']['invalid'] += $result['invalidAreas'];
                    foreach ($result['invalidAreaDetails'] as $invalid) {
                        $coverage['importedPlotCoverage']['invalid'] += (int) str_starts_with($invalid['id'], 'proagro-');
                    }
                    if ($index === 0) {
                        $analysis['invalidPoints'] = $result['invalidPoints'];
                        $analysis['missingDetectionTimes'] = $result['missingDetectionTimes'];
                    }
                }
                $database = new PDO('sqlite:'.$temporary, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $database->exec('CREATE INDEX proximity ON alerts (distance, id)');
                $analysis['totalAlerts'] = (int) $database->query('SELECT COUNT(*) FROM alerts')->fetchColumn();
                $database = null;
                unset($coverage['features']);
                $response = [
                    ...$coverage, 'fireAnalysis' => $analysis, 'areaVersion' => $areaVersion,
                    'storageKey' => hash('sha256', $scope.':'.$version), 'version' => $version,
                ];
                $this->storage->publish($temporary, $response['storageKey']);
                $this->storage->remember($scope, $version, $response);

                return $response;
            } catch (PDOException) {
                Log::error('Falha ao armazenar a análise completa de focos.');
                throw new IntegrationException('Não foi possível armazenar a análise completa de focos. Verifique o cache.');
            } finally {
                $database = null;
                $this->storage->discard($temporary);
            }
        } finally {
            $lock->release();
        }
    }

    private function alerts(array $data, int $offset = 0, int $limit = 1000, ?array $requested = null): array
    {
        $database = $this->storage->open($data['storageKey']);
        if ($requested !== null) {
            $payloads = [];
            foreach (array_chunk($requested, 500) as $chunk) {
                $placeholders = implode(',', array_fill(0, count($chunk), '?'));
                $rows = $database->prepare('SELECT payload FROM alerts WHERE id IN ('.$placeholders.')');
                $rows->execute($chunk);
                array_push($payloads, ...$rows->fetchAll(PDO::FETCH_COLUMN));
            }
        } else {
            $rows = $database->prepare('SELECT payload FROM alerts ORDER BY distance, id LIMIT :limit OFFSET :offset');
            $rows->bindValue(':limit', $limit, PDO::PARAM_INT);
            $rows->bindValue(':offset', $offset, PDO::PARAM_INT);
            $rows->execute();
            $payloads = $rows->fetchAll(PDO::FETCH_COLUMN);
        }

        return array_map(fn (string $payload): array => json_decode($payload, true, 64, JSON_THROW_ON_ERROR),
            $payloads);
    }

    public function save(User $user, array $snapshot, array $requested): array
    {
        $data = $this->prepare($user, $snapshot);
        $analysis = $data['fireAnalysis'];
        if ($snapshot['sourceErrors'] !== [] || $snapshot['sourceStatus']['succeeded'] !== $snapshot['sourceStatus']['attempted']
            || $analysis['totalAreas'] === 0 || $analysis['invalidAreas'] > 0
            || $analysis['invalidPoints'] > 0 || $analysis['missingDetectionTimes'] > 0
            || now('UTC')->diffInSeconds($snapshot['updatedAt'], absolute: true) > 900) {
            throw new IntegrationException('A cobertura de focos está incompleta. Atualize ou corrija as áreas antes de salvar.', 422);
        }
        $available = array_column($this->alerts($data, requested: $requested), null, 'id');
        foreach ($requested as $id) {
            if (! isset($available[$id])) {
                throw new IntegrationException('Uma associação não pertence às áreas ou à consulta atual. Atualize a análise.', 422);
            }
        }

        return DB::transaction(function () use ($user, $snapshot, $requested, $available, $data): array {
            $actor = User::query()->lockForUpdate()->findOrFail($user->getKey());
            abort_unless($actor->isAccountReady(), 403, 'Conta sem permissão para registrar focos.');
            $keys = array_values(array_unique(array_map(fn (string $id): string => $available[$id]['vectorId'], $requested)));
            $plots = array_map(fn (string $id): string => substr($id, 8),
                array_values(array_filter($keys, fn (string $id): bool => str_starts_with($id, 'proagro-'))));
            DB::table('proagro_plots')->whereIn('id', $plots)->orderBy('id')->lockForUpdate()->get('id');
            DB::table('georef_vectors')->where(function ($query) use ($keys, $plots): void {
                $query->whereIn('id', $keys)->orWhereIn('plot_id', $plots);
            })->orderBy('id')->lockForUpdate()->get('id');
            $current = $this->map->areas($actor);
            $currentAreas = array_map(fn (array $feature): array => [
                'id' => $feature['id'], 'name' => $feature['properties']['name'],
                'wkt' => $this->geometry->toWkt($feature['geometry']),
            ], $current['features']);
            if (! hash_equals($data['areaVersion'], $this->areaVersion($currentAreas, $current))) {
                throw new IntegrationException('As áreas ou suas permissões mudaram durante a análise. Atualize e tente novamente.', 409);
            }
            $rows = [];
            foreach ($requested as $id) {
                $alert = $available[$id];
                $rows[] = [
                    'id' => (string) Str::uuid(), 'user_id' => $actor->getKey(),
                    'workspace_id' => $actor->owner_id ?? $actor->getKey(),
                    'vector_key' => $alert['vectorId'], 'fire_key' => $alert['fireId'],
                    'snapshot_version' => $snapshot['version'],
                    'payload' => json_encode($alert, JSON_THROW_ON_ERROR),
                    'created_at' => now('UTC'), 'updated_at' => now('UTC'),
                ];
            }
            DB::table('georef_fire_connections')->upsert($rows, ['user_id', 'vector_key', 'fire_key'],
                ['snapshot_version', 'payload', 'updated_at']);

            return [
                'processed' => count($requested), 'saved' => count($requested), 'failed' => 0,
                'items' => array_map(fn (string $id): array => ['id' => $id, 'status' => 'saved'], $requested),
                'version' => $snapshot['version'],
            ];
        }, attempts: 3);
    }

    public function saved(User $user, int $offset = 0, int $limit = 1000): array
    {
        $keys = array_column($this->map->areas($user)['features'], 'id');
        $rows = DB::table('georef_fire_connections')->where('user_id', $user->getKey())
            ->whereIn('vector_key', $keys)->orderBy('id')->offset($offset)->limit($limit + 1)->get(['payload', 'updated_at']);

        return [
            'items' => $rows->take($limit)->map(fn (object $row): array => [
                ...json_decode($row->payload, true, 64, JSON_THROW_ON_ERROR), 'savedAt' => $row->updated_at,
            ])->all(),
            'pagination' => ['nextOffset' => $rows->count() > $limit ? $offset + $limit : null],
        ];
    }

    private function areaVersion(array $areas, array $coverage): string
    {
        return hash('sha256', json_encode([
            $areas, $coverage['importedPlotCoverage'], $coverage['vectorPointCoverage'],
        ], JSON_THROW_ON_ERROR));
    }
}
