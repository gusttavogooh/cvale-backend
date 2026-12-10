<?php

namespace App\Services\Satellite;

use App\Exceptions\IntegrationException;
use App\Models\User;
use App\Services\Weather\WeatherAreas;
use App\Services\Weather\WeatherValues;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class CopernicusInsights
{
    public function __construct(
        private WeatherAreas $areas, private CopernicusClient $client, private CopernicusLayers $layers,
        private CopernicusGeometry $geometry, private CopernicusCache $cache, private CopernicusPolygonStatistics $statisticsReader,
    ) {}

    private function actor(User $user): User
    {
        $fresh = User::query()->find($user->getKey());
        abort_unless($fresh instanceof User && $fresh->isAccountReady() && $fresh->role !== 'superadmin'
            && $fresh->role === $user->role && $fresh->owner_id === $user->owner_id,
            403, 'A conta ou o vínculo operacional foi alterado. Atualize a sessão.');

        return $fresh;
    }

    private function context(User $user, string $areaId, bool $validate = false): array
    {
        $actor = $this->actor($user);
        $snapshot = $validate ? $this->areas->one($actor, $areaId) : $this->areas->snapshot($actor, $areaId);
        $spatial = $this->geometry->prepare($snapshot['geometry']);

        return [
            'snapshot' => $snapshot, 'spatial' => $spatial,
            'hash' => hash('sha256', json_encode([
                'native-raster-v1', $actor->id, $actor->role, $actor->owner_id, $snapshot['hash'],
                $this->client->fingerprint(), $this->layers->fingerprint(),
            ], JSON_THROW_ON_ERROR)),
        ];
    }

    private function sameContext(User $user, array $context): void
    {
        $fresh = $this->context($user, $context['snapshot']['id']);
        abort_unless(hash_equals($context['hash'], $fresh['hash']), 409, 'A área ou a configuração orbital foi alterada. Refaça a busca.');
    }

    public function search(User $user, array $input): array
    {
        $this->client->assertEnabled();
        $this->layers->assertEnabled($input['itemType']);
        $context = $this->context($user, $input['areaId']);
        $key = hash('sha256', 'catalog:'.$context['hash'].json_encode([$input['itemType'], $input['fromDate'], $input['toDate']], JSON_THROW_ON_ERROR));
        $entry = $this->cache->get($key, $user->id, 'catalog');
        $hit = $entry !== null;
        if ($entry === null) {
            $lock = Cache::lock('copernicus:load:'.$key, 90);
            if (! $lock->get()) {
                throw new IntegrationException('A busca orbital já está em andamento.', retryAfterSeconds: 5);
            }
            try {
                $entry = $this->cache->get($key, $user->id, 'catalog');
                $hit = $entry !== null;
                if ($entry === null) {
                    $validated = $this->context($user, $input['areaId'], true);
                    abort_unless(hash_equals($context['hash'], $validated['hash']), 409, 'A geometria foi alterada. Refaça a busca.');
                    $scenes = $this->catalog($context, $input);
                    $payload = [
                        'areaId' => $input['areaId'], 'itemType' => $input['itemType'],
                        'fromDate' => $input['fromDate'], 'toDate' => $input['toDate'], 'features' => $scenes,
                    ];
                    $this->client->assertPublic($payload);
                    $entry = $this->cache->put($key, $user->id, 'catalog', $context['hash'], $payload,
                        fn () => $this->sameContext($user, $context), (string) Str::uuid());
                }
            } finally {
                $lock->release();
            }
        }
        abort_unless(hash_equals($entry['contextHash'], $context['hash']), 409, 'O contexto orbital mudou. Refaça a busca.');
        $this->sameContext($user, $context);

        return [
            ...$entry['data'], 'queryId' => $entry['receiptId'], 'expiresAt' => $entry['expiresAt'], 'cache' => $hit ? 'HIT' : 'MISS',
            'rendering' => 'selected-product', 'sceneExclusive' => true,
        ];
    }

    private function catalog(array $context, array $input): array
    {
        $from = CarbonImmutable::parse($input['fromDate'], 'UTC')->startOfDay();
        $to = CarbonImmutable::parse($input['toDate'], 'UTC')->endOfDay();
        $body = [
            'collections' => [CopernicusLayers::PRODUCTS[$input['itemType']]],
            'intersects' => $context['snapshot']['geometry'], 'datetime' => $from->toISOString().'/'.$to->toISOString(), 'limit' => 100,
        ];
        $scenes = $cursors = [];
        $started = microtime(true);
        for ($page = 0; $page < 20; $page++) {
            if (microtime(true) - $started > 40) {
                throw new IntegrationException('A busca orbital excedeu o tempo seguro. Reduza o período; nenhum catálogo parcial foi salvo.');
            }
            $data = $this->client->catalog($body);
            if (($data['type'] ?? null) !== 'FeatureCollection' || ! is_array($data['features'] ?? null)
                || ! array_is_list($data['features']) || count($data['features']) > 100
                || ! is_int($data['numberReturned'] ?? null)
                || ! is_array($data['links'] ?? null) || ! array_is_list($data['links']) || count($data['links']) > 20
                || count(array_filter($data['links'], is_array(...))) !== count($data['links'])) {
                throw new IntegrationException('O catálogo orbital retornou uma página inválida.');
            }
            foreach ($data['features'] as $feature) {
                $scene = $this->scene($feature, $input['itemType'], $from, $to);
                if ($scene === null) {
                    continue;
                }
                if (isset($scenes[$scene['id']])) {
                    throw new IntegrationException('O catálogo orbital repetiu uma cena entre páginas. Reduza o período e tente novamente.');
                }
                $scenes[$scene['id']] = $scene;
            }
            if ($data['numberReturned'] !== count($data['features'])) {
                throw new IntegrationException('O catálogo orbital retornou uma contagem inconsistente.');
            }
            $next = null;
            $nextLinks = array_values(array_filter($data['links'] ?? [], fn ($link): bool => is_array($link) && ($link['rel'] ?? null) === 'next'));
            if ($nextLinks !== []) {
                if (count($nextLinks) !== 1 || ($nextLinks[0]['href'] ?? null) !== CopernicusClient::CATALOG
                    || ($nextLinks[0]['method'] ?? null) !== 'POST'
                    || ! is_array($nextLinks[0]['body'] ?? null) || ! array_key_exists('token', $nextLinks[0]['body'])) {
                    throw new IntegrationException('O catálogo orbital não informou uma continuação segura. Nenhum resultado parcial foi salvo.');
                }
                $next = $nextLinks[0]['body']['token'];
            }
            if ($next === null) {
                $values = array_values($scenes);
                usort($values, fn (array $left, array $right): int => strcmp($right['acquired'], $left['acquired']) ?: strcmp($left['id'], $right['id']));

                return $values;
            }
            if ((! is_string($next) && ! is_int($next)) || strlen((string) $next) > 2048
                || ! preg_match('/\A[\x21-\x7e]+\z/', (string) $next) || isset($cursors[(string) $next]) || $data['features'] === []) {
                throw new IntegrationException('O catálogo orbital retornou uma paginação inválida ou repetida.');
            }
            $cursors[(string) $next] = true;
            $body['token'] = (string) $next;
        }

        throw new IntegrationException('O catálogo orbital excedeu 2.000 cenas. Reduza o período; nenhum catálogo parcial foi salvo.');
    }

    private function scene(mixed $feature, string $product, CarbonImmutable $from, CarbonImmutable $to): ?array
    {
        $id = is_array($feature) ? ($feature['id'] ?? null) : null;
        $acquired = is_array($feature) ? ($feature['properties']['datetime'] ?? null) : null;
        $cloud = is_array($feature) ? ($feature['properties']['eo:cloud_cover'] ?? null) : null;
        if (! is_array($feature) || ($feature['type'] ?? null) !== 'Feature' || ($feature['collection'] ?? null) !== CopernicusLayers::PRODUCTS[$product]
            || ! is_string($id) || ! preg_match('/\A[A-Za-z0-9._:-]{1,256}\z/', $id)
            || ! is_string($acquired) || WeatherValues::instant($acquired) === null
            || ($cloud !== null && WeatherValues::number($cloud, 0, 100) === null)) {
            throw new IntegrationException('O catálogo orbital contém uma cena inválida.');
        }
        $date = CarbonImmutable::parse($acquired)->utc();
        if ($date->lessThan($from) || $date->greaterThan($to)) {
            throw new IntegrationException('O catálogo orbital retornou uma aquisição fora do período solicitado.');
        }
        if ($product === 'Sentinel1GRD') {
            $mode = $feature['properties']['sar:instrument_mode'] ?? null;
            $polarizations = $feature['properties']['sar:polarizations'] ?? null;
            $type = $feature['properties']['product:type'] ?? null;
            if (! in_array($mode, ['IW', 'EW', 'SM'], true) || ! is_array($polarizations) || ! array_is_list($polarizations)
                || $polarizations === [] || count(array_filter($polarizations, fn ($value): bool => in_array($value, ['VV', 'VH', 'HH', 'HV'], true))) !== count($polarizations)
                || ! is_string($type) || $type === '') {
                throw new IntegrationException('O catálogo retornou metadados radar inválidos.');
            }
            if ($mode !== 'IW' || array_diff(['VV', 'VH'], $polarizations) !== [] || $type !== 'IW_GRDH_1S') {
                return null;
            }
        }

        if ($product === 'Landsat89L1' && ! in_array($feature['properties']['platform'] ?? null, ['landsat-8', 'landsat-9'], true)) {
            throw new IntegrationException('O catálogo retornou uma plataforma diferente de Landsat 8/9.');
        }

        return [
            'id' => $id, 'acquired' => $date->toISOString(), 'cloud_cover' => $cloud === null ? null : (float) $cloud / 100,
            'itemType' => $product, 'thumbnailUrl' => null,
        ];
    }

    public function selection(User $user, string $queryId, string $sceneId, string $layer): array
    {
        $this->client->assertEnabled();
        $this->actor($user);
        $entry = $this->cache->receipt($queryId, $user->id);
        abort_if($entry === null, 404, 'A consulta orbital não existe, expirou ou está fora do seu acesso. Refaça a busca.');
        $context = $this->context($user, $entry['data']['areaId']);
        abort_unless(hash_equals($entry['contextHash'], $context['hash']), 409, 'A área ou a configuração mudou. Refaça a busca orbital.');
        $scene = null;
        foreach ($entry['data']['features'] as $candidate) {
            if ($candidate['id'] === $sceneId) {
                $scene = $candidate;
                break;
            }
        }
        abort_if($scene === null, 422, 'A cena não pertence a esta consulta orbital.');
        $definition = $this->layers->definition($entry['data']['itemType'], $layer);
        $this->layers->assertEnabled($entry['data']['itemType']);

        return compact('entry', 'context', 'scene', 'definition', 'layer');
    }

    public function currentSelection(User $user, array $selection): void
    {
        $this->sameContext($user, $selection['context']);
        abort_if($this->cache->receipt($selection['entry']['receiptId'], $user->id) === null,
            404, 'A consulta orbital expirou durante o processamento. Refaça a busca.');
    }

    private function range(array $selection): array
    {
        $from = CarbonImmutable::parse($selection['scene']['acquired'])->utc();

        return ['from' => $from->toISOString(), 'to' => $from->addSecond()->toISOString()];
    }

    private function input(array $selection, array $bbox): array
    {
        return [
            'bounds' => [
                'bbox' => $bbox, 'geometry' => $selection['context']['spatial']['geometry'],
                'properties' => ['crs' => 'http://www.opengis.net/def/crs/EPSG/0/3857'],
            ],
            'scenes' => [$selection['scene']],
        ];
    }

    private function result(User $user, array $selection, string $kind, array $dimensions, callable $produce, bool $cacheOnly = false, array $pinnedCatalogs = []): array
    {
        $key = hash('sha256', json_encode([
            $kind, $selection['context']['hash'], $selection['entry']['data']['itemType'],
            $selection['scene']['id'], $selection['scene']['acquired'], $selection['layer'], $dimensions,
        ], JSON_THROW_ON_ERROR));
        $entry = $this->cache->get($key, $user->id, $kind);
        if ($entry !== null) {
            $this->currentSelection($user, $selection);

            return $entry['data'] + ['cache' => 'HIT'];
        }
        abort_if($cacheOnly, 409, 'O recorte não está salvo no cache privado. O relatório não realiza nova aquisição comercial.');
        $lock = Cache::lock('copernicus:load:'.$key, 110);
        if (! $lock->get()) {
            throw new IntegrationException('Este processamento orbital já está em andamento.', retryAfterSeconds: 5);
        }
        try {
            $entry = $this->cache->get($key, $user->id, $kind);
            if ($entry !== null) {
                $this->currentSelection($user, $selection);

                return $entry['data'] + ['cache' => 'HIT'];
            }
            $data = $produce();
            $this->client->assertPublic($data);
            if (isset($data['processing'])) {
                $this->currentSelection($user, $selection);

                return $data + ['cache' => 'PROGRESS'];
            }
            $entry = $this->cache->put($key, $user->id, $kind, $selection['context']['hash'], $data,
                fn () => $this->currentSelection($user, $selection), pinnedKeys: array_values(array_unique([$selection['entry']['key'], ...$pinnedCatalogs])));

            return $entry['data'] + ['cache' => 'MISS'];
        } finally {
            $lock->release();
        }
    }

    public function tile(User $user, array $input): array
    {
        $selection = $this->selection($user, $input['queryId'], $input['sceneId'], $input['layerId']);
        $bbox = $this->geometry->tile((int) $input['z'], (int) $input['x'], (int) $input['y']);
        $mask = $this->geometry->mask($selection['context']['spatial']['geometry'], $bbox);
        if ($this->geometry->emptyMask($mask)) {
            $this->currentSelection($user, $selection);

            return ['bytes' => $this->geometry->clip(null, $mask), 'cache' => 'BYPASS', 'outcome' => 'outside_area'];
        }
        $result = $this->result($user, $selection, 'image', $bbox, function () use ($selection, $bbox, $mask): array {
            $bytes = $this->client->render([
                'input' => $this->input($selection, $bbox),
                'product' => $selection['entry']['data']['itemType'],
                'output' => ['width' => 256, 'height' => 256],
                'settings' => $this->layers->settings($selection['entry']['data']['itemType'], $selection['layer']),
            ]);

            return ['png' => base64_encode($this->geometry->clip($bytes, $mask))];
        }, (bool) ($input['cacheOnly'] ?? false));
        $bytes = base64_decode($result['png'], true);
        if (! is_string($bytes)) {
            throw new IntegrationException('A imagem orbital armazenada está inconsistente.');
        }
        $this->geometry->assertPng($bytes);

        return ['bytes' => $bytes, 'cache' => $result['cache'], 'outcome' => 'rendered'];
    }

    public function polygonStatistics(User $user, array $selection, ?array $period = null, array $pinnedCatalogs = []): array
    {
        abort_unless(in_array($selection['entry']['data']['itemType'], CopernicusLayers::NDVI_COMPARISON_PRODUCTS, true)
            && $selection['definition']['kind'] === 'ndvi', 422, 'A comparação exige NDVI Sentinel-2; sensores diferentes não são substitutos.');
        $grid = $this->geometry->statisticsGrid($selection['context']['spatial']);
        $daily = $period !== null;
        $range = $daily
            ? [
                'from' => CarbonImmutable::parse($period['from'], 'UTC')->startOfDay()->toISOString(),
                'to' => CarbonImmutable::parse($period['to'], 'UTC')->addDay()->startOfDay()->toISOString(),
            ]
            : $this->range($selection);
        abort_if($daily && (CarbonImmutable::parse($range['from'])->diffInDays(CarbonImmutable::parse($range['to'])) > 401
            || $range['from'] >= $range['to']), 422, 'A série NDVI deve ter até 401 dias inclusivos.');

        return $this->result($user, $selection, $daily ? 'ndvi-series' : 'ndvi-area', [$grid, $range, 'polygon-v1'], function () use ($user, $selection, $grid, $range, $daily, $pinnedCatalogs): array {
            $input = $this->input($selection, $selection['context']['spatial']['bbox']);
            if ($daily) {
                $catalog = $selection['entry']['data'];
                $lastDate = CarbonImmutable::parse($range['to'])->subDay()->toDateString();
                $scenes = $catalog['fromDate'] <= substr($range['from'], 0, 10) && $catalog['toDate'] >= $lastDate
                    ? $catalog['features']
                    : $this->catalog($selection['context'], [
                        'itemType' => $catalog['itemType'], 'fromDate' => substr($range['from'], 0, 10), 'toDate' => $lastDate,
                    ]);
                $input['scenes'] = array_values(array_filter($scenes, fn (array $scene): bool => $scene['acquired'] >= $range['from'] && $scene['acquired'] < $range['to']));
            }
            $sceneVersions = array_column($input['scenes'], null, 'id');
            ksort($sceneVersions, SORT_STRING);
            $progressKey = hash('sha256', json_encode([
                'native-series-progress-v1', $selection['context']['hash'], $selection['entry']['data']['itemType'],
                $selection['layer'], $grid, $range, $sceneVersions,
            ], JSON_THROW_ON_ERROR));
            $progress = $daily ? $this->cache->get($progressKey, $user->id, 'ndvi-series') : null;
            if ($progress !== null && ! hash_equals($progress['contextHash'], $selection['context']['hash'])) {
                throw new IntegrationException('O contexto da série mudou. Refaça a busca orbital.');
            }
            $response = $this->client->statistics([
                'input' => $input,
                'product' => $selection['entry']['data']['itemType'],
                'settings' => $this->layers->settings($selection['entry']['data']['itemType'], $selection['layer'], true),
                ...($daily ? ['budgetSeconds' => 12, 'checkpoint' => $progress['data'] ?? (object) []] : []),
                'aggregation' => [
                    'timeRange' => $range, 'daily' => $daily, ...$grid,
                ],
            ]);
            if ($daily && ($response['status'] ?? null) === 'PROCESSING') {
                $done = $response['completedScenes'] ?? null;
                $total = $response['totalScenes'] ?? null;
                $days = $response['completedDays'] ?? null;
                if (! is_int($done) || ! is_int($total) || $done <= ($progress['data']['completedScenes'] ?? 0)
                    || $done >= $total || $total !== count($input['scenes']) || ! is_array($days) || $days === []) {
                    throw new IntegrationException('O processamento da série retornou um progresso inválido.');
                }
                $expected = [];
                foreach ($input['scenes'] as $scene) {
                    $expected[substr($scene['acquired'], 0, 10)][] = $scene['id'];
                }
                $completed = 0;
                foreach ($days as $date => $ids) {
                    if (! isset($expected[$date]) || ! is_array($ids) || ! array_is_list($ids)
                        || count(array_filter($ids, is_string(...))) !== count($ids)) {
                        throw new IntegrationException('A série retornou produtos não autorizados.');
                    }
                    sort($ids);
                    sort($expected[$date]);
                    if ($ids !== $expected[$date]) {
                        throw new IntegrationException('A série retornou um dia incompleto.');
                    }
                    $completed += count($ids);
                }
                $rows = $this->statisticsReader->read([...$response, 'status' => 'OK'], $range, $grid['width'] * $grid['height'], true);
                $dates = array_keys($days);
                $rowDates = array_column($rows, 'date');
                sort($dates);
                sort($rowDates);
                if ($completed !== $done || $dates !== $rowDates) {
                    throw new IntegrationException('Os intervalos processados da série estão inconsistentes.');
                }
                $this->client->assertPublic($response);
                $this->cache->put($progressKey, $user->id, 'ndvi-series', $selection['context']['hash'], $response,
                    fn () => $this->currentSelection($user, $selection),
                    pinnedKeys: array_values(array_unique([$selection['entry']['key'], ...$pinnedCatalogs])));

                return ['processing' => ['completedScenes' => $done, 'totalScenes' => $total]];
            }

            return ['rows' => $this->statisticsReader->read($response, $range, $grid['width'] * $grid['height'], $daily)];
        }, pinnedCatalogs: $pinnedCatalogs);
    }

    public function pixel(User $user, array $input): array
    {
        $selection = $this->selection($user, $input['queryId'], $input['sceneId'], $input['layerId']);
        abort_if($selection['definition']['kind'] === null, 422, 'Esta composição não possui leitura de índice.');
        [$x, $y] = $this->geometry->project((float) $input['lon'], (float) $input['lat']);
        abort_unless($this->geometry->covers($selection['context']['spatial']['geometry'], $x, $y), 422, 'O ponto está fora da área autorizada ou dentro de um furo.');
        $bbox = $this->geometry->cell((float) $input['lon'], (float) $input['lat'], $selection['definition']['resolutionM']);
        $data = $this->result($user, $selection, 'pixel', $bbox, function () use ($selection, $bbox): array {
            $input = $this->input($selection, $bbox);
            $response = $this->client->statistics([
                'input' => $input,
                'product' => $selection['entry']['data']['itemType'],
                'settings' => $this->layers->settings($selection['entry']['data']['itemType'], $selection['layer'], true),
                'aggregation' => [
                    'timeRange' => $this->range($selection),
                    'width' => 1, 'height' => 1, 'daily' => false,
                ],
            ]);

            return $this->statistics($response, $selection);
        });
        $kind = $selection['definition']['kind'];

        return [
            ...$data, 'kind' => $kind, ...$this->layers->classify($kind, $data['value']),
            'queryId' => $input['queryId'], 'sceneId' => $input['sceneId'], 'acquired' => $selection['scene']['acquired'],
            'layerId' => $selection['layer'], 'itemType' => $selection['entry']['data']['itemType'],
            'rendering' => 'selected-product', 'sceneExclusive' => true, 'timeWindow' => $this->range($selection),
            'sampling' => [
                'bbox' => $bbox, 'crs' => 'EPSG:3857', 'nominalResolutionM' => $selection['definition']['resolutionM'],
                'note' => 'Uma célula de amostragem reprojetada; não é a leitura exclusiva de um pixel nativo. A máscara de nuvens é mais grosseira e não garante céu limpo.',
            ],
        ];
    }

    private function statistics(array $response, array $selection): array
    {
        if (($response['status'] ?? null) !== 'OK' || ! is_array($response['data'] ?? null)
            || ! array_is_list($response['data']) || count($response['data']) > 1) {
            throw new IntegrationException('A fonte orbital retornou estatísticas incompletas ou inválidas.');
        }
        $geometryCount = $response['geometryPixelCount'] ?? null;
        if ($geometryCount !== null && (! is_int($geometryCount) || $geometryCount < 0 || $geometryCount > 1)) {
            throw new IntegrationException('A fonte orbital retornou uma grade de inspeção inválida.');
        }
        if ($response['data'] === []) {
            return ['value' => null, 'status' => 'no_data', 'sampleCount' => 0, 'noDataCount' => 0, 'validSamples' => 0, 'geometryPixelCount' => $geometryCount];
        }
        $interval = $response['data'][0];
        $expected = $this->range($selection);
        if (! is_array($interval['interval'] ?? null)
            || WeatherValues::instant($interval['interval']['from'] ?? null) === null || WeatherValues::instant($interval['interval']['to'] ?? null) === null
            || ! CarbonImmutable::parse($interval['interval']['from'])->equalTo(CarbonImmutable::parse($expected['from']))
            || ! CarbonImmutable::parse($interval['interval']['to'])->equalTo(CarbonImmutable::parse($expected['to']))) {
            throw new IntegrationException('A estatística orbital não corresponde à janela da aquisição selecionada.');
        }
        $stats = $interval['outputs']['index']['bands']['B0']['stats'] ?? null;
        $samples = is_array($stats) ? ($stats['sampleCount'] ?? null) : null;
        $noData = is_array($stats) ? ($stats['noDataCount'] ?? null) : null;
        if (! is_int($samples) || ! is_int($noData) || $samples < 0 || $samples > 1 || $noData < 0 || $noData > $samples) {
            throw new IntegrationException('A fonte orbital retornou contagens de amostras inválidas.');
        }
        $valid = $samples - $noData;
        $value = $valid === 0 ? null : WeatherValues::number($stats['mean'] ?? null, -1, 1);
        if (($valid > 0 && $value === null) || ($geometryCount === 0 && $valid > 0)) {
            throw new IntegrationException('A fonte orbital retornou uma leitura incompatível com a máscara da área.');
        }

        return [
            'value' => $value, 'status' => $value === null ? 'no_data' : 'ok',
            'sampleCount' => $samples, 'noDataCount' => $noData, 'validSamples' => $valid, 'geometryPixelCount' => $geometryCount,
        ];
    }
}
