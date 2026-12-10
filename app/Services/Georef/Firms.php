<?php

namespace App\Services\Georef;

use App\Exceptions\IntegrationException;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PDO;
use PDOException;

class Firms
{
    public function __construct(private FireSnapshotCache $storage) {}

    public function snapshot(?string $version = null): array
    {
        $settings = $this->settings();
        $scope = 'firms:v4:'.hash('sha256', json_encode($settings, JSON_THROW_ON_ERROR));
        if ($version !== null) {
            $entry = $this->storage->get($scope, $version);
            if ($entry === null) {
                throw new IntegrationException('Os focos foram atualizados. Reinicie o carregamento.', 409);
            }

            return $this->checked($entry);
        }
        $current = $this->current($scope);
        if ($current !== null && $this->isFresh($current, $settings['ttl'])) {
            return $current;
        }
        $lock = Cache::lock($scope.':lock', 60);
        if (! $lock->get()) {
            if ($current !== null) {
                return $current;
            }
            throw new IntegrationException('Os focos estão sendo atualizados. Aguarde e tente novamente.', retryAfterSeconds: 5);
        }
        try {
            $refreshed = $this->current($scope);
            if ($refreshed !== null && $this->isFresh($refreshed, $settings['ttl'])) {
                return $refreshed;
            }
            try {
                $responses = Http::pool(function (Pool $pool) use ($settings): array {
                    $requests = [];
                    foreach ($settings['sources'] as $source) {
                        $requests[] = $pool->as($source)->accept('text/csv')
                            ->connectTimeout(3)->timeout(12)->withoutRedirecting()
                            ->get('https://firms.modaps.eosdis.nasa.gov/api/area/csv/'
                                .rawurlencode($settings['key']).'/'.$source.'/-74.2,-34,-34,6/'.$settings['days']);
                    }

                    return $requests;
                }, count($settings['sources']));

                return $this->store($responses, $settings, $scope);
            } catch (IntegrationException $error) {
                if ($current === null) {
                    throw $error;
                }
                Log::warning('Atualização FIRMS falhou; mantendo o último snapshot completo.', [
                    'version' => $current['version'],
                ]);

                return $current;
            }
        } finally {
            $lock->release();
        }
    }

