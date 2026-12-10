<?php

namespace App\Services\Weather;

use App\Exceptions\IntegrationException;
use App\Models\User;
use App\Services\Proagro\BrazilianStates;
use App\Services\ProviderHttp;
use GuzzleHttp\Psr7\Query;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use JsonException;

class CurrentWeather
{
    public function __construct(private WeatherAreas $areas, private ProviderHttp $http) {}

    public function current(User $user, string $areaId): array
    {
        $deadline = microtime(true) + 25;
        $snapshot = $this->areas->one($user, $areaId);
        $area = $snapshot['area'];
        $hasCity = $snapshot['city'] !== null && in_array($snapshot['uf'], BrazilianStates::ALL, true);
        $definitions = [
            'metar-catalog' => [
                'url' => 'https://aviationweather.gov/api/data/stationinfo',
                'query' => ['bbox' => '-34,-74.2,6,-34', 'format' => 'json'],
                'parse' => Metar::catalog(...), 'ttl' => 86400, 'maxBytes' => 1048576,
            ],
            'inmet-catalog' => [
                'url' => 'https://apitempo.inmet.gov.br/estacoes/T',
                'parse' => Inmet::catalog(...), 'ttl' => 43200, 'maxBytes' => 2097152,
            ],
            'simepar-h' => [
                'url' => 'http://www2.simepar.br/aguasparana/estacoes', 'query' => ['tipo' => 'H'],
                'parse' => Simepar::catalog(...), 'ttl' => 43200, 'maxBytes' => 2097152,
            ],
            'simepar-p' => [
                'url' => 'http://www2.simepar.br/aguasparana/estacoes', 'query' => ['tipo' => 'P'],
                'parse' => Simepar::catalog(...), 'ttl' => 43200, 'maxBytes' => 1048576,
            ],
        ];
        if ($hasCity) {
            $definitions['ibge'] = $this->municipalityDefinition($snapshot['uf']);
            $definitions['inmet-warnings'] = $this->warningDefinition();
        }
        $catalogs = $this->fetch($definitions, $deadline);
        $metarCandidates = WeatherValues::nearby($catalogs['metar-catalog']['data']['stations'] ?? [],
            $area['latitude'], $area['longitude'], 60, 3);
        $simeparStations = [];
        foreach (['simepar-h', 'simepar-p'] as $id) {
            foreach ($catalogs[$id]['data']['stations'] ?? [] as $station) {
                $simeparStations[$station['code']] = $station;
            }
        }
        $simeparCandidates = WeatherValues::nearby(array_values($simeparStations), $area['latitude'], $area['longitude'], 40, 6);
        $queries = $this->observationQueries($metarCandidates, $simeparCandidates);
        $observations = $this->fetch($queries, $deadline);
        [$metar, $metarSource] = $this->metar($catalogs, $observations, $metarCandidates);
        [$rain, $rainSource] = $this->simepar($catalogs, $observations, $simeparCandidates);
        [$inmetStation, $inmetSource] = $this->inmet($catalogs['inmet-catalog'], $area);
        $municipality = isset($catalogs['ibge']['data']) ? WeatherAreas::municipality($snapshot, $catalogs['ibge']['data']) : null;
        [$warnings, $warningSource] = $this->warnings($catalogs, $municipality, $hasCity);
        $this->areas->revalidate($user, $snapshot);
        $sources = [$metarSource, $warningSource, $rainSource, $inmetSource];
        $status = collect($sources)->contains(fn (array $source): bool => in_array($source['status'], ['available', 'partial'], true))
            ? 'partial' : 'unavailable';
        $result = [
            'status' => $status, 'retrievedAt' => now('UTC')->toISOString(), 'area' => $area, 'municipality' => $municipality,
            'sources' => $sources, 'metar' => $metar, 'inmetStation' => $inmetStation,
            'warnings' => $warnings, 'simeparStations' => $rain,
        ];
        if ($status === 'unavailable') {
            $result['message'] = 'Nenhuma fonte meteorológica está disponível para esta área nesta consulta.';
        }

        return $result;
    }

