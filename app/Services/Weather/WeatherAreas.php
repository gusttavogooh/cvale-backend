<?php

namespace App\Services\Weather;

use App\Exceptions\IntegrationException;
use App\Models\User;
use App\Services\Georef\MapData;
use App\Services\Proagro\AreaValidation;
use App\Services\Proagro\BrazilianStates;
use App\Services\Proagro\Geometry;
use App\Services\Proagro\NormalizedText;

class WeatherAreas
{
    public function __construct(private MapData $maps, private Geometry $geometry, private AreaValidation $validation) {}

    public function one(User $user, string $id): array
    {
        $snapshot = $this->snapshot($user, $id);
        if ($snapshot['geometry']['type'] === 'Point') {
            [$longitude, $latitude] = $snapshot['geometry']['coordinates'];
            $point = ['latitude' => (float) $latitude, 'longitude' => (float) $longitude];
        } else {
            $wkt = $this->geometry->toWkt($snapshot['geometry']);
            if ($wkt === null) {
                throw new IntegrationException('A geometria da área não permite a consulta meteorológica.', 422);
            }
            $point = $this->validation->representativePoint($wkt);
        }

        return [...$snapshot, 'area' => ['id' => $snapshot['id'], 'name' => $snapshot['name'], ...$point]];
    }

    public function revalidate(User $user, array $snapshot): void
    {
        $fresh = $this->snapshot($user, $snapshot['id']);
        abort_unless(hash_equals($snapshot['hash'], $fresh['hash']), 409, 'A área foi alterada durante a consulta. Consulte novamente.');
    }

    public function many(User $user, array $ids): array
    {
        $snapshots = $this->snapshots($user, $ids);
        $geometries = [];
        foreach ($snapshots as $snapshot) {
            $wkt = $this->geometry->toWkt($snapshot['geometry']);
            if ($wkt === null) {
                throw new IntegrationException('A geometria de uma das áreas não permite a consulta meteorológica.', 422);
            }
            $geometries[] = $wkt;
        }
        $points = $this->validation->representativePoints($geometries);
        foreach ($snapshots as $index => $snapshot) {
            $snapshots[$index]['area'] = ['id' => $snapshot['id'], 'name' => $snapshot['name'], ...$points[$index]];
        }

        return $snapshots;
    }

    public function revalidateMany(User $user, array $snapshots): void
    {
        $fresh = array_column($this->snapshots($user, array_column($snapshots, 'id')), 'hash', 'id');
        foreach ($snapshots as $snapshot) {
            abort_unless(isset($fresh[$snapshot['id']]) && hash_equals($snapshot['hash'], $fresh[$snapshot['id']]),
                409, 'Uma área foi alterada durante a consulta. Consulte novamente.');
        }
    }

    private function actor(User $user): User
    {
        $actor = User::query()->find($user->getKey());
        abort_unless($actor instanceof User && $actor->isAccountReady(), 403, 'Conta sem acesso à consulta meteorológica.');

        return $actor;
    }

    private function snapshots(User $user, array $ids): array
    {
        $page = $this->maps->page($this->actor($user), [
            'page' => 'layers', 'vectorIds' => $ids, 'offset' => 0, 'limit' => count($ids),
        ]);
        if ($page['talhoesLoadError'] !== null) {
            throw new IntegrationException('Uma das áreas possui geometria inválida para esta consulta.', 422);
        }
        abort_unless(count($page['vectors']['features']) === count($ids), 403,
            'Uma ou mais áreas estão indisponíveis, repetidas ou fora do seu acesso.');

        return array_map($this->snapshotOf(...), $page['vectors']['features']);
    }

    public function snapshot(User $user, string $id): array
    {
        $page = $this->maps->page($this->actor($user), ['page' => 'layers', 'vectorId' => $id, 'offset' => 0, 'limit' => 1]);
        $feature = $page['vectors']['features'][0] ?? null;
        if ($feature === null || $page['talhoesLoadError'] !== null) {
            throw new IntegrationException('A área possui geometria inválida para esta consulta.', 422);
        }

        return $this->snapshotOf($feature);
    }

    private function snapshotOf(array $feature): array
    {
        $metadata = (array) $feature['properties']['managementData'];
        $snapshot = [
            'id' => $feature['id'], 'name' => $feature['properties']['name'], 'geometry' => $feature['geometry'],
            'city' => WeatherValues::text($metadata['operationCity'] ?? null, 200),
            'uf' => is_string($metadata['operationUf'] ?? null) ? mb_strtoupper(trim($metadata['operationUf'])) : null,
        ];
        $snapshot['hash'] = hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));

        return $snapshot;
    }

    public static function municipalities(array $response, string $uf): array
    {
        $payload = WeatherValues::json($response);
        if ($payload === [] || count($payload) > 1000 || ! in_array($uf, BrazilianStates::ALL, true)) {
            throw new IntegrationException('O catálogo municipal do IBGE está vazio ou inválido.');
        }
        $places = [];
        foreach ($payload as $row) {
            $code = is_array($row) && (is_int($row['id'] ?? null) || is_string($row['id'] ?? null))
                ? (string) $row['id'] : '';
            $name = is_array($row) ? WeatherValues::text($row['nome'] ?? null, 200) : null;
            $state = is_array($row) ? ($row['regiao-imediata']['regiao-intermediaria']['UF']['sigla'] ?? null) : null;
            if (! preg_match('/\A[0-9]{7}\z/', $code) || $name === null || $state !== $uf || isset($places[$code])) {
                throw new IntegrationException('O catálogo municipal do IBGE contém um registro inválido.');
            }
            $places[$code] = ['name' => $name, 'uf' => $uf, 'ibgeCode' => $code, 'nameKey' => NormalizedText::key($name)];
        }

        return ['places' => array_values($places)];
    }

    public static function municipality(array $snapshot, array $catalog): ?array
    {
        $key = NormalizedText::key($snapshot['city'] ?? '');
        $matches = array_values(array_filter($catalog['places'], fn (array $place): bool => $place['nameKey'] === $key));

        return count($matches) === 1 ? array_intersect_key($matches[0], array_flip(['name', 'uf', 'ibgeCode'])) : null;
    }
}