    public function page(array $snapshot, int $offset, int $limit): array
    {
        $database = $this->storage->open($snapshot['storageKey']);
        $rows = $database->prepare('SELECT p.payload FROM point_order o JOIN points p ON p.rowid = o.point_rowid
            WHERE o.position > :offset ORDER BY o.position LIMIT :limit');
        $rows->bindValue(':limit', $limit, PDO::PARAM_INT);
        $rows->bindValue(':offset', $offset, PDO::PARAM_INT);
        $rows->execute();

        return array_map(fn (string $payload): array => json_decode($payload, true, 64, JSON_THROW_ON_ERROR),
            $rows->fetchAll(PDO::FETCH_COLUMN));
    }

    public function databasePath(array $snapshot): string
    {
        return $this->storage->path($snapshot['storageKey']);
    }

    private function current(string $scope): ?array
    {
        $version = Cache::get($scope.':current');
        if ($version === null) {
            $latest = $this->storage->latest($scope);
            if ($latest === null) {
                return null;
            }
            Cache::forever($scope.':current', $latest['version']);

            return $this->checked($latest);
        }
        if (! is_string($version) || ! preg_match('/\A[a-f0-9]{64}\z/', $version)) {
            throw new IntegrationException('O cache de focos está inconsistente. Solicite uma nova atualização.');
        }
        $entry = $this->storage->get($scope, $version);

        return $entry === null ? null : $this->checked($entry);
    }

    private function isFresh(array $entry, int $ttl): bool
    {
        try {
            return CarbonImmutable::parse($entry['updatedAt'])->addSeconds($ttl)->isFuture();
        } catch (\Throwable) {
            throw new IntegrationException('A data do cache de focos está inconsistente. Solicite uma nova atualização.');
        }
    }

    private function store(array $responses, array $settings, string $scope): array
    {
        [$database, $temporary] = $this->storage->temporary();
        try {
            $database->exec('CREATE TABLE points (
                id TEXT NOT NULL UNIQUE, acquired INTEGER NOT NULL,
                latitude REAL NOT NULL, longitude REAL NOT NULL, payload TEXT NOT NULL
            )');
            $insert = $database->prepare('INSERT OR IGNORE INTO points (id, acquired, latitude, longitude, payload)
                VALUES (?, ?, ?, ?, ?)');
            $database->beginTransaction();
            $errors = [];
            $succeeded = 0;
            $sourceCounts = [];
            foreach ($settings['sources'] as $source) {
                $sourceCounts[$source] = 0;
                $response = $responses[$source] ?? null;
                if (! $response instanceof Response || ! $response->successful()) {
                    $status = $response instanceof Response ? $response->status() : null;
                    Log::warning('Fonte FIRMS indisponível.', ['source' => $source, 'status' => $status]);
                    $errors[] = $source.': '.($status === null ? 'Não foi possível conectar à fonte.' : "HTTP {$status}.");

                    continue;
                }
                try {
                    $parsed = $this->parse($response->body(), $source);
                    foreach ($parsed as $feature) {
                        $insert->execute([
                            $feature['id'], $feature['properties']['acqTimestamp'],
                            $feature['geometry']['coordinates'][1], $feature['geometry']['coordinates'][0],
                            json_encode($feature, JSON_THROW_ON_ERROR),
                        ]);
                        $sourceCounts[$source] += $insert->rowCount();
                    }
                    $invalid = $parsed->getReturn();
                } catch (IntegrationException $error) {
                    Log::warning('Resposta FIRMS inválida.', ['source' => $source]);
                    $errors[] = $source.': '.$error->getMessage();

                    continue;
                }
                $succeeded++;
                if ($invalid > 0) {
                    $errors[] = $source.': '.$invalid.' registro(s) inválido(s) foram descartados.';
                }
            }
            if ($succeeded === 0) {
                throw new IntegrationException('Nenhuma fonte FIRMS confirmou uma resposta válida. Tente novamente.');
            }
            $database->commit();
            $database->exec('CREATE INDEX chronology ON points (acquired DESC, id)');
            $database->exec('CREATE INDEX vicinity ON points (latitude, longitude)');
            $database->exec('CREATE TABLE point_order (position INTEGER PRIMARY KEY, point_rowid INTEGER NOT NULL)');
            $database->exec('INSERT INTO point_order (point_rowid) SELECT rowid FROM points ORDER BY acquired DESC, id');
            $summary = [];
            $digest = hash_init('sha256');
            $points = (function () use ($database, &$summary, $digest): Generator {
                $rows = $database->query('SELECT payload FROM points ORDER BY acquired DESC, id');
                while (($payload = $rows->fetchColumn()) !== false) {
                    hash_update($digest, $payload."\n");
                    $feature = json_decode($payload, true, 64, JSON_THROW_ON_ERROR);
                    $group = $feature['properties']['satelliteGroup'];
                    $summary[$group] = ($summary[$group] ?? 0) + 1;
                    yield $feature;
                }
            })();
            $stats = $this->statistics($points);
            $pointsVersion = hash_final($digest);
            $updated = now('UTC')->toISOString();
            $entry = [
                'version' => hash('sha256', json_encode([$pointsVersion, $updated], JSON_THROW_ON_ERROR)),
                'pointsVersion' => $pointsVersion, 'pointCount' => $stats['total'],
                'storageKey' => hash('sha256', $scope.':points:'.$pointsVersion),
                'summary' => (object) $summary, 'stats' => $stats, 'sourceCounts' => $sourceCounts,
                'updatedAt' => $updated, 'sourceErrors' => $errors,
                'sourceStatus' => ['attempted' => count($settings['sources']), 'succeeded' => $succeeded],
            ];
            unset($insert, $points);
            $database = null;
            $this->storage->publish($temporary, $entry['storageKey']);
            $this->storage->remember($scope, $entry['version'], $entry);
            $this->storage->promote($scope, $entry['version']);

            return $entry;
        } catch (PDOException) {
            Log::error('Falha ao armazenar o snapshot completo FIRMS.');
            throw new IntegrationException('Não foi possível armazenar todos os focos. Verifique o espaço e as permissões do cache.');
        } finally {
            unset($insert, $points);
            $database = null;
            $this->storage->discard($temporary);
        }
    }

    private function settings(): array
    {
        $key = config('services.firms.key');
        if (config('services.firms.enabled') !== true || ! is_string($key)
            || ! preg_match('/\A[A-Za-z0-9_-]{10,256}\z/', trim($key))) {
            throw new IntegrationException('A consulta NASA FIRMS não está habilitada ou configurada no backend.');
        }
        $sources = array_values(array_unique([
            ...config('services.firms.sources', []), ...config('services.firms.goes_sources', []),
        ]));
        $days = config('services.firms.day_range');
        $ttl = config('services.firms.refresh_seconds');
        if (count($sources) === 0 || count($sources) > 8 || ! is_int($days) || $days < 1 || $days > 10
            || ! is_numeric($ttl) || $ttl < 30 || $ttl > 900) {
            throw new IntegrationException('Revise os limites e as fontes FIRMS na configuração do backend.');
        }
        foreach ($sources as $source) {
            if (! is_string($source) || ! preg_match('/\A[A-Z0-9_]{3,48}\z/', $source)) {
                throw new IntegrationException('Existe uma fonte FIRMS inválida na configuração do backend.');
            }
        }

        return ['key' => trim($key), 'sources' => $sources, 'days' => $days, 'ttl' => (int) $ttl];
    }

    private function checked(mixed $entry): array
    {
        if (! is_array($entry) || ! is_string($entry['storageKey'] ?? null)
            || ! is_int($entry['pointCount'] ?? null) || $entry['pointCount'] < 0
            || ! is_string($entry['pointsVersion'] ?? null)
            || ! is_string($entry['version'] ?? null) || ! is_string($entry['updatedAt'] ?? null)
            || ! is_array($entry['stats'] ?? null) || ($entry['stats']['total'] ?? null) !== $entry['pointCount']
            || ! is_array($entry['sourceStatus'] ?? null)
            || ! is_array($entry['sourceErrors'] ?? null)
            || (! is_array($entry['summary'] ?? null) && ! is_object($entry['summary'] ?? null))) {
            throw new IntegrationException('O cache de focos está inconsistente. Solicite uma nova atualização.');
        }
        $entry['summary'] = (object) $entry['summary'];

        return $entry;
    }

    private function parse(string $body, string $source): Generator
    {
        if (strlen($body) > 16 * 1024 * 1024) {
            throw new IntegrationException('A resposta da fonte excedeu o limite permitido.');
        }
        $stream = fopen('php://temp/maxmemory:2097152', 'w+');
        if ($stream === false) {
            throw new IntegrationException('Não foi possível processar a resposta de focos.');
        }
        try {
            if (fwrite($stream, $body) !== strlen($body)) {
                throw new IntegrationException('Não foi possível processar a resposta completa de focos.');
            }
            rewind($stream);
            $header = fgetcsv($stream, null, ',', '"', '');
            if (! is_array($header)) {
                throw new IntegrationException('A fonte não retornou um CSV de focos válido.');
            }
            $header = array_map(fn ($value): string => strtolower(trim((string) $value)), $header);
            $header[0] = ltrim($header[0], "\xEF\xBB\xBF");
            if (count(array_intersect(['latitude', 'lat'], $header)) === 0
                || count(array_intersect(['longitude', 'lon', 'lng'], $header)) === 0) {
                throw new IntegrationException('A fonte não retornou as colunas de coordenadas esperadas.');
            }
            $valid = 0;
            $invalid = 0;
            $detectionTimes = [];
            $latest = now('UTC')->addMinutes(10);
            while (($cells = fgetcsv($stream, null, ',', '"', '')) !== false) {
                if ($cells === [null]) {
                    continue;
                }
                if (count($cells) !== count($header)) {
                    $invalid++;

                    continue;
                }
                $row = array_combine($header, $cells);
                $lat = $this->number($row['latitude'] ?? $row['lat'] ?? null);
                $lng = $this->number($row['longitude'] ?? $row['lon'] ?? $row['lng'] ?? null);
                if ($lat === null || $lng === null || $lat < -34 || $lat > 6 || $lng < -74.2 || $lng > -34) {
                    $invalid++;

                    continue;
                }
                $date = trim((string) ($row['acq_date'] ?? ''));
                $time = trim((string) ($row['acq_time'] ?? ''));
                $time = ctype_digit($time) && strlen($time) <= 4 ? str_pad($time, 4, '0', STR_PAD_LEFT) : '';
                $detected = null;
                if (! preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $parts)
                    || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                    $date = '';
                }
                if ($date !== '' && strlen($time) === 4
                    && (int) substr($time, 0, 2) < 24 && (int) substr($time, 2, 2) < 60) {
                    $acquisition = $date.' '.$time;
                    if (! array_key_exists($acquisition, $detectionTimes)) {
                        // Memoize timestamp parsing only; detections are never limited.
                        if (count($detectionTimes) >= 256) {
                            array_shift($detectionTimes);
                        }
                        $candidate = CarbonImmutable::createFromFormat('!Y-m-d Hi', $acquisition, 'UTC');
                        $detectionTimes[$acquisition] = $candidate !== false && $candidate->year >= 2000
                            && $candidate->lte($latest) ? $candidate : null;
                    }
                    $detected = $detectionTimes[$acquisition];
                }
                $group = $this->satelliteGroup($source, (string) ($row['satellite'] ?? ''));
                $id = hash('sha256', implode('|', [$source, $date, $time, (string) $lat, (string) $lng]));
                $frp = $this->number($row['frp'] ?? $row['power'] ?? null);
                $confidence = strtolower(trim((string) ($row['confidence'] ?? $row['conf'] ?? '')));
                $numericConfidence = $this->number($confidence);
                if ($numericConfidence !== null && $numericConfidence >= 0 && $numericConfidence <= 100) {
                    $confidence = (string) $numericConfidence;
                } elseif (! in_array($confidence, ['l', 'n', 'h', 'low', 'nominal', 'high'], true)) {
                    $confidence = null;
                }
                $valid++;
                yield [
                    'type' => 'Feature', 'id' => $id,
                    'geometry' => ['type' => 'Point', 'coordinates' => [$lng, $lat]],
                    'properties' => [
                        'id' => $id, 'name' => "Foco detectado ({$group})",
                        'source' => 'firms', 'pointCategory' => 'fire', 'feed' => $source,
                        'sourceType' => str_contains($source, 'GOES') ? 'goes' : 'firms',
                        'satellite' => $group, 'satelliteGroup' => $group,
                        'latitude' => $lat, 'longitude' => $lng,
                        'acqDate' => $date, 'acqTime' => $time,
                        'acqDatetime' => $detected?->format('Y-m-d\TH:i:s\Z'),
                        'acqTimestamp' => $detected === null ? 0 : $detected->timestamp * 1000,
                        'daynight' => in_array($row['daynight'] ?? '', ['D', 'N'], true) ? $row['daynight'] : null,
                        'confidence' => $confidence, 'frp' => $frp !== null && $frp >= 0 ? $frp : null,
                        'brightness' => $this->number($row['bright_ti4'] ?? $row['brightness'] ?? $row['bright_t31'] ?? null),
                    ],
                ];
            }
            if ($invalid > 0 && $valid === 0) {
                throw new IntegrationException('A fonte retornou somente registros de focos inválidos.');
            }

            return $invalid;
        } finally {
            fclose($stream);
        }
    }

    private function number(mixed $value): ?float
    {
        return is_numeric($value) && is_finite((float) $value) ? (float) $value : null;
    }

    private function satelliteGroup(string $source, string $satellite): string
    {
        $label = strtoupper($source.' '.$satellite);
        foreach (['16', '18', '19'] as $number) {
            if (str_contains($label, 'GOES'.$number) || str_contains($label, 'G'.$number)) {
                return 'GOES-'.$number;
            }
        }
        foreach (['21', '20'] as $number) {
            if (str_contains($label, 'NOAA'.$number)) {
                return 'VIIRS-NOAA'.$number;
            }
        }
        if (str_contains($label, 'SNPP')) {
            return 'VIIRS-SNPP';
        }
        if (str_contains($label, 'MODIS')) {
            return match (strtoupper($satellite)) {
                'A', 'AQUA' => 'MODIS-AQUA', 'T', 'TERRA' => 'MODIS-TERRA', default => 'MODIS',
            };
        }

        return str_contains($label, 'GOES') ? 'GOES' : 'OUTROS';
    }

    private function statistics(iterable $points): array
    {
        $stats = [
            'total' => 0, 'highConfidence' => 0, 'totalFrp' => 0, 'frpCount' => 0,
            'dayCount' => 0, 'nightCount' => 0, 'missingTimeCount' => 0,
        ];
        foreach (['byHour', 'byHourHighConfidence', 'byHourDay', 'byHourNight', 'recentByHour', 'recentByHourHighConfidence'] as $key) {
            $stats[$key] = array_fill(0, 24, 0);
        }
        $firstHour = now('UTC')->startOfHour()->subHours(7)->timestamp * 1000;
        $latest = now('UTC')->timestamp * 1000;
        $hours = [];
        foreach ($points as $feature) {
            $stats['total']++;
            $properties = $feature['properties'];
            $confidence = $properties['confidence'];
            $high = in_array($confidence, ['h', 'high'], true) || (is_numeric($confidence) && (float) $confidence >= 80);
            $stats['highConfidence'] += (int) $high;
            if ($properties['frp'] !== null && $properties['frp'] > 0) {
                $stats['totalFrp'] += $properties['frp'];
                $stats['frpCount']++;
            }
            if ($properties['acqDatetime'] === null) {
                $stats['missingTimeCount']++;

                continue;
            }
            $hour = $hours[$properties['acqTimestamp']] ??= CarbonImmutable::parse($properties['acqDatetime'])
                ->setTimezone('America/Sao_Paulo')->hour;
            $day = $hour >= 6 && $hour < 18;
            $stats['byHour'][$hour]++;
            $stats['byHourHighConfidence'][$hour] += (int) $high;
            $stats[$day ? 'dayCount' : 'nightCount']++;
            $stats[$day ? 'byHourDay' : 'byHourNight'][$hour]++;
            if ($properties['acqTimestamp'] >= $firstHour && $properties['acqTimestamp'] <= $latest) {
                $stats['recentByHour'][$hour]++;
                $stats['recentByHourHighConfidence'][$hour] += (int) $high;
            }
        }
        $stats['totalFrp'] = (int) round($stats['totalFrp']);

        return $stats;
    }
}