    public function inmetWarningsFor(array $snapshots, float $deadline): array
    {
        $definitions = [];
        foreach ($snapshots as $snapshot) {
            if ($snapshot['city'] !== null && in_array($snapshot['uf'], BrazilianStates::ALL, true)) {
                $definitions['ibge-'.$snapshot['uf']] = $this->municipalityDefinition($snapshot['uf']);
            }
        }
        if ($definitions !== []) {
            $definitions['inmet-warnings'] = $this->warningDefinition();
        }
        $failure = null;
        try {
            $catalogs = $this->fetch($definitions, min($deadline, microtime(true) + 25));
        } catch (IntegrationException $error) {
            Log::warning('Consulta dos avisos oficiais indisponível.', ['stage' => 'sources']);
            $failure = $error->getMessage();
            $catalogs = [];
        }
        $results = [];
        foreach ($snapshots as $snapshot) {
            $hasCity = $snapshot['city'] !== null && in_array($snapshot['uf'], BrazilianStates::ALL, true);
            $catalog = $catalogs['ibge-'.$snapshot['uf']] ?? ['data' => null, 'error' => $failure];
            $municipality = $catalog['data'] !== null ? WeatherAreas::municipality($snapshot, $catalog['data']) : null;
            [$warnings, $source] = $this->warnings([
                'ibge' => $catalog,
                'inmet-warnings' => $catalogs['inmet-warnings'] ?? ['data' => null, 'error' => $failure],
            ], $municipality, $hasCity);
            $results[$snapshot['id']] = compact('warnings', 'source');
        }

        return $results;
    }

    private function municipalityDefinition(string $uf): array
    {
        $url = 'https://servicodados.ibge.gov.br/api/v1/localidades/estados/'.$uf.'/municipios';

        return [
            'url' => $url, 'parse' => fn (array $response): array => WeatherAreas::municipalities($response, $uf),
            'key' => 'ibge:'.hash('sha256', json_encode([$url, []], JSON_THROW_ON_ERROR)),
            'ttl' => 604800, 'maxBytes' => 2097152,
        ];
    }

    private function warningDefinition(): array
    {
        return [
            'url' => 'https://apiprevmet3.inmet.gov.br/avisos/ativos',
            'parse' => Inmet::warnings(...), 'ttl' => 300, 'maxBytes' => 4194304,
        ];
    }

    private function observationQueries(array $metar, array $simepar): array
    {
        $queries = [];
        if ($metar !== []) {
            $ids = array_column($metar, 'code');
            sort($ids, SORT_STRING);
            $queries['metar-current'] = [
                'url' => 'https://aviationweather.gov/api/data/metar',
                'query' => ['ids' => implode(',', $ids), 'format' => 'json', 'hours' => 12],
                'parse' => Metar::observations(...), 'ttl' => 300, 'maxBytes' => 1048576,
            ];
            $from = now('UTC')->subHours(12)->startOfDay();
            $to = now('UTC')->addDay()->startOfDay();
            foreach ($metar as $station) {
                $queries['iem-'.$station['code']] = [
                    'url' => 'https://mesonet.agron.iastate.edu/cgi-bin/request/asos.py',
                    'query' => Query::build([
                        'station' => $station['code'], 'data' => 'all',
                        'year1' => $from->year, 'month1' => $from->month, 'day1' => $from->day,
                        'year2' => $to->year, 'month2' => $to->month, 'day2' => $to->day,
                        'tz' => 'Etc/UTC', 'format' => 'onlycomma', 'latlon' => 'yes',
                        'missing' => 'empty', 'trace' => 'T', 'direct' => 'no',
                        'report_type' => [3, 4],
                    ]),
                    'key' => 'iem-recent-'.$station['code'], 'parse' => Metar::archive(...),
                    'ttl' => 300, 'maxBytes' => 1048576,
                ];
            }
        }
        $bucket = Carbon::createFromTimestampUTC(intdiv(now()->getTimestamp(), 300) * 300)->setTimezone('America/Sao_Paulo');
        foreach ($simepar as $station) {
            $queries['rain-'.$station['code']] = [
                'url' => 'http://www2.simepar.br/aguasparana/horaria',
                'query' => [
                    'estacoes' => $station['code'], 'datahorai' => $bucket->copy()->subDay()->format('Y-m-d\TH:i:s'),
                    'datahoraf' => $bucket->copy()->addMinutes(5)->format('Y-m-d\TH:i:s'),
                ],
                'key' => 'simepar-recent-'.$station['code'], 'parse' => Simepar::readings(...),
                'ttl' => 300, 'maxBytes' => 1048576,
            ];
        }

        return $queries;
    }

    private function fetch(array $definitions, float $deadline): array
    {
        $results = [];
        $pending = [];
        $locks = [];
        $keys = [];
        try {
            foreach ($definitions as $id => $definition) {
                $key = 'weather:public:v2:'.($definition['key'] ?? $id.':'.hash('sha256',
                    json_encode([$definition['url'], $definition['query'] ?? []], JSON_THROW_ON_ERROR)));
                $keys[$id] = $key;
                $data = $this->cached($id, Cache::get($key));
                if ($data !== null) {
                    $results[$id] = ['data' => $data, 'error' => null];

                    continue;
                }
                $failure = Cache::get($key.':failure');
                if ($failure !== null) {
                    if (! is_string($failure) || $failure === '') {
                        throw new IntegrationException('O cache de fontes meteorológicas está inconsistente.');
                    }
                    $results[$id] = ['data' => null, 'error' => $failure];

                    continue;
                }
                $lock = Cache::lock($key.':lock', 35);
                if (! $lock->get()) {
                    $results[$id] = ['data' => null, 'error' => 'Consulta desta fonte em andamento; tente novamente em instantes.'];

                    continue;
                }
                $locks[$id] = $lock;
                $data = $this->cached($id, Cache::get($key));
                if ($data !== null) {
                    $results[$id] = ['data' => $data, 'error' => null];
                    $lock->release();
                    unset($locks[$id]);

                    continue;
                }
                $pending[$id] = array_intersect_key($definition, array_flip(['url', 'query', 'maxBytes']));
            }
            $timeout = min(8, (int) floor(($deadline - microtime(true) - 1) / max(1, ceil(count($pending) / 6))));
            foreach ($pending as $id => &$request) {
                $request['timeout'] = max(1, $timeout);
            }
            unset($request);
            $responses = $timeout >= 1 ? $this->http->many($pending) : [];
            foreach ($pending as $id => $request) {
                $response = $responses[$id]['response'] ?? null;
                $failure = $timeout < 1 ? 'O tempo total da consulta a fontes oficiais foi esgotado.'
                    : ($responses[$id]['error'] ?? null);
                $pause = 30;
                try {
                    if ($failure !== null) {
                        throw new IntegrationException($failure);
                    }
                    if ($response === null || ! in_array($response['status'], [200, 204], true)) {
                        $status = $response['status'] ?? 503;
                        $retry = $response['retryAfter'] ?? null;
                        if ($status === 429 && is_string($retry) && preg_match('/\A[0-9]{1,5}\z/', $retry)) {
                            $pause = max(1, min(900, (int) $retry));
                        }
                        throw new IntegrationException('A fonte meteorológica respondeu HTTP '.$status.'.');
                    }
                    $data = ($definitions[$id]['parse'])($response);
                    $json = json_encode($data, JSON_THROW_ON_ERROR);
                    if (strlen($json) > 8 * 1024 * 1024) {
                        throw new IntegrationException('Os dados normalizados da fonte excederam o limite permitido.');
                    }
                    Cache::put($keys[$id], $json, $definitions[$id]['ttl']);
                    Cache::forget($keys[$id].':failure');
                    $results[$id] = ['data' => $data, 'error' => null];
                } catch (IntegrationException $error) {
                    Log::warning('Fonte meteorológica oficial indisponível.', ['source' => $id, 'reason' => $error->getMessage()]);
                    Cache::put($keys[$id].':failure', $error->getMessage(), $pause);
                    $results[$id] = ['data' => null, 'error' => $error->getMessage()];
                }
            }
        } finally {
            foreach ($locks as $lock) {
                $lock->release();
            }
        }

        return $results;
    }

    private function cached(string $id, mixed $cached): ?array
    {
        if ($cached === null) {
            return null;
        }
        if (! is_string($cached) || strlen($cached) > 8 * 1024 * 1024) {
            throw new IntegrationException('O cache de fontes meteorológicas está inconsistente.');
        }
        try {
            $data = json_decode($cached, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new IntegrationException('O cache de fontes meteorológicas está inconsistente.');
        }
        $field = match (true) {
            str_ends_with($id, '-catalog'), in_array($id, ['simepar-h', 'simepar-p'], true) => 'stations',
            $id === 'ibge', str_starts_with($id, 'ibge-') => 'places',
            $id === 'inmet-warnings' => 'records',
            str_starts_with($id, 'rain-') => 'readings',
            default => 'observations',
        };
        if (! is_array($data) || ! isset($data[$field]) || ! is_array($data[$field]) || ! array_is_list($data[$field])
            || count(array_filter($data[$field], is_array(...))) !== count($data[$field])
            || (in_array($field, ['stations', 'places'], true) && $data[$field] === [])
            || ($field !== 'places' && (! is_int($data['invalid'] ?? null) || $data['invalid'] < 0))) {
            throw new IntegrationException('O cache de fontes meteorológicas está inconsistente.');
        }

        return $data;
    }

    private function metar(array $catalogs, array $readings, array $candidates): array
    {
        $catalog = $catalogs['metar-catalog'];
        $detail = $catalog['error'] ?? (($catalog['data']['invalid'] ?? 0) > 0
            ? 'O cadastro METAR está incompleto; não foi possível confirmar um aeródromo próximo com os registros válidos.'
            : 'Nenhum aeródromo com METAR foi localizado a até 60 km do ponto interno da área.');
        if ($candidates === []) {
            return [null, $this->source('metar', 'unavailable', $detail)];
        }
        $primary = $readings['metar-current'];
        foreach ($candidates as $station) {
            $archive = $readings['iem-'.$station['code']];
            $merged = Metar::merge($primary['data']['observations'] ?? [], $archive['data']['observations'] ?? []);
            $recent = array_values(array_filter($merged, fn (array $entry): bool => $entry['stationCode'] === $station['code']
                && strtotime($entry['observedAt']) >= now()->subHours(12)->getTimestamp()
                && strtotime($entry['observedAt']) <= now()->getTimestamp()));
            if ($recent === []) {
                continue;
            }
            $last = $recent[array_key_last($recent)];
            $partial = $catalog['data']['invalid'] > 0 || $primary['error'] !== null || $archive['error'] !== null
                || ($primary['data']['invalid'] ?? 0) > 0 || ($archive['data']['invalid'] ?? 0) > 0 || $last['kindInferred'];
            $detail = 'Último boletim disponível nas últimas 12 h, entre até três aeródromos a até 60 km. '
                .'NOAA AWC e arquivo IEM; correções COR prevalecem sobre o boletim original. '
                .'É uma observação do aeródromo, não da gleba, e não mede chuva acumulada. Cache de até 5 minutos.';
            if ($primary['error'] !== null || $archive['error'] !== null) {
                $detail .= ' Uma das fontes de boletins está indisponível; a consulta é parcial.';
            }
            if ($last['kindInferred']) {
                $detail .= ' O arquivo não identificou o tipo: METAR/SPECI foi inferido pela cadência :00/:30; confira o boletim bruto.';
            }
            if (($catalog['data']['invalid'] ?? 0) + ($primary['data']['invalid'] ?? 0) + ($archive['data']['invalid'] ?? 0) > 0) {
                $detail .= ' Registros inválidos da fonte foram descartados; não há garantia de cobertura completa.';
            }
            unset($last['kindInferred']);

            return [[...$last, 'stationName' => $station['name'], 'distanceKm' => round($station['distanceKm'], 1),
                'ageMinutes' => max(0, (int) round((now()->getTimestamp() - strtotime($last['observedAt'])) / 60))],
                $this->source('metar', $partial ? 'partial' : 'available', $detail)];
        }

        return [null, $this->source('metar', 'unavailable',
            'Nenhum boletim válido das últimas 12 h foi obtido nos três aeródromos mais próximos a até 60 km. '
            .($primary['error'] !== null ? 'NOAA AWC indisponível. ' : '').'Ausência de boletim não significa ausência de evento meteorológico.')];
    }

    private function inmet(array $catalog, array $area): array
    {
        $nearby = WeatherValues::nearby($catalog['data']['stations'] ?? [], $area['latitude'], $area['longitude'], 100, 1);
        if ($nearby === []) {
            return [null, $this->source('inmet-observations', 'unavailable',
                $catalog['error'] ?? (($catalog['data']['invalid'] ?? 0) > 0
                    ? 'O catálogo INMET está incompleto; não foi possível confirmar uma estação próxima com os registros válidos.'
                    : 'Nenhuma estação automática INMET localizada a até 100 km do ponto interno da área.'))];
        }
        $station = array_intersect_key($nearby[0], array_flip(['code', 'name', 'distanceKm', 'situation']));
        $station['distanceKm'] = round($station['distanceKm'], 1);
        $source = $this->source('inmet-observations', 'partial',
            'Somente referência do catálogo de estações do INMET, em cache por até 12 h. '
            .'Não são leituras horárias atuais; situação cadastral não confirma disponibilidade de medições.'
            .($catalog['data']['invalid'] > 0 ? ' Há registros inválidos no catálogo; a seleção pode estar incompleta.' : ''));
        $source['sourceUrl'] .= '/'.$station['code'];

        return [$station, $source];
    }

    private function warnings(array $catalogs, ?array $municipality, bool $hasCity): array
    {
        if (! $hasCity) {
            return [[], $this->source('inmet-warnings', 'not_applicable', 'Município e UF válidos não informados na área autorizada; avisos não consultados.')];
        }
        if ($municipality === null) {
            return [[], $this->source('inmet-warnings', 'unavailable',
                $catalogs['ibge']['error'] ?? 'Município não identificado sem ambiguidade no catálogo oficial do IBGE; avisos não confirmados.')];
        }
        $feed = $catalogs['inmet-warnings'];
        if ($feed['error'] !== null) {
            return [[], $this->source('inmet-warnings', 'unavailable', $feed['error'].' Não foi possível confirmar os avisos do município.')];
        }
        $warnings = array_values(array_map(fn (array $record): array => $record['warning'],
            array_filter($feed['data']['records'], fn (array $record): bool => in_array($municipality['ibgeCode'], $record['codes'], true)
                && strtotime($record['warning']['expires']) > now()->getTimestamp())));
        usort($warnings, fn (array $left, array $right): int => strcmp($left['onset'], $right['onset']));
        $partial = $feed['data']['invalid'] > 0;
        $detail = $partial ? 'A lista do INMET contém avisos inválidos ou sem abrangência municipal; não é possível confirmar ausência de avisos.'
            : ($warnings === [] ? 'Nenhum aviso vigente ou futuro do INMET inclui o município na lista consultada.'
                : count($warnings).' aviso(s) vigente(s) ou futuro(s) do INMET incluem o município.');
        $detail .= ' Avisos são previsão de perigo, não confirmação de ocorrência ou dano. Cache de até 5 minutos.';

        return [$warnings, $this->source('inmet-warnings', $partial ? 'partial' : 'available', $detail)];
    }

    private function simepar(array $catalogs, array $readings, array $candidates): array
    {
        $catalogPartial = $catalogs['simepar-h']['error'] !== null || $catalogs['simepar-p']['error'] !== null
            || ($catalogs['simepar-h']['data']['invalid'] ?? 0) > 0 || ($catalogs['simepar-p']['data']['invalid'] ?? 0) > 0;
        if ($candidates === []) {
            return [[], $this->source('simepar', 'unavailable', $catalogPartial
                ? 'O catálogo Simepar/IAT está indisponível ou incompleto; nenhuma estação próxima pôde ser confirmada.'
                : 'Nenhuma estação Simepar/IAT localizada a até 40 km do ponto interno da área.')];
        }
        $stations = [];
        $withData = 0;
        $partial = $catalogPartial;
        foreach ($candidates as $station) {
            $result = $readings['rain-'.$station['code']];
            $recent = array_values(array_filter($result['data']['readings'] ?? [], fn (array $reading): bool => $reading['stationCode'] === $station['code'] && strtotime($reading['at']) >= now()->subDay()->getTimestamp()
                && strtotime($reading['at']) <= now()->getTimestamp()));
            usort($recent, fn (array $left, array $right): int => strcmp($left['at'], $right['at']));
            $hasData = $recent !== [];
            $withData += (int) $hasData;
            $partial = $partial || $result['error'] !== null || ($result['data']['invalid'] ?? 0) > 0 || count($recent) < 96;
            $stations[] = [
                'code' => $station['code'], 'name' => $station['name'], 'distanceKm' => round($station['distanceKm'], 1),
                'lastReadingAt' => $hasData ? $recent[array_key_last($recent)]['at'] : null,
                'rainMm' => $hasData ? round(array_sum(array_column($recent, 'value')), 2) : null,
            ];
        }
        $detail = $withData.' de '.count($stations).' estações com chuva observada nas últimas 24 h. '
            .'Soma somente das leituras recebidas do sensor 7, sem preencher lacunas ou interpretar sinalizações de qualidade. '
            .'A rede pública legada é servida por HTTP, sem autenticação criptográfica do transporte. Cache de até 5 minutos.';
        if ($partial) {
            $detail .= ' Cobertura parcial ou lacunas nas séries; o acumulado não representa necessariamente as 24 h completas.';
        }

        return [$stations, $this->source('simepar', $withData > 0 ? 'partial' : 'unavailable', $detail)];
    }

    private function source(string $id, string $status, string $detail): array
    {
        [$name, $provider, $sourceUrl] = match ($id) {
            'metar' => ['METAR/SPECI mais próximo', 'NOAA AWC / IEM', 'https://aviationweather.gov/'],
            'inmet-warnings' => ['Avisos meteorológicos INMET', 'INMET', 'https://avisos.inmet.gov.br/'],
            'simepar' => ['Estações Águas Paraná', 'Simepar/IAT/ANA', 'https://infohidro.simepar.br/'],
            'inmet-observations' => ['Estação INMET mais próxima', 'INMET', 'https://tempo.inmet.gov.br/TabelaEstacoes'],
        };

        return compact('id', 'name', 'provider', 'status', 'detail', 'sourceUrl') + ['coverage' => null];
    }
}
